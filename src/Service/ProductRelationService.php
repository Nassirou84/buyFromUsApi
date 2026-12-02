<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Automobile;
use App\Entity\CarCompatibility;
use App\Entity\Product;
use App\Entity\RelatedProduct;
use App\Repository\AutomobileRepository;
use App\Repository\CarCompatibilityRepository;
use App\Repository\ProductRepository;
use App\Repository\RelatedProductRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suggests and creates the links offered to the admin right after a product is published:
 * related products (matched on title keywords) or, for the Automobile category, the vehicles
 * the product is compatible with.
 */
class ProductRelationService
{
    public const RELATION_TYPES = [
        RelatedProduct::RELATION_TYPE_COMPLEMENTARY,
        RelatedProduct::RELATION_TYPE_SIMILAR,
        RelatedProduct::RELATION_TYPES_ACCESSORIES,
    ];

    /**
     * Request-only type: the related product is the main product the current one is an accessory of.
     * Stored as complementary on the current product and as accessories on the main one.
     */
    public const RELATION_MAIN = 'main';

    public const REQUEST_RELATION_TYPES = [...self::RELATION_TYPES, self::RELATION_MAIN];

    /** [type stored on the current product, type stored on the related product] per request type. */
    private const RELATION_DIRECTIONS = [
        RelatedProduct::RELATION_TYPES_ACCESSORIES => [RelatedProduct::RELATION_TYPES_ACCESSORIES, RelatedProduct::RELATION_TYPE_COMPLEMENTARY],
        self::RELATION_MAIN => [RelatedProduct::RELATION_TYPE_COMPLEMENTARY, RelatedProduct::RELATION_TYPES_ACCESSORIES],
        RelatedProduct::RELATION_TYPE_SIMILAR => [RelatedProduct::RELATION_TYPE_SIMILAR, RelatedProduct::RELATION_TYPE_SIMILAR],
        RelatedProduct::RELATION_TYPE_COMPLEMENTARY => [RelatedProduct::RELATION_TYPE_COMPLEMENTARY, RelatedProduct::RELATION_TYPE_COMPLEMENTARY],
    ];

    /** Extra score per word of an accessory's "compatible with …" segment that the new product's title names. */
    private const ACCESSORY_TERM_BONUS = 2;

    /** Share of a "compatible with …" segment another title must contain to count as naming that product. */
    private const TARGET_COVERAGE = 0.75;

    /** Category titles (lowercased, accents stripped) that switch the follow-up to vehicle compatibility. */
    private const AUTOMOBILE_CATEGORY_TITLES = ['automobile', 'automobiles', 'auto', 'autos'];

    /** Words in "compatible with …" segments count this much more than the rest of the title. */
    private const COMPATIBLE_TERM_WEIGHT = 3;

    /** Candidates scored per request before keeping the best ones. */
    private const CANDIDATE_POOL = 300;

    private const STOPWORDS = [
        // English
        'the', 'and', 'for', 'with', 'from', 'into', 'your', 'you', 'this', 'that', 'are', 'not', 'all', 'new',
        'compatible', 'compatibility', 'fits', 'fit', 'fitting', 'only', 'pack', 'pcs', 'piece', 'pieces', 'set',
        'inch', 'inches', 'black', 'white', 'clear', 'gray', 'grey', 'blue', 'red', 'green', 'pink', 'gold',
        'silver', 'purple', 'version', 'edition', 'model', 'models', 'series', 'design', 'premium', 'quality',
        'built', 'support', 'supports', 'compatible-with', 'protective', 'protection', 'cover', 'covers',
        // French
        'les', 'des', 'une', 'pour', 'avec', 'sur', 'dans', 'par', 'aux', 'est', 'qui', 'que', 'noir', 'blanc',
        'bleu', 'rouge', 'vert', 'rose', 'gris', 'nouveau', 'nouvelle', 'compatibles', 'sans', 'son', 'ses',
        'ces', 'leur', 'plus', 'jusqu', 'heures', 'jour', 'jours', 'tres',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductRepository $productRepository,
        private readonly RelatedProductRepository $relatedProductRepository,
        private readonly AutomobileRepository $automobileRepository,
        private readonly CarCompatibilityRepository $carCompatibilityRepository,
        private readonly RelatedProductService $relatedProductService,
    ) {
    }

    public function isAutomobile(Product $product): bool
    {
        $title = $product->getCategory()?->getTitle();

        return null !== $title && in_array(self::normalize($title), self::AUTOMOBILE_CATEGORY_TITLES, true);
    }

    /**
     * Products whose title shares keywords with the given product's title (or with $query when the
     * admin searches by hand), best match first.
     *
     * Accessories are usually published before their main product, so when a main product is added
     * the catalog already holds cases or protectors "compatible with" it: a candidate whose
     * "compatible with …" segment is named by this product's title is ranked first and suggested
     * as an accessory. The other way round (an accessory added after its main product), words of
     * this product's own "compatible with …" segment weigh more and the match is suggested as its
     * main product.
     *
     * @return list<array{id: ?int, uid: ?string, title: ?string, coverImage: ?string, actualPrice: ?float, matchedTerms: list<string>, score: int, suggestedRelationType: string, alreadyRelated: bool}>
     */
    public function suggestProducts(Product $product, ?string $query = null, int $limit = 20): array
    {
        $manual = null !== $query && '' !== trim($query);
        $weights = $manual
            ? array_fill_keys(self::tokenize($query), 1)
            : self::weightedTitleTerms((string) $product->getTitle());

        if ([] === $weights) {
            return [];
        }

        $qb = $this->productRepository->createQueryBuilder('p')
            ->select('p.id', 'p.title')
            ->andWhere('p.id != :self')
            ->setParameter('self', $product->getId())
            ->setMaxResults(self::CANDIDATE_POOL);
        $matches = $qb->expr()->orX();
        $i = 0;
        foreach (array_keys($weights) as $term) {
            $matches->add($qb->expr()->like('LOWER(p.title)', ':term' . $i));
            $qb->setParameter('term' . $i, '%' . $term . '%');
            ++$i;
        }
        $qb->andWhere($matches);

        $title = (string) $product->getTitle();
        $titleTerms = array_flip(self::tokenize($title));
        $ownCompatibleTerms = self::compatibleTerms($title);

        $scored = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $candidateTitle = (string) $row['title'];
            $candidateTerms = array_flip(self::tokenize($candidateTitle));
            $matched = array_values(array_filter(
                array_keys($weights),
                static fn (string $term): bool => isset($candidateTerms[$term]),
            ));
            $score = array_sum(array_map(static fn (string $term): int => $weights[$term], $matched));

            // Outside a manual search, one shared word ("case", "pro") is noise: a candidate must
            // share at least two words with the title.
            if (!$manual && count($matched) < 2) {
                continue;
            }
            if ($manual && [] === $matched) {
                continue;
            }

            // The candidate is an accessory of this product when this title names what it fits.
            $candidateCompatibleTerms = self::compatibleTerms($candidateTitle);
            $namedByCandidate = self::namedTerms($candidateCompatibleTerms, $titleTerms);
            // Both are accessories of the same thing ("pour Nothing Phone" / "pour Nothing Phone 4a Pro").
            $isSibling = count(array_intersect($ownCompatibleTerms, $candidateCompatibleTerms)) >= 2;
            $isAccessory = !$isSibling && [] !== $namedByCandidate;
            $isMain = !$isSibling && [] !== self::namedTerms($ownCompatibleTerms, $candidateTerms);
            if ($isAccessory) {
                $score += self::ACCESSORY_TERM_BONUS * count($namedByCandidate);
            }

            $scored[(int) $row['id']] = [
                'score' => $score,
                'matchedTerms' => $matched,
                'suggestedRelationType' => match (true) {
                    $isSibling => RelatedProduct::RELATION_TYPE_SIMILAR,
                    $isAccessory => RelatedProduct::RELATION_TYPES_ACCESSORIES,
                    $isMain => self::RELATION_MAIN,
                    default => RelatedProduct::RELATION_TYPE_COMPLEMENTARY,
                },
            ];
        }

        uasort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $scored = array_slice($scored, 0, $limit, true);
        if ([] === $scored) {
            return [];
        }

        /** @var Product[] $products */
        $products = $this->productRepository->createQueryBuilder('p')
            ->addSelect('photo')
            ->leftJoin('p.photos', 'photo')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', array_keys($scored))
            ->getQuery()
            ->getResult();
        $byId = [];
        foreach ($products as $candidate) {
            $byId[$candidate->getId()] = $candidate;
        }

        $alreadyRelated = $this->relatedIds($product);

        $result = [];
        foreach ($scored as $id => $match) {
            $candidate = $byId[$id] ?? null;
            if (null === $candidate) {
                continue;
            }
            $result[] = [
                'id' => $candidate->getId(),
                'uid' => $candidate->getUid(),
                'title' => $candidate->getTitle(),
                'coverImage' => $candidate->getCoverImage(),
                'actualPrice' => $candidate->getActualPrice(),
                'matchedTerms' => $match['matchedTerms'],
                'score' => $match['score'],
                'suggestedRelationType' => $match['suggestedRelationType'],
                'alreadyRelated' => isset($alreadyRelated[$id]),
            ];
        }

        return $result;
    }

    /**
     * Vehicles, those matching the product title first. A vehicle is "suggested" when the title
     * names its model, or its brand together with one of its years.
     *
     * @return list<array{id: ?int, automobileType: ?string, brand: ?string, model: ?string, year: ?int, trim: ?string, engineType: ?string, transmissionType: ?string, bodyStyle: ?string, score: int, suggested: bool, alreadyLinked: bool}>
     */
    public function suggestAutomobiles(Product $product, ?string $query = null, int $limit = 100): array
    {
        $qb = $this->automobileRepository->createQueryBuilder('a')
            ->orderBy('a.brand', 'ASC')
            ->addOrderBy('a.model', 'ASC')
            ->addOrderBy('a.year', 'DESC');
        if (null !== $query && '' !== trim($query)) {
            $i = 0;
            foreach (self::tokenize($query, false) as $term) {
                $qb->andWhere(sprintf(
                    'LOWER(a.brand) LIKE :q%1$d OR LOWER(a.model) LIKE :q%1$d OR LOWER(a.trim) LIKE :q%1$d OR a.year LIKE :q%1$d',
                    $i,
                ))->setParameter('q' . $i, '%' . $term . '%');
                ++$i;
            }
        }
        /** @var Automobile[] $automobiles */
        $automobiles = $qb->getQuery()->getResult();

        $title = (string) $product->getTitle();
        $titleTerms = array_flip(self::tokenize($title, false));
        $compactTitle = self::compact($title);
        $years = self::extractYears($title);
        $linked = $this->linkedAutomobileIds($product);

        $modelMatches = [];
        foreach ($automobiles as $index => $automobile) {
            $model = self::compact((string) $automobile->getModel());
            $modelMatches[$index] = '' !== $model && str_contains($compactTitle, $model);
        }
        // When the title names a known model, brand + year alone no longer suggests the
        // brand's other models ("Mazda 6 2014-2016" must not suggest a 2016 Mazda3).
        $titleNamesAModel = in_array(true, $modelMatches, true);

        $result = [];
        foreach ($automobiles as $index => $automobile) {
            $brandMatch = '' !== (string) $automobile->getBrand()
                && isset($titleTerms[self::normalize((string) $automobile->getBrand())]);
            $modelMatch = $modelMatches[$index];
            $yearMatch = null !== $automobile->getYear() && in_array($automobile->getYear(), $years, true);
            $trim = self::compact((string) $automobile->getTrim());
            $trimMatch = '' !== $trim && str_contains($compactTitle, $trim);

            $score = ($modelMatch ? 3 : 0) + ($brandMatch ? 2 : 0) + ($yearMatch ? 1 : 0) + ($trimMatch ? 1 : 0);
            // A title that lists years excludes the vehicle's other years.
            $yearExcluded = [] !== $years && null !== $automobile->getYear() && !$yearMatch;

            $result[] = [
                'id' => $automobile->getId(),
                'automobileType' => $automobile->getAutomobileType(),
                'brand' => $automobile->getBrand(),
                'model' => $automobile->getModel(),
                'year' => $automobile->getYear(),
                'trim' => $automobile->getTrim(),
                'engineType' => $automobile->getEngyneType(),
                'transmissionType' => $automobile->getTransmissionType(),
                'bodyStyle' => $automobile->getBodyStyle(),
                'score' => $score,
                'suggested' => !$yearExcluded && ($modelMatch || (!$titleNamesAModel && $brandMatch && $yearMatch)),
                'alreadyLinked' => isset($linked[$automobile->getId()]),
            ];
        }

        // Stable sort keeps the brand / model / year order within the same score.
        usort($result, static fn (array $a, array $b): int => [$b['suggested'], $b['score']] <=> [$a['suggested'], $a['score']]);

        return array_slice($result, 0, $limit);
    }

    /**
     * Links the products to $product in both directions, so each shows the other as related. Each
     * item's type is one of REQUEST_RELATION_TYPES and is stored per RELATION_DIRECTIONS (e.g. an
     * accessory is "accessories" on the main product and "complementary" on the accessory).
     * Unknown uids, the product itself, repeated uids and links that already exist are skipped.
     *
     * @param array<string, string> $relationTypesByUid related product uid => request relation type
     *
     * @return int number of products newly related to $product
     */
    public function addRelatedProducts(Product $product, array $relationTypesByUid): int
    {
        if ([] === $relationTypesByUid) {
            return 0;
        }

        /** @var Product[] $targets */
        $targets = $this->productRepository->findBy(['uid' => array_keys($relationTypesByUid)]);
        $now = new \DateTime();
        $created = 0;
        $touched = [$product];

        foreach ($targets as $target) {
            if ($target->getId() === $product->getId()) {
                continue;
            }
            [$forward, $reverse] = self::RELATION_DIRECTIONS[$relationTypesByUid[(string) $target->getUid()]]
                ?? self::RELATION_DIRECTIONS[RelatedProduct::RELATION_TYPE_COMPLEMENTARY];
            if ($this->link($product, $target, $forward, $now)) {
                ++$created;
            }
            $this->link($target, $product, $reverse, $now);
            $touched[] = $target;
        }

        $this->entityManager->flush();
        foreach ($touched as $touchedProduct) {
            $this->relatedProductService->invalidate($touchedProduct);
        }

        return $created;
    }

    /**
     * Marks $product compatible with the given vehicles; unknown ids and existing links are skipped.
     *
     * @param array<mixed> $automobileIds raw JSON input; non-numeric entries are ignored
     *
     * @return int number of vehicles newly linked
     */
    public function addCarCompatibilities(Product $product, array $automobileIds): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $automobileIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ([] === $ids) {
            return 0;
        }

        $linked = $this->linkedAutomobileIds($product);
        $created = 0;
        foreach ($this->automobileRepository->findBy(['id' => $ids]) as $automobile) {
            if (isset($linked[$automobile->getId()])) {
                continue;
            }
            $compatibility = (new CarCompatibility())->setAutomobile($automobile);
            $product->addCarCompatibility($compatibility);
            $this->entityManager->persist($compatibility);
            ++$created;
        }
        $this->entityManager->flush();

        return $created;
    }

    /**
     * The product's related products, newest first. The type is the one the admin picks from
     * (REQUEST_RELATION_TYPES): a link stored as complementary here and accessories on the other
     * product reads "main" (the other product is the main product this one is an accessory of).
     *
     * @return list<array{uid: ?string, title: ?string, coverImage: ?string, actualPrice: ?float, relationType: string}>
     */
    public function listRelatedProducts(Product $product): array
    {
        $reverseTypes = [];
        $rows = $this->relatedProductRepository->createQueryBuilder('r')
            ->select('IDENTITY(r.product) AS id', 'r.relationType AS relationType')
            ->andWhere('r.related = :product')
            ->setParameter('product', $product)
            ->getQuery()
            ->getScalarResult();
        foreach ($rows as $row) {
            $reverseTypes[(int) $row['id']] = $row['relationType'];
        }

        $items = [];
        foreach ($this->relatedProductRepository->findForProductWithPhotos($product) as $relation) {
            $related = $relation->getRelated();
            if (null === $related) {
                continue;
            }
            $type = $relation->getRelationType() ?? RelatedProduct::RELATION_TYPE_COMPLEMENTARY;
            if (RelatedProduct::RELATION_TYPE_COMPLEMENTARY === $type
                && RelatedProduct::RELATION_TYPES_ACCESSORIES === ($reverseTypes[$related->getId()] ?? null)) {
                $type = self::RELATION_MAIN;
            }
            $items[] = [
                'uid' => $related->getUid(),
                'title' => $related->getTitle(),
                'coverImage' => $related->getCoverImage(),
                'actualPrice' => $related->getActualPrice(),
                'relationType' => $type,
            ];
        }

        return $items;
    }

    /**
     * Removes the link between the two products in both directions.
     *
     * @return int number of rows removed (0 when they weren't linked)
     */
    public function removeRelatedProduct(Product $product, string $relatedUid): int
    {
        $related = $this->productRepository->findOneBy(['uid' => $relatedUid]);
        if (null === $related) {
            return 0;
        }

        $removed = 0;
        foreach ([[$product, $related], [$related, $product]] as [$from, $to]) {
            foreach ($this->relatedProductRepository->findBy(['product' => $from, 'related' => $to]) as $relation) {
                $from->removeRelatedProduct($relation);
                $this->entityManager->remove($relation);
                ++$removed;
            }
        }
        if (0 === $removed) {
            return 0;
        }

        $this->entityManager->flush();
        $this->relatedProductService->invalidate($product);
        $this->relatedProductService->invalidate($related);

        return $removed;
    }

    /**
     * The vehicles the product is marked compatible with.
     *
     * @return list<array{id: ?int, automobileType: ?string, brand: ?string, model: ?string, year: ?int, trim: ?string, engineType: ?string, transmissionType: ?string, bodyStyle: ?string}>
     */
    public function listCarCompatibilities(Product $product): array
    {
        $items = [];
        foreach ($this->carCompatibilityRepository->findBy(['product' => $product], ['id' => 'DESC']) as $compatibility) {
            $automobile = $compatibility->getAutomobile();
            if (null === $automobile) {
                continue;
            }
            $items[] = [
                'id' => $automobile->getId(),
                'automobileType' => $automobile->getAutomobileType(),
                'brand' => $automobile->getBrand(),
                'model' => $automobile->getModel(),
                'year' => $automobile->getYear(),
                'trim' => $automobile->getTrim(),
                'engineType' => $automobile->getEngyneType(),
                'transmissionType' => $automobile->getTransmissionType(),
                'bodyStyle' => $automobile->getBodyStyle(),
            ];
        }

        return $items;
    }

    public function removeCarCompatibility(Product $product, int $automobileId): bool
    {
        $compatibilities = $this->carCompatibilityRepository->findBy(['product' => $product, 'automobile' => $automobileId]);
        foreach ($compatibilities as $compatibility) {
            $product->removeCarCompatibility($compatibility);
            $this->entityManager->remove($compatibility);
        }
        if ([] === $compatibilities) {
            return false;
        }
        $this->entityManager->flush();

        return true;
    }

    private function link(Product $from, Product $to, string $relationType, \DateTime $now): bool
    {
        $exists = $this->relatedProductRepository->findOneBy(['product' => $from, 'related' => $to]);
        if (null !== $exists) {
            return false;
        }

        $relation = (new RelatedProduct())
            ->setRelated($to)
            ->setRelationType($relationType)
            ->setCreatedAt($now);
        $from->addRelatedProduct($relation);
        $this->entityManager->persist($relation);

        return true;
    }

    /** @return array<int, true> */
    private function relatedIds(Product $product): array
    {
        $rows = $this->relatedProductRepository->createQueryBuilder('r')
            ->select('IDENTITY(r.related) AS id')
            ->andWhere('r.product = :product')
            ->setParameter('product', $product)
            ->getQuery()
            ->getScalarResult();

        return array_fill_keys(array_map(static fn (array $row): int => (int) $row['id'], $rows), true);
    }

    /** @return array<int, true> */
    private function linkedAutomobileIds(Product $product): array
    {
        $rows = $this->carCompatibilityRepository->createQueryBuilder('c')
            ->select('IDENTITY(c.automobile) AS id')
            ->andWhere('c.product = :product')
            ->setParameter('product', $product)
            ->getQuery()
            ->getScalarResult();

        return array_fill_keys(array_map(static fn (array $row): int => (int) $row['id'], $rows), true);
    }

    /**
     * Title keywords with their weight; words after "compatible with" / "for" / "pour" (up to the
     * next comma or bracket) get COMPATIBLE_TERM_WEIGHT.
     *
     * @return array<string, int>
     */
    private static function weightedTitleTerms(string $title): array
    {
        $weights = array_fill_keys(self::tokenize($title), 1);
        foreach (self::compatibleTerms($title) as $term) {
            $weights[$term] = self::COMPATIBLE_TERM_WEIGHT;
        }

        return $weights;
    }

    /**
     * Words of a title's "compatible with …" / "for …" / "pour …" segments (up to the next comma or
     * bracket): what the product fits, e.g. "nothing phone 4a pro" for a case.
     *
     * @return list<string>
     */
    private static function compatibleTerms(string $title): array
    {
        $terms = [];
        if (preg_match_all('/\b(?:compatibles?\s+(?:with|for|avec)|compatibles?|fits?|for|pour)\b([^,;|(\[\]]+)/iu', $title, $segments)) {
            foreach ($segments[1] as $segment) {
                foreach (self::tokenize($segment) as $term) {
                    $terms[$term] = true;
                }
            }
        }

        return array_keys($terms);
    }

    /**
     * The "compatible with" words a title names, when it names enough of them (two or more, and at
     * least TARGET_COVERAGE of the segment) to say the title is the product they describe.
     *
     * @param list<string>        $compatibleTerms
     * @param array<string, int>  $titleTerms      word => position, as array_flip(tokenize())
     *
     * @return list<string>
     */
    private static function namedTerms(array $compatibleTerms, array $titleTerms): array
    {
        if ([] === $compatibleTerms) {
            return [];
        }
        $named = array_values(array_filter($compatibleTerms, static fn (string $term): bool => isset($titleTerms[$term])));

        return count($named) >= 2 && count($named) / count($compatibleTerms) >= self::TARGET_COVERAGE ? $named : [];
    }

    /**
     * Lowercased, accent-free words of a text: words of 3+ letters, or 2+ characters when they hold a
     * digit ("4a", "s23"); stopwords are dropped unless $dropStopwords is false.
     *
     * @return list<string>
     */
    private static function tokenize(string $text, bool $dropStopwords = true): array
    {
        $words = preg_split('/[^a-z0-9]+/', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = [];
        foreach ($words as $word) {
            $hasDigit = 1 === preg_match('/\d/', $word);
            if (strlen($word) < ($hasDigit ? 2 : 3)) {
                continue;
            }
            if ($dropStopwords && in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            $terms[$word] = true;
        }

        return array_keys($terms);
    }

    /**
     * Four-digit years in a text, with ranges such as "2014-2017" expanded.
     *
     * @return list<int>
     */
    private static function extractYears(string $text): array
    {
        $years = [];
        if (preg_match_all('/\b((?:19|20)\d{2})\s*(?:-|–|to|à)\s*((?:19|20)\d{2})\b/u', $text, $ranges, PREG_SET_ORDER)) {
            foreach ($ranges as $range) {
                [$from, $to] = [(int) $range[1], (int) $range[2]];
                if ($from <= $to && $to - $from <= 30) {
                    $years = array_merge($years, range($from, $to));
                }
            }
        }
        if (preg_match_all('/\b(?:19|20)\d{2}\b/', $text, $singles)) {
            $years = array_merge($years, array_map('intval', $singles[0]));
        }

        return array_values(array_unique($years));
    }

    private static function normalize(string $text): string
    {
        $ascii = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);

        return trim(false === $ascii ? strtolower($text) : $ascii);
    }

    /** Lowercase letters and digits only, so "Mazda 6" and "Mazda6" compare equal. */
    private static function compact(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', self::normalize($text));
    }
}
