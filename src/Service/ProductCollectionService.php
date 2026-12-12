<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Product;
use App\Entity\ProductCollection;
use App\Entity\ProductCollectionItem;
use App\Repository\ProductCollectionRepository;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

use function array_diff_key;
use function array_flip;
use function count;
use function ctype_digit;
use function in_array;
use function trim;

/**
 * The products of a collection, added and removed one at a time from the manager, its slug, its public view and its
 * storefront clicks.
 */
class ProductCollectionService
{
    /** A visitor's clicks on the same collection count once per this window. */
    public const CLICK_WINDOW_SECONDS = 1800;

    /** Products embedded in a public collection by default, and at most (the rest come from the search). */
    public const DEFAULT_EMBEDDED_PRODUCTS = 12;
    public const MAX_EMBEDDED_PRODUCTS = 48;

    /** Path segments of /api/collections/... that a slug must not take. */
    private const RESERVED_SLUGS = ['gifts', 'homepage'];

    /** Search-only text of the product document, not needed on a card. */
    private const SEARCH_ONLY_FIELDS = ['iri', 'description', 'keywords', 'features', 'specifications', 'variants', 'compatibleCars'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductCollectionRepository $collectionRepository,
        private readonly RequestThrottleService $throttle,
        private readonly SluggerInterface $slugger,
        private readonly ProductSearchDocumentBuilder $documentBuilder,
    ) {
    }

    /**
     * Gives the collection a unique slug from its title when it has none (kept afterwards, even when the title
     * changes). Not flushed.
     */
    public function assignSlug(ProductCollection $collection): void
    {
        if (null !== $collection->getSlug()) {
            return;
        }
        $base = (string) $this->slugger->slug((string) $collection->getTitle())->lower()->truncate(140)->trimEnd('-');
        // Only digits would read as an id, and gifts / homepage are other routes.
        if ('' === $base || ctype_digit($base) || in_array($base, self::RESERVED_SLUGS, true)) {
            $base = trim('collection-' . $base, '-');
        }
        $slug = $base;
        for ($i = 2; $this->collectionRepository->isSlugTaken($slug, $collection->getId()); ++$i) {
            $slug = $base . '-' . $i;
        }
        $collection->setSlug($slug);
    }

    /**
     * What the storefront and the app show of an active collection, with its first available products (in the
     * collection's order) as product cards, the same as the search results.
     *
     * @param int|null $productLimit how many products to embed (null: none)
     *
     * @return array<string, mixed>
     */
    public function publicView(ProductCollection $collection, ?int $productLimit = null): array
    {
        $view = [
            'id' => $collection->getId(),
            'slug' => $collection->getSlug(),
            'type' => $collection->getType(),
            'title' => $collection->getTitle(),
            'description' => $collection->getDescription(),
            'imageUrl' => $collection->getImageUrl(),
            'color' => $collection->getColor(),
            'productCount' => $collection->getProductCount(),
            'displayOnHomePage' => $collection->isDisplayOnHomePage(),
        ];
        if (null !== $productLimit) {
            $view['products'] = $this->productCards($collection, $productLimit);
        }

        return $view;
    }

    /**
     * The collection's available products, in its order, as storefront product cards.
     *
     * @return list<array<string, mixed>>
     */
    public function productCards(ProductCollection $collection, int $limit): array
    {
        $cards = [];
        foreach ($collection->getItems() as $item) {
            if (count($cards) >= $limit) {
                break;
            }
            $product = $item->getProduct();
            if (false === $product->isAvailable()) {
                continue;
            }
            $document = $this->documentBuilder->build($product);
            // Linked by its API IRI, like a search hit.
            $cards[] = ['@id' => $document['iri'] ?? null] + array_diff_key($document, array_flip(self::SEARCH_ONLY_FIELDS));
        }

        return $cards;
    }

    /**
     * Counts a storefront click on an active collection, once per visitor ($visitorKey, e.g. the client IP) per
     * CLICK_WINDOW_SECONDS so reloads and double clicks do not inflate it.
     *
     * @return bool whether the click was counted
     */
    public function recordClick(ProductCollection $collection, ?string $visitorKey): bool
    {
        if (!$this->throttle->allow('collection-click:' . $collection->getId() . ':' . ($visitorKey ?? ''), 1, self::CLICK_WINDOW_SECONDS)) {
            return false;
        }
        $this->collectionRepository->incrementClickCount($collection);

        return true;
    }

    /**
     * The collection's products, in the order they were added, as the manager lists them.
     *
     * @return list<array<string, mixed>>
     */
    public function listProducts(ProductCollection $collection): array
    {
        $products = [];
        foreach ($collection->getItems() as $item) {
            $product = $item->getProduct();
            $products[] = [
                'id' => $product->getId(),
                'uid' => $product->getUid(),
                'title' => $product->getTitle(),
                'slug' => $product->getSlug(),
                'coverImage' => $product->getCoverImage(),
                'actualPrice' => $product->getActualPrice(),
                'isAvailable' => (bool) $product->isAvailable(),
                'category' => $product->getCategory()?->getTitle(),
                'subcategory' => $product->getSubcategory()?->getTitle(),
                'position' => $item->getPosition(),
                'addedAt' => $item->getAddedAt()->format(DateTimeInterface::ATOM),
            ];
        }

        return $products;
    }

    /**
     * Adds the product at the end of the collection.
     *
     * @return bool false when the product is already in it
     */
    public function addProduct(ProductCollection $collection, Product $product): bool
    {
        $last = 0;
        foreach ($collection->getItems() as $item) {
            if ($item->getProduct()->getId() === $product->getId()) {
                return false;
            }
            $last = max($last, $item->getPosition());
        }

        $item = new ProductCollectionItem($collection, $product, $last + 1);
        $collection->getItems()->add($item);
        $collection->touch();
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        return true;
    }

    /**
     * @return bool false when the product is not in the collection
     */
    public function removeProduct(ProductCollection $collection, Product $product): bool
    {
        foreach ($collection->getItems() as $item) {
            if ($item->getProduct()->getId() === $product->getId()) {
                // orphanRemoval deletes the item.
                $collection->getItems()->removeElement($item);
                $collection->touch();
                $this->entityManager->flush();

                return true;
            }
        }

        return false;
    }
}
