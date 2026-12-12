<?php

declare(strict_types=1);

namespace App\Service;

use function array_slice;
use function array_unique;
use function array_values;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;

/**
 * What the storefront asks the product search for, read leniently from the query string: a value that cannot be
 * used is ignored rather than rejected (a shared or hand-edited URL must still show results).
 */
final class ProductSearchCriteria
{
    public const ORDER_RELEVANCE = 'relevance';
    public const ORDER_NEWEST = 'newest';
    public const ORDER_PRICE_ASC = 'price_asc';
    public const ORDER_PRICE_DESC = 'price_desc';
    /** Biggest deal discount first. */
    public const ORDER_DISCOUNT = 'discount';
    public const ORDERS = [self::ORDER_RELEVANCE, self::ORDER_NEWEST, self::ORDER_PRICE_ASC, self::ORDER_PRICE_DESC, self::ORDER_DISCOUNT];

    public const DEFAULT_ITEMS_PER_PAGE = 12;
    public const MAX_ITEMS_PER_PAGE = 48;
    public const MAX_QUERY_LENGTH = 200;
    /** At most this many values of a multiple-choice filter (brand[], size[]). */
    public const MAX_VALUES = 20;

    public function __construct(
        public readonly string $query = '',
        public readonly ?string $category = null,
        public readonly ?string $subcategory = null,
        public readonly ?string $productCondition = null,
        public readonly ?float $minPrice = null,
        public readonly ?float $maxPrice = null,
        public readonly bool $sellerChoice = false,
        public readonly bool $primeDelivery = false,
        public readonly bool $newArrivals = false,
        /** @var list<string> */
        public readonly array $brands = [],
        /** @var list<string> */
        public readonly array $sizes = [],
        public readonly bool $acceptReturn = false,
        public readonly bool $extendedWarranty = false,
        /** Products on a live deal only. */
        public readonly bool $onDeal = false,
        /** The products of this deal campaign (its slug), for its storefront page. */
        public readonly ?string $deal = null,
        /** The products of this collection (its slug, or its id), for its storefront page. */
        public readonly ?string $collection = null,
        /** @var list<int>|null only these product ids: the collection's, resolved by the controller (null: no restriction) */
        public readonly ?array $productIds = null,
        public readonly string $order = self::ORDER_RELEVANCE,
        public readonly int $page = 1,
        public readonly int $itemsPerPage = self::DEFAULT_ITEMS_PER_PAGE,
    ) {
    }

    /**
     * @param array<string, mixed> $params the request query string
     */
    public static function fromQuery(array $params): self
    {
        $query = mb_substr(trim((string) preg_replace('/\s+/u', ' ', self::string($params['q'] ?? null) ?? '')), 0, self::MAX_QUERY_LENGTH);
        $order = self::string($params['order'] ?? null);
        // Without text there is no relevance to rank by: newest first, like the catalog.
        $defaultOrder = '' === $query ? self::ORDER_NEWEST : self::ORDER_RELEVANCE;
        $order = in_array($order, self::ORDERS, true) && !('' === $query && self::ORDER_RELEVANCE === $order) ? $order : $defaultOrder;

        return new self(
            query: $query,
            category: self::string($params['category'] ?? null),
            subcategory: self::string($params['subcategory'] ?? null),
            productCondition: self::string($params['productCondition'] ?? null),
            minPrice: self::price($params['minPrice'] ?? null),
            maxPrice: self::price($params['maxPrice'] ?? null),
            sellerChoice: self::flag($params['sellerChoice'] ?? null),
            primeDelivery: self::flag($params['primeDelivery'] ?? null),
            newArrivals: self::flag($params['newArrivals'] ?? null),
            brands: self::strings($params['brand'] ?? null),
            sizes: self::strings($params['size'] ?? null),
            acceptReturn: self::flag($params['acceptReturn'] ?? null),
            extendedWarranty: self::flag($params['extendedWarranty'] ?? null),
            onDeal: self::flag($params['onDeal'] ?? null),
            deal: self::string($params['deal'] ?? null),
            collection: self::collection($params['collection'] ?? null),
            order: $order,
            page: max(1, (int) (self::string($params['page'] ?? null) ?? 1)),
            itemsPerPage: min(self::MAX_ITEMS_PER_PAGE, max(1, (int) (self::string($params['itemsPerPage'] ?? null) ?? self::DEFAULT_ITEMS_PER_PAGE))),
        );
    }

    /**
     * The same criteria limited to these products (a collection's).
     *
     * @param list<int> $productIds
     */
    public function withProductIds(array $productIds): self
    {
        return new self(...[...get_object_vars($this), 'productIds' => $productIds]);
    }

    /** A collection slug or id: lowercase letters, digits and dashes (anything else matches no collection). */
    private static function collection(mixed $value): ?string
    {
        $value = mb_strtolower(self::string($value) ?? '');

        return 1 === preg_match('/^[a-z0-9-]{1,160}$/', $value) ? $value : null;
    }

    private static function string(mixed $value): ?string
    {
        if (!is_string($value) || '' === ($value = trim($value))) {
            return null;
        }

        return mb_substr($value, 0, self::MAX_QUERY_LENGTH);
    }

    /**
     * A multiple-choice filter: brand[]=A&brand[]=B, or a single brand=A.
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        $values = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (null !== ($item = self::string($item))) {
                $values[] = $item;
            }
        }

        return array_slice(array_values(array_unique($values)), 0, self::MAX_VALUES);
    }

    private static function price(mixed $value): ?float
    {
        return is_string($value) && is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : null;
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, ['true', '1'], true);
    }
}
