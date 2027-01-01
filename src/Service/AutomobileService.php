<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Automobile;
use App\Repository\AutomobileRepository;
use App\Repository\CarCompatibilityRepository;
use Doctrine\ORM\EntityManagerInterface;

use function array_key_exists;
use function in_array;
use function is_int;
use function is_numeric;
use function is_string;
use function mb_strlen;
use function trim;

/**
 * The vehicles catalogue that automobile products are linked to (CarCompatibility): list, create, edit, delete.
 */
final class AutomobileService
{
    public const TYPES = [
        Automobile::AUTOMOBILE_TYPE_CAR,
        Automobile::AUTOMOBILE_TYPE_MOTORCYCLE,
        Automobile::AUTOMOBILE_TYPE_VAN,
        Automobile::AUTOMOBILE_TYPE_OTHER,
    ];
    public const MIN_YEAR = 1900;
    public const MAX_TEXT_LENGTH = 255;
    public const MAX_PAGE_SIZE = 100;
    public const MAX_URL_LENGTH = 2048;

    /** Text fields in the JSON => required. The entity spells the engine field "engyneType". */
    private const TEXT_FIELDS = [
        'brand' => true,
        'model' => true,
        'trim' => false,
        'engineType' => false,
        'transmissionType' => false,
        'bodyStyle' => false,
    ];

    public function __construct(
        private readonly AutomobileRepository $automobileRepository,
        private readonly CarCompatibilityRepository $carCompatibilityRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * One page of vehicles, brand then model then newest year first. `q` matches brand, model, trim or year
     * (every word must match); `type` keeps one automobile type.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public function list(?string $query, ?string $type, int $page, int $pageSize): array
    {
        $page = max(1, $page);
        $pageSize = min(self::MAX_PAGE_SIZE, max(1, $pageSize));

        $qb = $this->automobileRepository->createQueryBuilder('a');
        if (null !== $type && in_array($type, self::TYPES, true)) {
            $qb->andWhere('a.automobileType = :type')->setParameter('type', $type);
        }
        $i = 0;
        foreach (preg_split('/\s+/', mb_strtolower(trim((string) $query))) ?: [] as $term) {
            if ('' === $term) {
                continue;
            }
            $qb->andWhere(sprintf(
                'LOWER(a.brand) LIKE :q%1$d OR LOWER(a.model) LIKE :q%1$d OR LOWER(a.trim) LIKE :q%1$d OR a.year LIKE :q%1$d',
                $i,
            ))->setParameter('q' . $i, '%' . $term . '%');
            ++$i;
        }

        $total = (int) (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();

        /** @var list<Automobile> $automobiles */
        $automobiles = $qb->orderBy('a.brand', 'ASC')
            ->addOrderBy('a.model', 'ASC')
            ->addOrderBy('a.year', 'DESC')
            ->addOrderBy('a.id', 'ASC')
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getResult();

        $counts = $this->productCounts($automobiles);

        return [
            'items' => array_map(fn (Automobile $a): array => $this->view($a, $counts[(int) $a->getId()] ?? 0), $automobiles),
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /** @return array<string, mixed> */
    public function view(Automobile $automobile, ?int $productCount = null): array
    {
        return [
            'id' => $automobile->getId(),
            'automobileType' => $automobile->getAutomobileType(),
            'brand' => $automobile->getBrand(),
            'model' => $automobile->getModel(),
            'year' => $automobile->getYear(),
            'trim' => $automobile->getTrim(),
            'engineType' => $automobile->getEngyneType(),
            'transmissionType' => $automobile->getTransmissionType(),
            'bodyStyle' => $automobile->getBodyStyle(),
            'imageUrl' => $automobile->getImageUrl(),
            'productCount' => $productCount ?? ($this->productCounts([$automobile])[(int) $automobile->getId()] ?? 0),
        ];
    }

    /**
     * Applies the body to a new or existing vehicle and saves it. On create every required field must be sent;
     * on update only the fields sent change.
     *
     * @param array<string, mixed> $body
     *
     * @return array{error: string, field?: string, min?: int, max?: int}|null the refusal, or null once saved
     */
    public function save(Automobile $automobile, array $body, bool $isNew): ?array
    {
        $values = [];

        if ($isNew || array_key_exists('automobileType', $body)) {
            $type = is_string($body['automobileType'] ?? null) ? trim($body['automobileType']) : '';
            if (!in_array($type, self::TYPES, true)) {
                return ['error' => 'invalid_automobile_type', 'field' => 'automobileType'];
            }
            $values['automobileType'] = $type;
        }

        if ($isNew || array_key_exists('year', $body)) {
            $year = $body['year'] ?? null;
            if ('' === $year) {
                $year = null;
            }
            $maxYear = (int) date('Y') + 2;
            if (null !== $year && (!is_numeric($year) || (int) $year != $year || (int) $year < self::MIN_YEAR || (int) $year > $maxYear)) {
                return ['error' => 'invalid_year', 'field' => 'year', 'min' => self::MIN_YEAR, 'max' => $maxYear];
            }
            $values['year'] = null === $year ? null : (int) $year;
        }

        foreach (self::TEXT_FIELDS as $field => $required) {
            if (!$isNew && !array_key_exists($field, $body)) {
                continue;
            }
            $raw = $body[$field] ?? null;
            if (null !== $raw && !is_string($raw)) {
                return ['error' => 'invalid_field', 'field' => $field];
            }
            $text = trim((string) $raw);
            if ($required && '' === $text) {
                return ['error' => 'field_required', 'field' => $field];
            }
            if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
                return ['error' => 'field_too_long', 'field' => $field, 'max' => self::MAX_TEXT_LENGTH];
            }
            $values[$field] = '' === $text ? null : $text;
        }

        // Optional picture: an http(s) URL (from /api/admin/automobile/upload-image), or null / "" to remove it.
        if (array_key_exists('imageUrl', $body)) {
            $url = $body['imageUrl'];
            $url = is_string($url) ? trim($url) : $url;
            if (null !== $url && '' !== $url && (!is_string($url) || mb_strlen($url) > self::MAX_URL_LENGTH
                || false === filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url))) {
                return ['error' => 'invalid_image_url', 'field' => 'imageUrl'];
            }
            $values['imageUrl'] = '' === $url ? null : $url;
        }

        if (array_key_exists('automobileType', $values)) {
            $automobile->setAutomobileType((string) $values['automobileType']);
        }
        if (array_key_exists('year', $values)) {
            $automobile->setYear(is_int($values['year']) ? $values['year'] : null);
        }
        if (array_key_exists('brand', $values)) {
            $automobile->setBrand((string) $values['brand']);
        }
        if (array_key_exists('model', $values)) {
            $automobile->setModel((string) $values['model']);
        }
        if (array_key_exists('trim', $values)) {
            $automobile->setTrim(self::nullableString($values['trim']));
        }
        if (array_key_exists('engineType', $values)) {
            $automobile->setEngyneType(self::nullableString($values['engineType']));
        }
        if (array_key_exists('transmissionType', $values)) {
            $automobile->setTransmissionType(self::nullableString($values['transmissionType']));
        }
        if (array_key_exists('bodyStyle', $values)) {
            $automobile->setBodyStyle(self::nullableString($values['bodyStyle']));
        }
        if (array_key_exists('imageUrl', $values)) {
            $automobile->setImageUrl(self::nullableString($values['imageUrl']));
        }

        if ($this->isDuplicate($automobile)) {
            // Detach a half-applied change so nothing is flushed by accident later in the request.
            if (!$isNew) {
                $this->entityManager->refresh($automobile);
            }

            return ['error' => 'automobile_already_exists'];
        }

        $this->entityManager->persist($automobile);
        $this->entityManager->flush();

        return null;
    }

    /** Deletes the vehicle and its links to products. Returns how many products were unlinked. */
    public function delete(Automobile $automobile): int
    {
        $unlinked = 0;
        $this->entityManager->wrapInTransaction(function () use ($automobile, &$unlinked): void {
            foreach ($this->carCompatibilityRepository->findBy(['automobile' => $automobile]) as $link) {
                $link->getProduct()?->removeCarCompatibility($link);
                $this->entityManager->remove($link);
                ++$unlinked;
            }
            $this->entityManager->remove($automobile);
        });

        return $unlinked;
    }

    /** Same type, brand, model, year and trim (case ignored) as another vehicle. */
    private function isDuplicate(Automobile $automobile): bool
    {
        $qb = $this->automobileRepository->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.automobileType = :type')->setParameter('type', $automobile->getAutomobileType())
            ->andWhere('LOWER(a.brand) = :brand')->setParameter('brand', mb_strtolower((string) $automobile->getBrand()))
            ->andWhere('LOWER(a.model) = :model')->setParameter('model', mb_strtolower((string) $automobile->getModel()));
        null === $automobile->getYear()
            ? $qb->andWhere('a.year IS NULL')
            : $qb->andWhere('a.year = :year')->setParameter('year', $automobile->getYear());
        null === $automobile->getTrim()
            ? $qb->andWhere('a.trim IS NULL')
            : $qb->andWhere('LOWER(a.trim) = :trim')->setParameter('trim', mb_strtolower($automobile->getTrim()));
        if (null !== $automobile->getId()) {
            $qb->andWhere('a.id <> :id')->setParameter('id', $automobile->getId());
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * Number of products linked to each vehicle.
     *
     * @param list<Automobile> $automobiles
     *
     * @return array<int, int>
     */
    private function productCounts(array $automobiles): array
    {
        $ids = array_values(array_filter(array_map(static fn (Automobile $a): ?int => $a->getId(), $automobiles)));
        if ([] === $ids) {
            return [];
        }
        /** @var list<array{id: int|string, total: int|string}> $rows */
        $rows = $this->carCompatibilityRepository->createQueryBuilder('c')
            ->select('IDENTITY(c.automobile) AS id', 'COUNT(c.id) AS total')
            ->andWhere('c.automobile IN (:ids)')->setParameter('ids', $ids)
            ->groupBy('c.automobile')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['id']] = (int) $row['total'];
        }

        return $counts;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
