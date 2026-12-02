<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\ElasticsearchException;
use App\Repository\ProductRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

use function count;
use function in_array;

/**
 * Predicts what a shopper is typing in the product search box. Suggestions come from products only and are of two
 * types: "key" (a brand, just the search keyword) and "product" (a title match, with what the UI needs to render
 * and link a product card: title, slug, condition and cover image). With Elasticsearch on, keys are the brands and
 * product keywords starting with the text and products match a prefix of any title word or keyword; else, or when it
 * fails, keys are brands and products are title or keyword matches from the database. Each normalized query is cached
 * in the "product_search.cache" pool, empty results included: Elasticsearch answers for ELASTICSEARCH_CACHE_TTL
 * (cleared on every index write, see ElasticsearchService::CACHE_TAG), database answers for CACHE_TTL (nothing
 * clears them), and a fallback after an Elasticsearch failure for FALLBACK_CACHE_TTL, so search recovers quickly.
 */
class ProductSearchSuggestionService
{
    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 100;
    public const LIMIT = 8;
    public const CACHE_TTL = 600;
    public const ELASTICSEARCH_CACHE_TTL = 21600;
    public const FALLBACK_CACHE_TTL = 60;

    private const BRAND_LIMIT = 3;
    private const KEYWORD_LIMIT = 2;

    public function __construct(
        private ProductRepository $productRepository,
        private TagAwareCacheInterface $productSearchCache,
        private ProductSearchService $productSearch,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<array{type: 'key', key: string}|array{type: 'product', title: string, slug: ?string, productCondition: ?string, coverImage: ?string}>
     */
    public function suggest(string $query): array
    {
        $normalized = self::normalize($query);

        if (mb_strlen($normalized) < self::MIN_LENGTH) {
            return [];
        }

        return $this->productSearchCache->get(
            'suggest_' . hash('sha256', $normalized),
            function (ItemInterface $item) use ($normalized): array {
                ['suggestions' => $suggestions, 'source' => $source] = $this->search($normalized);
                $item->expiresAfter(match ($source) {
                    'elasticsearch' => self::ELASTICSEARCH_CACHE_TTL,
                    'fallback' => self::FALLBACK_CACHE_TTL,
                    default => self::CACHE_TTL,
                });
                $item->tag(ElasticsearchService::CACHE_TAG);

                return $suggestions;
            },
        );
    }

    public static function normalize(string $query): string
    {
        $query = preg_replace('/\s+/u', ' ', trim($query)) ?? '';

        return mb_strtolower(mb_substr($query, 0, self::MAX_LENGTH));
    }

    /**
     * @return array{suggestions: list<array{type: 'key', key: string}|array{type: 'product', title: string, slug: ?string, productCondition: ?string, coverImage: ?string}>, source: string}
     */
    private function search(string $text): array
    {
        ['keys' => $keys, 'products' => $products, 'source' => $source] = $this->predict($text);

        $suggestions = [];
        $seen = [];
        foreach ($keys as $key) {
            if (!in_array($lower = mb_strtolower($key), $seen, true)) {
                $suggestions[] = ['type' => 'key', 'key' => $key];
                $seen[] = $lower;
            }
        }
        foreach ($products as $product) {
            if (count($suggestions) >= self::LIMIT) {
                break;
            }
            if (in_array($lower = mb_strtolower($product['title']), $seen, true)) {
                continue;
            }
            $suggestions[] = ['type' => 'product'] + $product;
            $seen[] = $lower;
        }

        return ['suggestions' => $suggestions, 'source' => $source];
    }

    /**
     * Keys (brands, then product keywords with Elasticsearch) and products, from Elasticsearch when it is on, else
     * (or when it fails) from the database. "source" is 'elasticsearch', 'fallback' (it failed) or 'database' (it
     * is off), and drives the cache lifetime chosen in suggest().
     *
     * @return array{keys: list<string>, products: list<array{title: string, slug: ?string, productCondition: ?string, coverImage: ?string}>, source: string}
     */
    private function predict(string $text): array
    {
        if ($this->productSearch->isEnabled()) {
            try {
                $predicted = $this->productSearch->predict($text, self::BRAND_LIMIT, self::KEYWORD_LIMIT, self::LIMIT * 2);

                return ['keys' => [...$predicted['brands'], ...$predicted['keywords']], 'products' => $predicted['products'], 'source' => 'elasticsearch'];
            } catch (ElasticsearchException $e) {
                $this->logger->warning('Search suggestions fell back to the database: {message}', ['message' => $e->getMessage()]);
                $source = 'fallback';
            }
        } else {
            $source = 'database';
        }

        // Titles repeat a lot (same product from several sellers), so over-fetch before de-duplicating.
        $rows = $this->productRepository->findTitlesMatching($text, self::LIMIT * 3);
        $covers = $this->productRepository->findCoverImageUrls(array_column($rows, 'id'));

        return [
            'keys' => $this->productRepository->findBrandsStartingWith($text, self::BRAND_LIMIT),
            'products' => array_map(static fn (array $row): array => [
                'title' => $row['title'],
                'slug' => $row['slug'],
                'productCondition' => $row['productCondition'],
                'coverImage' => $covers[$row['id']] ?? null,
            ], $rows),
            'source' => $source,
        ];
    }
}
