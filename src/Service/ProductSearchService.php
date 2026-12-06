<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Product;
use App\Exception\ElasticsearchException;
use App\Filter\ProductNewArrivalsFilter;
use stdClass;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function ceil;
use function floor;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function preg_split;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function Symfony\Component\String\u;
use function usort;

/**
 * Storefront product search on the Elasticsearch index: full-text over the title, brand, keywords, features,
 * specifications, variants, compatible cars and description (typos and partial last words tolerated), the same
 * filters as the catalog listing, and products returned ready for the product card (no database query).
 *
 * Every search also returns the filters the shopper can still apply, with their accepted values and counts, and the
 * product keywords of the matching products. Filters are faceted: the active filters only narrow the hits
 * (post_filter), and each filter's values are counted under every other active filter, so choosing a brand still
 * lists the other brands.
 */
class ProductSearchService
{
    /**
     * What a hit carries back: the product card, plus what links it (iri for the wishlist, uid). The card's rating is
     * the store's own reviews: productRate (sum of the live rates) / totalRates (how many).
     */
    public const CARD_FIELDS = [
        'uid', 'id', 'iri', 'slug', 'title', 'coverImage', 'actualPrice', 'lastPrice', 'amountSaved', 'productCondition',
        'sellerChoice', 'primeDelivery', 'extendedWarranty', 'productRate', 'totalRates', 'brand', 'category',
        'subcategory', 'dealPrice', 'onDeal', 'dealPercent', 'dealEndsAt', 'dealCampaign', 'variantCount', 'fromPrice',
    ];

    /** Fields the text is searched in, with their weight. */
    private const TEXT_FIELDS = [
        'title^4', 'brand^3', 'keywords^3', 'variants^2', 'features^1.5', 'specifications^1.5', 'compatibleCars^1.5', 'description',
    ];

    private const AVAILABLE = ['term' => ['isAvailable' => true]];

    public const FILTER_TERM = 'term';
    public const FILTER_RANGE = 'range';
    public const FILTER_BOOLEAN = 'boolean';

    /**
     * The filters a search returns, in display order. The name is also the query string parameter (name[] for a
     * multiple-choice filter; price is minPrice / maxPrice).
     * term: [type, field the values are counted on, at most this many values, several values may be chosen].
     */
    public const FILTERS = [
        'category' => [self::FILTER_TERM, 'category.title.exact', 50, false],
        'subcategory' => [self::FILTER_TERM, 'subcategory.title.exact', 50, false],
        'brand' => [self::FILTER_TERM, 'brand.exact', 50, true],
        'price' => [self::FILTER_RANGE],
        'productCondition' => [self::FILTER_TERM, 'productCondition', 10, false],
        'size' => [self::FILTER_TERM, 'sizeOptions', 50, true],
        'sellerChoice' => [self::FILTER_BOOLEAN],
        'primeDelivery' => [self::FILTER_BOOLEAN],
        'newArrivals' => [self::FILTER_BOOLEAN],
        'acceptReturn' => [self::FILTER_BOOLEAN],
        'extendedWarranty' => [self::FILTER_BOOLEAN],
        'onDeal' => [self::FILTER_BOOLEAN],
    ];

    /** Every product condition, in display order: an essential condition filter offers them all. */
    public const CONDITIONS = [Product::PRODUCT_CONDITION_NEW, Product::PRODUCT_CONDITION_REFURBISHED, Product::PRODUCT_CONDITION_USED];

    /** At most this many of a product's keywords are matched to find similar products. */
    public const SIMILAR_KEYWORD_LIMIT = 20;

    /** Keywords returned with a search, and how many are read to pick them from. */
    public const KEYWORD_LIMIT = 12;
    private const KEYWORD_CANDIDATES = 40;

    // Elasticsearch refuses from + size beyond this (index.max_result_window).
    private const MAX_RESULT_WINDOW = 10000;

    /**
     * Results are cached this long; any index write clears them at once (ElasticsearchService::CACHE_TAG), so the
     * lifetime only bounds what a write could not clear (e.g. an index changed by hand).
     */
    public const CACHE_TTL = 21600;

    /**
     * @param list<string> $conditionCategories categories (titles, case and accents ignored) whose products are
     *                                          chosen by their condition: when the results hold some, the condition
     *                                          filter is essential (search_condition_categories in services.yaml)
     */
    public function __construct(
        private readonly ElasticsearchService $elasticsearch,
        private readonly ?TagAwareCacheInterface $productSearchCache = null,
        private readonly array $conditionCategories = ['Electronique', 'Ordinateur'],
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->elasticsearch->isEnabled();
    }

    /**
     * @return array{
     *     totalItems: int,
     *     member: list<array<string, mixed>>,
     *     filters: list<array<string, mixed>>,
     *     keywords: list<string>
     * }
     *
     * @throws ElasticsearchException when Elasticsearch is disabled, unreachable or refuses the query
     */
    public function search(ProductSearchCriteria $criteria): array
    {
        $from = ($criteria->page - 1) * $criteria->itemsPerPage;
        $size = $from + $criteria->itemsPerPage > self::MAX_RESULT_WINDOW ? 0 : $criteria->itemsPerPage;
        $body = self::buildQuery($criteria, $from, $size);
        $run = function () use ($body, $criteria): array {
            $result = $this->elasticsearch->search($body);

            return [
                'totalItems' => (int) ($result['hits']['total']['value'] ?? 0),
                'member' => self::cards($result),
                'filters' => self::filters($result, $criteria, $this->conditionCategories),
                'keywords' => self::keywords($result, $criteria->query),
            ];
        };

        // "newArrivals" uses a relative date ("now-30d/d"), at most a day off within the cache lifetime.
        return $this->cached('search_', [$body, $this->conditionCategories], $run);
    }

    /**
     * Products sharing keywords with a product (itself left out), the most keywords in common first: a product with
     * the same keyword ranks above one whose keyword only contains it, and that one above a title mentioning it.
     *
     * @param list<string> $keywords the product's keywords
     *
     * @return array{totalItems: int, member: list<array<string, mixed>>}
     *
     * @throws ElasticsearchException when Elasticsearch is disabled, unreachable or refuses the query
     */
    public function similar(int $productId, array $keywords, int $page = 1, int $itemsPerPage = ProductSearchCriteria::DEFAULT_ITEMS_PER_PAGE): array
    {
        $keywords = self::distinctKeywords($keywords);
        if ([] === $keywords) {
            return ['totalItems' => 0, 'member' => []];
        }

        $from = (max(1, $page) - 1) * $itemsPerPage;
        $size = $from + $itemsPerPage > self::MAX_RESULT_WINDOW ? 0 : $itemsPerPage;
        $body = self::buildSimilarQuery($productId, $keywords, $from, $size);

        return $this->cached('similar_', $body, function () use ($body): array {
            $result = $this->elasticsearch->search($body);

            return [
                'totalItems' => (int) ($result['hits']['total']['value'] ?? 0),
                'member' => self::cards($result),
            ];
        });
    }

    /**
     * @param list<string> $keywords distinct, non-empty
     *
     * @return array<string, mixed> the Elasticsearch request body
     */
    public static function buildSimilarQuery(int $productId, array $keywords, int $from, int $size): array
    {
        $should = [];
        foreach ($keywords as $keyword) {
            // Same keyword (case and accents ignored), then a keyword containing it, then a title mentioning it.
            $should[] = ['term' => ['keywords.raw' => ['value' => $keyword, 'boost' => 3]]];
            $should[] = ['match_phrase' => ['keywords' => ['query' => $keyword, 'boost' => 2]]];
            $should[] = ['match_phrase' => ['title' => ['query' => $keyword, 'boost' => 1]]];
        }

        return [
            'from' => $from,
            'size' => $size,
            'track_total_hits' => true,
            '_source' => self::CARD_FIELDS,
            'query' => ['bool' => [
                'filter' => [self::AVAILABLE],
                'must_not' => [['term' => ['id' => $productId]]],
                'should' => $should,
                'minimum_should_match' => 1,
            ]],
            'sort' => self::sort(ProductSearchCriteria::ORDER_RELEVANCE),
        ];
    }

    /**
     * Trimmed, without blanks or repeats (case and accents ignored), at most SIMILAR_KEYWORD_LIMIT.
     *
     * @param array<mixed> $keywords
     *
     * @return list<string>
     */
    private static function distinctKeywords(array $keywords): array
    {
        $distinct = [];
        foreach ($keywords as $keyword) {
            if (!is_string($keyword) || '' === ($keyword = trim($keyword))) {
                continue;
            }
            $distinct[self::fold($keyword)] ??= $keyword;
        }

        return array_slice(array_values($distinct), 0, self::SIMILAR_KEYWORD_LIMIT);
    }

    /**
     * Runs $run once per distinct $key until the index changes (CACHE_TAG) or CACHE_TTL passes. A failure throws and
     * caches nothing.
     *
     * @template T of array
     *
     * @param callable(): T $run
     *
     * @return T
     */
    private function cached(string $prefix, mixed $key, callable $run): array
    {
        if (null === $this->productSearchCache) {
            return $run();
        }

        return $this->productSearchCache->get(
            $prefix . hash('sha256', (string) json_encode($key)),
            static function (ItemInterface $item) use ($run): array {
                $item->expiresAfter(self::CACHE_TTL);
                $item->tag(ElasticsearchService::CACHE_TAG);

                return $run();
            },
        );
    }

    /**
     * Search-box predictions in one request: the products whose title (or keywords) start with what is typed, and
     * the brands and product keywords starting with it, as written in the catalog.
     *
     * @return array{
     *     brands: list<string>,
     *     keywords: list<string>,
     *     products: list<array{title: string, slug: ?string, productCondition: ?string, coverImage: ?string}>
     * }
     *
     * @throws ElasticsearchException
     */
    public function predict(string $text, int $brandLimit, int $keywordLimit, int $productLimit): array
    {
        $available = ['term' => ['isAvailable' => true]];
        $result = $this->elasticsearch->search([
            'size' => $productLimit,
            '_source' => ['title', 'slug', 'productCondition', 'coverImage'],
            'query' => [
                'bool' => [
                    'filter' => [$available],
                    'should' => [
                        ['multi_match' => [
                            'query' => $text,
                            'type' => 'bool_prefix',
                            'fields' => ['title.autocomplete^3', 'title.autocomplete._2gram^3', 'title.autocomplete._3gram^3'],
                            'operator' => 'and',
                        ]],
                        ['prefix' => ['keywords.raw' => ['value' => $text, 'boost' => 2]]],
                        ['prefix' => ['brand.raw' => ['value' => $text]]],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
            // Titles repeat (same product from several sellers): one suggestion per title.
            'collapse' => ['field' => 'title.raw'],
            // Over the whole catalog, not only the products above: "app" is a brand prefix, not a title word.
            'aggs' => ['catalog' => ['global' => new stdClass(), 'aggs' => [
                'brands' => [
                    'filter' => ['bool' => ['filter' => [$available, ['prefix' => ['brand.raw' => $text]]]]],
                    'aggs' => ['values' => ['terms' => ['field' => 'brand.exact', 'size' => $brandLimit]]],
                ],
                'keywords' => [
                    'filter' => ['bool' => ['filter' => [$available, ['prefix' => ['keywords.raw' => $text]]]]],
                    // A product's other keywords come along: more than needed, filtered below.
                    'aggs' => ['values' => ['terms' => ['field' => 'keywords.exact', 'size' => 50]]],
                ],
            ]]],
        ]);

        $products = [];
        foreach ($result['hits']['hits'] ?? [] as $hit) {
            $source = $hit['_source'] ?? [];
            if (!is_array($source) || !isset($source['title'])) {
                continue;
            }
            $products[] = [
                'title' => (string) $source['title'],
                'slug' => $source['slug'] ?? null,
                'productCondition' => $source['productCondition'] ?? null,
                'coverImage' => $source['coverImage'] ?? null,
            ];
        }

        $buckets = static fn (string $name): array => array_values(array_filter(array_map(
            static fn (mixed $bucket): ?string => is_array($bucket) && isset($bucket['key']) ? (string) $bucket['key'] : null,
            $result['aggregations']['catalog'][$name]['values']['buckets'] ?? [],
        )));
        $prefix = self::fold($text);
        $keywords = array_values(array_filter(
            $buckets('keywords'),
            static fn (string $keyword): bool => str_starts_with(self::fold($keyword), $prefix),
        ));

        return [
            'brands' => array_slice($buckets('brands'), 0, $brandLimit),
            'keywords' => array_slice($keywords, 0, $keywordLimit),
            'products' => $products,
        ];
    }

    /** Lower case without accents, like the index's "folded" normalizer. */
    private static function fold(string $text): string
    {
        return (string) u($text)->ascii()->lower();
    }

    /**
     * @return array<string, mixed> the Elasticsearch request body
     */
    public static function buildQuery(ProductSearchCriteria $criteria, int $from, int $size): array
    {
        $active = self::activeFilters($criteria);
        $bool = ['filter' => [self::AVAILABLE]];
        // A campaign page: every count and filter is within the campaign.
        if (null !== $criteria->deal) {
            $bool['filter'][] = ['term' => ['dealCampaign.slug' => $criteria->deal]];
        }
        // A collection page: its products only (none when it is unknown or inactive).
        if (null !== $criteria->productIds) {
            $bool['filter'][] = ['terms' => ['id' => $criteria->productIds]];
        }
        if ('' !== $criteria->query) {
            $bool['should'] = [
                // Every word somewhere in one field, with typos tolerated ("ordinatuer").
                ['multi_match' => [
                    'query' => $criteria->query,
                    'type' => 'best_fields',
                    'fields' => self::TEXT_FIELDS,
                    'operator' => 'and',
                    'fuzziness' => 'AUTO',
                    'prefix_length' => 1,
                ]],
                // Words spread over several fields ("lenovo mini pc": brand + keywords).
                ['multi_match' => [
                    'query' => $criteria->query,
                    'type' => 'cross_fields',
                    'fields' => self::TEXT_FIELDS,
                    'operator' => 'and',
                ]],
                // The last word still being typed ("lenovo think").
                ['multi_match' => [
                    'query' => $criteria->query,
                    'type' => 'bool_prefix',
                    'fields' => ['title.autocomplete^2', 'title.autocomplete._2gram^2', 'title.autocomplete._3gram^2'],
                    'operator' => 'and',
                ]],
            ];
            $bool['minimum_should_match'] = 1;
        }

        $body = [
            'from' => $from,
            'size' => $size,
            'track_total_hits' => true,
            '_source' => self::CARD_FIELDS,
            'query' => ['bool' => $bool],
            'sort' => self::sort($criteria->order),
            'aggs' => self::aggregations($active),
        ];
        if ([] !== $active) {
            $body['post_filter'] = self::allOf($active);
        }

        return $body;
    }

    /**
     * The clause of each active filter, by filter name.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function activeFilters(ProductSearchCriteria $criteria): array
    {
        $active = [];
        if (null !== $criteria->category) {
            $active['category'] = ['term' => ['category.title' => $criteria->category]];
        }
        if (null !== $criteria->subcategory) {
            $active['subcategory'] = ['term' => ['subcategory.title' => $criteria->subcategory]];
        }
        if ([] !== $criteria->brands) {
            // brand.raw folds case and accents, the query values too.
            $active['brand'] = ['terms' => ['brand.raw' => $criteria->brands]];
        }
        // Same bounds as the catalog's price filter: the displayed price is a whole unit (999.6 shows as 1000).
        $price = [];
        if (null !== $criteria->minPrice) {
            $price['gte'] = $criteria->minPrice - 0.5;
        }
        if (null !== $criteria->maxPrice) {
            $price['lt'] = $criteria->maxPrice + 0.5;
        }
        if ([] !== $price) {
            // What the shopper pays: the deal price while a deal is live.
            $active['price'] = ['range' => ['effectivePrice' => $price]];
        }
        if (null !== $criteria->productCondition) {
            $active['productCondition'] = ['term' => ['productCondition' => $criteria->productCondition]];
        }
        if ([] !== $criteria->sizes) {
            $active['size'] = ['terms' => ['sizeOptions' => $criteria->sizes]];
        }
        foreach (self::FILTERS as $name => $filter) {
            if (self::FILTER_BOOLEAN === $filter[0] && self::isFlagSet($criteria, $name)) {
                $active[$name] = self::booleanClause($name);
            }
        }

        return $active;
    }

    private static function isFlagSet(ProductSearchCriteria $criteria, string $name): bool
    {
        return match ($name) {
            'sellerChoice' => $criteria->sellerChoice,
            'primeDelivery' => $criteria->primeDelivery,
            'newArrivals' => $criteria->newArrivals,
            'acceptReturn' => $criteria->acceptReturn,
            'extendedWarranty' => $criteria->extendedWarranty,
            'onDeal' => $criteria->onDeal,
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function booleanClause(string $name): array
    {
        return 'newArrivals' === $name
            ? ['range' => ['createdAt' => ['gte' => sprintf('now-%dd/d', ProductNewArrivalsFilter::NEW_ARRIVALS_DAYS)]]]
            : ['term' => [$name => true]];
    }

    /**
     * @param array<array-key, array<string, mixed>> $clauses
     *
     * @return array<string, mixed>
     */
    private static function allOf(array $clauses): array
    {
        return [] === $clauses ? ['match_all' => new stdClass()] : ['bool' => ['filter' => array_values($clauses)]];
    }

    /**
     * Each filter's values under the other active filters, and the keywords of the hits (all filters applied).
     *
     * @param array<string, array<string, mixed>> $active
     *
     * @return array<string, mixed>
     */
    private static function aggregations(array $active): array
    {
        $aggs = [];
        foreach (self::FILTERS as $name => $filter) {
            $others = array_diff_key($active, [$name => true]);
            $aggs[$name] = match ($filter[0]) {
                self::FILTER_TERM => ['filter' => self::allOf($others), 'aggs' => ['values' => ['terms' => ['field' => $filter[1], 'size' => $filter[2]]]]],
                self::FILTER_RANGE => ['filter' => self::allOf($others), 'aggs' => ['values' => ['stats' => ['field' => 'effectivePrice']]]],
                default => ['filter' => self::allOf(array_merge(array_values($others), [self::booleanClause($name)]))],
            };
        }
        $aggs['keywords'] = ['filter' => self::allOf($active), 'aggs' => ['values' => ['terms' => ['field' => 'keywords.exact', 'size' => self::KEYWORD_CANDIDATES]]]];

        return $aggs;
    }

    /**
     * The filters the shopper can apply to these results, with their accepted values. A filter with nothing to
     * offer is left out, unless it is active (so it can be removed). "essential" marks a filter the storefront
     * must put forward: the condition, when the results hold electronics or computers (see $conditionCategories).
     *
     * @param array<mixed> $result
     * @param list<string> $conditionCategories
     *
     * @return list<array<string, mixed>>
     */
    private static function filters(array $result, ProductSearchCriteria $criteria, array $conditionCategories = []): array
    {
        $aggs = is_array($result['aggregations'] ?? null) ? $result['aggregations'] : [];
        $filters = [];
        foreach (self::FILTERS as $name => $filter) {
            $agg = is_array($aggs[$name] ?? null) ? $aggs[$name] : [];
            if (self::FILTER_TERM === $filter[0]) {
                $selected = match ($name) {
                    'category' => (array) $criteria->category,
                    'subcategory' => (array) $criteria->subcategory,
                    'productCondition' => (array) $criteria->productCondition,
                    'brand' => $criteria->brands,
                    'size' => $criteria->sizes,
                    default => [],
                };
                $values = self::termValues($agg['values']['buckets'] ?? [], $selected);
                if ([] !== $values) {
                    $filters[] = ['name' => $name, 'type' => self::FILTER_TERM, 'multiple' => $filter[3], 'essential' => false, 'values' => $values];
                }
            } elseif (self::FILTER_RANGE === $filter[0]) {
                $stats = $agg['values'] ?? [];
                $hasPrices = is_numeric($stats['min'] ?? null) && is_numeric($stats['max'] ?? null);
                if ($hasPrices || null !== $criteria->minPrice || null !== $criteria->maxPrice) {
                    $filters[] = [
                        'name' => $name,
                        'type' => self::FILTER_RANGE,
                        'essential' => false,
                        'min' => $hasPrices ? floor((float) $stats['min']) : null,
                        'max' => $hasPrices ? ceil((float) $stats['max']) : null,
                        'selected' => ['min' => $criteria->minPrice, 'max' => $criteria->maxPrice],
                    ];
                }
            } else {
                $count = (int) ($agg['doc_count'] ?? 0);
                $isSelected = self::isFlagSet($criteria, $name);
                if ($count > 0 || $isSelected) {
                    $filters[] = ['name' => $name, 'type' => self::FILTER_BOOLEAN, 'essential' => false, 'count' => $count, 'selected' => $isSelected];
                }
            }
        }

        return self::conditionCategoriesFound($filters, $criteria, $conditionCategories)
            ? self::withEssentialCondition($filters, $criteria)
            : $filters;
    }

    /**
     * Whether the shopper browses a condition category, or (none chosen) the results hold products of one.
     *
     * @param list<array<string, mixed>> $filters
     * @param list<string>               $conditionCategories
     */
    private static function conditionCategoriesFound(array $filters, ProductSearchCriteria $criteria, array $conditionCategories): bool
    {
        $wanted = array_map(self::fold(...), $conditionCategories);
        if (null !== $criteria->category) {
            return in_array(self::fold($criteria->category), $wanted, true);
        }
        foreach ($filters as $filter) {
            if ('category' !== $filter['name']) {
                continue;
            }
            foreach ($filter['values'] as $value) {
                if ($value['count'] > 0 && in_array(self::fold($value['value']), $wanted, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The condition filter first, marked essential, offering every condition (those without results at 0).
     *
     * @param list<array<string, mixed>> $filters
     *
     * @return list<array<string, mixed>>
     */
    private static function withEssentialCondition(array $filters, ProductSearchCriteria $criteria): array
    {
        $found = [];
        $others = [];
        foreach ($filters as $filter) {
            if ('productCondition' === $filter['name']) {
                foreach ($filter['values'] as $value) {
                    $found[self::fold($value['value'])] = $value;
                }
            } else {
                $others[] = $filter;
            }
        }
        $selected = null !== $criteria->productCondition ? self::fold($criteria->productCondition) : null;
        $values = [];
        foreach (self::CONDITIONS as $condition) {
            $values[] = $found[$condition] ?? ['value' => $condition, 'count' => 0, 'selected' => $condition === $selected];
            unset($found[$condition]);
        }
        // A condition outside the known ones (data entered by hand) is still offered.
        $values = array_merge($values, array_values($found));

        return [
            ['name' => 'productCondition', 'type' => self::FILTER_TERM, 'multiple' => false, 'essential' => true, 'values' => $values],
            ...$others,
        ];
    }

    /**
     * Bucket values, the most frequent first, spellings differing only by case or accents merged (the filter folds
     * them). A chosen value without hits is kept, with 0, so it can be unchosen.
     *
     * @param list<string> $selected
     *
     * @return list<array{value: string, count: int, selected: bool}>
     */
    private static function termValues(mixed $buckets, array $selected): array
    {
        $chosen = array_map(self::fold(...), $selected);
        $values = [];
        foreach (is_array($buckets) ? $buckets : [] as $bucket) {
            if (!is_array($bucket) || !isset($bucket['key']) || '' === ($value = trim((string) $bucket['key']))) {
                continue;
            }
            $key = self::fold($value);
            if (array_key_exists($key, $values)) {
                $values[$key]['count'] += (int) ($bucket['doc_count'] ?? 0);
                continue;
            }
            $values[$key] = ['value' => $value, 'count' => (int) ($bucket['doc_count'] ?? 0), 'selected' => in_array($key, $chosen, true)];
        }
        foreach ($selected as $value) {
            if (!array_key_exists(self::fold($value), $values)) {
                $values[self::fold($value)] = ['value' => $value, 'count' => 0, 'selected' => true];
            }
        }

        return array_values($values);
    }

    /**
     * Product keywords of the results (spellings merged, the query itself left out), those containing a searched
     * word first, then by how many products carry them.
     *
     * @param array<mixed> $result
     *
     * @return list<string>
     */
    private static function keywords(array $result, string $query): array
    {
        $folded = self::fold($query);
        $words = array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', $folded) ?: [],
            static fn (string $word): bool => strlen($word) >= 2,
        ));

        $keywords = [];
        foreach ($result['aggregations']['keywords']['values']['buckets'] ?? [] as $position => $bucket) {
            if (!is_array($bucket) || !isset($bucket['key']) || '' === ($keyword = trim((string) $bucket['key']))) {
                continue;
            }
            $key = self::fold($keyword);
            if ($key === $folded || array_key_exists($key, $keywords)) {
                continue;
            }
            $matches = [] !== array_filter($words, static fn (string $word): bool => str_contains($key, $word));
            $keywords[$key] = ['keyword' => $keyword, 'matches' => $matches, 'position' => $position];
        }

        $keywords = array_values($keywords);
        usort($keywords, static fn (array $a, array $b): int => [$b['matches'], $a['position']] <=> [$a['matches'], $b['position']]);

        return array_slice(array_map(static fn (array $k): string => $k['keyword'], $keywords), 0, self::KEYWORD_LIMIT);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function sort(string $order): array
    {
        $sort = match ($order) {
            ProductSearchCriteria::ORDER_NEWEST => [['createdAt' => 'desc']],
            ProductSearchCriteria::ORDER_PRICE_ASC => [['effectivePrice' => ['order' => 'asc', 'missing' => '_last']]],
            ProductSearchCriteria::ORDER_PRICE_DESC => [['effectivePrice' => ['order' => 'desc', 'missing' => '_last']]],
            ProductSearchCriteria::ORDER_DISCOUNT => [['dealPercent' => ['order' => 'desc', 'missing' => '_last']], ['createdAt' => 'desc']],
            default => [['_score' => 'desc'], ['createdAt' => 'desc']],
        };
        // Stable pages: equal values always come back in the same order.
        $sort[] = ['uid' => 'asc'];

        return $sort;
    }

    /**
     * @param array<mixed> $result
     *
     * @return list<array<string, mixed>>
     */
    private static function cards(array $result): array
    {
        $cards = [];
        foreach ($result['hits']['hits'] ?? [] as $hit) {
            $source = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            // The storefront links products by their API IRI, like in the product:read payload.
            $cards[] = ['@id' => $source['iri'] ?? null] + $source;
        }

        return $cards;
    }
}
