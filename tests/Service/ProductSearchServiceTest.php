<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ElasticsearchService;
use App\Service\ProductSearchCriteria;
use App\Service\ProductSearchService;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Storefront search on Elasticsearch: query string parsing, the query sent, and the cards returned.
 */
final class ProductSearchServiceTest extends TestCase
{
    public function testReadsTheQueryStringLeniently(): void
    {
        $criteria = ProductSearchCriteria::fromQuery([
            'q' => "  mini \n pc ",
            'category' => ' Informatique ',
            'subcategory' => '',
            'productCondition' => 'refurbished',
            'minPrice' => '100',
            'maxPrice' => 'abc',
            'sellerChoice' => 'true',
            'primeDelivery' => 'false',
            'newArrivals' => '1',
            'order' => 'price_desc',
            'page' => '3',
            'itemsPerPage' => '500',
            'unknown' => ['x'],
        ]);

        self::assertSame('mini pc', $criteria->query);
        self::assertSame('Informatique', $criteria->category);
        self::assertNull($criteria->subcategory);
        self::assertSame(100.0, $criteria->minPrice);
        self::assertNull($criteria->maxPrice);
        self::assertTrue($criteria->sellerChoice);
        self::assertFalse($criteria->primeDelivery);
        self::assertTrue($criteria->newArrivals);
        self::assertSame('price_desc', $criteria->order);
        self::assertSame(3, $criteria->page);
        self::assertSame(ProductSearchCriteria::MAX_ITEMS_PER_PAGE, $criteria->itemsPerPage);
    }

    public function testReadsMultipleChoiceFilters(): void
    {
        $criteria = ProductSearchCriteria::fromQuery(['brand' => ['Lenovo', ' HP ', '', 'Lenovo', ['x']], 'size' => 'M', 'acceptReturn' => 'true', 'extendedWarranty' => '1']);

        self::assertSame(['Lenovo', 'HP'], $criteria->brands);
        self::assertSame(['M'], $criteria->sizes);
        self::assertTrue($criteria->acceptReturn);
        self::assertTrue($criteria->extendedWarranty);
        self::assertFalse(ProductSearchCriteria::fromQuery(['extendedWarranty' => 'no'])->extendedWarranty);
        self::assertSame([], ProductSearchCriteria::fromQuery([])->brands);
    }

    public function testEachFilterIsCountedUnderTheOtherActiveFilters(): void
    {
        $body = ProductSearchService::buildQuery(ProductSearchCriteria::fromQuery([
            'q' => 'pc',
            'brand' => ['Lenovo', 'HP'],
            'size' => ['M'],
            'primeDelivery' => 'true',
        ]), 0, 12);

        $brand = ['terms' => ['brand.raw' => ['Lenovo', 'HP']]];
        $size = ['terms' => ['sizeOptions' => ['M']]];
        $prime = ['term' => ['primeDelivery' => true]];
        self::assertSame([$brand, $size, $prime], $body['post_filter']['bool']['filter']);

        $aggs = $body['aggs'];
        self::assertSame(['bool' => ['filter' => [$size, $prime]]], $aggs['brand']['filter'], 'brands under every filter but brand');
        self::assertSame(['terms' => ['field' => 'brand.exact', 'size' => 50]], $aggs['brand']['aggs']['values']);
        self::assertSame(['bool' => ['filter' => [$brand, $prime]]], $aggs['size']['filter']);
        self::assertSame(['bool' => ['filter' => [$brand, $size, $prime]]], $aggs['category']['filter']);
        self::assertSame('category.title.exact', $aggs['category']['aggs']['values']['terms']['field']);
        self::assertSame(['stats' => ['field' => 'effectivePrice']], $aggs['price']['aggs']['values'], 'what the shopper pays');
        // A yes/no filter counts its own matches under the others.
        self::assertSame(['bool' => ['filter' => [$brand, $size, $prime, ['term' => ['sellerChoice' => true]]]]], $aggs['sellerChoice']['filter']);
        self::assertSame(['bool' => ['filter' => [$brand, $size, $prime]]], $aggs['primeDelivery']['filter']);
        self::assertSame(['bool' => ['filter' => [$brand, $size, $prime]]], $aggs['keywords']['filter'], 'keywords of the hits');

        $none = ProductSearchService::buildQuery(new ProductSearchCriteria(), 0, 12);
        self::assertArrayNotHasKey('post_filter', $none);
        self::assertEquals(['match_all' => new stdClass()], $none['aggs']['brand']['filter']);
    }

    public function testReturnsTheFiltersWithTheirValuesAndTheMatchingKeywords(): void
    {
        $client = new MockHttpClient(static fn (): JsonMockResponse => new JsonMockResponse([
            'hits' => ['total' => ['value' => 5], 'hits' => []],
            'aggregations' => [
                'category' => ['doc_count' => 5, 'values' => ['buckets' => [['key' => 'Informatique', 'doc_count' => 5]]]],
                'subcategory' => ['doc_count' => 5, 'values' => ['buckets' => []]],
                'brand' => ['doc_count' => 9, 'values' => ['buckets' => [
                    ['key' => 'Lenovo', 'doc_count' => 4],
                    ['key' => 'HP', 'doc_count' => 3],
                    ['key' => 'LENOVO', 'doc_count' => 1],
                ]]],
                'price' => ['doc_count' => 5, 'values' => ['count' => 5, 'min' => 85000.4, 'max' => 240000.2]],
                'productCondition' => ['doc_count' => 5, 'values' => ['buckets' => [['key' => 'refurbished', 'doc_count' => 5]]]],
                'size' => ['doc_count' => 5, 'values' => ['buckets' => []]],
                'sellerChoice' => ['doc_count' => 0],
                'primeDelivery' => ['doc_count' => 2],
                'newArrivals' => ['doc_count' => 0],
                'acceptReturn' => ['doc_count' => 0],
                'extendedWarranty' => ['doc_count' => 3],
                'keywords' => ['doc_count' => 5, 'values' => ['buckets' => [
                    ['key' => 'ordinateur de bureau', 'doc_count' => 5],
                    ['key' => 'mini pc', 'doc_count' => 4],
                    ['key' => 'Mini PC', 'doc_count' => 3],
                    ['key' => 'mini pc lenovo', 'doc_count' => 2],
                ]]],
            ],
        ]));
        $service = new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products'));

        $result = $service->search(ProductSearchCriteria::fromQuery(['q' => 'mini pc', 'brand' => ['lenovo', 'Dell'], 'acceptReturn' => 'true']));

        self::assertSame([
            ['name' => 'category', 'type' => 'term', 'multiple' => false, 'essential' => false, 'values' => [['value' => 'Informatique', 'count' => 5, 'selected' => false]]],
            ['name' => 'brand', 'type' => 'term', 'multiple' => true, 'essential' => false, 'values' => [
                ['value' => 'Lenovo', 'count' => 5, 'selected' => true],
                ['value' => 'HP', 'count' => 3, 'selected' => false],
                ['value' => 'Dell', 'count' => 0, 'selected' => true],
            ]],
            ['name' => 'price', 'type' => 'range', 'essential' => false, 'min' => 85000.0, 'max' => 240001.0, 'selected' => ['min' => null, 'max' => null]],
            ['name' => 'productCondition', 'type' => 'term', 'multiple' => false, 'essential' => false, 'values' => [['value' => 'refurbished', 'count' => 5, 'selected' => false]]],
            ['name' => 'primeDelivery', 'type' => 'boolean', 'essential' => false, 'count' => 2, 'selected' => false],
            ['name' => 'acceptReturn', 'type' => 'boolean', 'essential' => false, 'count' => 0, 'selected' => true],
            ['name' => 'extendedWarranty', 'type' => 'boolean', 'essential' => false, 'count' => 3, 'selected' => false],
        ], $result['filters']);
        // The query itself is left out; keywords holding a searched word come first.
        self::assertSame(['mini pc lenovo', 'ordinateur de bureau'], $result['keywords']);
    }

    /**
     * @param list<array{0: string, 1: int}> $categories
     * @param list<array{0: string, 1: int}> $conditions
     *
     * @return array<string, mixed> filters returned for that category and condition split
     */
    private function filtersFor(array $categories, array $conditions, array $query = []): array
    {
        $buckets = static fn (array $values): array => array_map(static fn (array $v): array => ['key' => $v[0], 'doc_count' => $v[1]], $values);
        $client = new MockHttpClient(static fn (): JsonMockResponse => new JsonMockResponse([
            'hits' => ['total' => ['value' => 3], 'hits' => []],
            'aggregations' => [
                'category' => ['values' => ['buckets' => $buckets($categories)]],
                'brand' => ['values' => ['buckets' => [['key' => 'Apple', 'doc_count' => 3]]]],
                'productCondition' => ['values' => ['buckets' => $buckets($conditions)]],
            ],
        ]));
        $service = new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products'), null, ['Électronique', 'Ordinateur']);

        return $service->search(ProductSearchCriteria::fromQuery($query))['filters'];
    }

    public function testTheConditionIsEssentialWhenTheResultsHoldElectronicsOrComputers(): void
    {
        $filters = $this->filtersFor([['Mode', 4], ['electronique', 2]], [['new', 5], ['used', 1]]);

        self::assertSame(['productCondition', 'category', 'brand'], array_column($filters, 'name'), 'put first');
        self::assertSame([
            'name' => 'productCondition', 'type' => 'term', 'multiple' => false, 'essential' => true, 'values' => [
                ['value' => 'new', 'count' => 5, 'selected' => false],
                ['value' => 'refurbished', 'count' => 0, 'selected' => false],
                ['value' => 'used', 'count' => 1, 'selected' => false],
            ],
        ], $filters[0], 'every condition offered, accents and case ignored in the category');
        self::assertFalse($filters[1]['essential']);
    }

    public function testTheConditionFollowsTheChosenCategory(): void
    {
        $chosen = $this->filtersFor([['Ordinateur', 3]], [['refurbished', 3]], ['category' => 'Ordinateur', 'productCondition' => 'Refurbished']);
        self::assertTrue($chosen[0]['essential']);
        self::assertSame([false, true, false], array_column($chosen[0]['values'], 'selected'));

        // Electronics among the counts, but the shopper browses fashion.
        $fashion = $this->filtersFor([['Mode', 3], ['Electronique', 2]], [['new', 3]], ['category' => 'Mode']);
        self::assertSame([false, false, false], array_column($fashion, 'essential'));

        $none = $this->filtersFor([['Mode', 3], ['Ordinateur', 0]], [['new', 3]]);
        self::assertSame('category', $none[0]['name'], 'a category without results does not count');
    }

    public function testExtendedWarrantyIsAYesNoFilter(): void
    {
        $body = ProductSearchService::buildQuery(ProductSearchCriteria::fromQuery(['extendedWarranty' => 'true', 'primeDelivery' => 'true']), 0, 12);

        $warranty = ['term' => ['extendedWarranty' => true]];
        $prime = ['term' => ['primeDelivery' => true]];
        self::assertSame([$prime, $warranty], $body['post_filter']['bool']['filter']);
        self::assertSame(['bool' => ['filter' => [$prime, $warranty]]], $body['aggs']['extendedWarranty']['filter'], 'its count under the other filters');
        self::assertSame(['bool' => ['filter' => [$warranty, $prime]]], $body['aggs']['primeDelivery']['filter']);
    }

    public function testACollectionPageIsLimitedToItsProducts(): void
    {
        $criteria = ProductSearchCriteria::fromQuery(['collection' => '7']);
        self::assertSame('7', $criteria->collection);
        self::assertNull($criteria->productIds, 'resolved by the controller');
        // Or its slug.
        self::assertSame('idees-cadeaux', ProductSearchCriteria::fromQuery(['collection' => 'Idees-Cadeaux'])->collection);
        self::assertNull(ProductSearchCriteria::fromQuery(['collection' => 'a b/c'])->collection);

        $body = ProductSearchService::buildQuery($criteria->withProductIds([3, 5]), 0, 12);
        self::assertSame([['term' => ['isAvailable' => true]], ['terms' => ['id' => [3, 5]]]], $body['query']['bool']['filter']);

        // Unknown or inactive collection: nothing matches, rather than the whole catalog.
        $empty = ProductSearchService::buildQuery($criteria->withProductIds([]), 0, 12);
        self::assertContains(['terms' => ['id' => []]], $empty['query']['bool']['filter']);
    }

    public function testDealsAreAFilterACampaignPageAndASort(): void
    {
        $criteria = ProductSearchCriteria::fromQuery(['onDeal' => 'true', 'deal' => 'black-friday', 'order' => 'discount']);
        self::assertSame([true, 'black-friday', 'discount'], [$criteria->onDeal, $criteria->deal, $criteria->order]);

        $body = ProductSearchService::buildQuery($criteria, 0, 12);

        // The campaign scopes the whole page, its filter counts too; "on deal" is a filter like the others.
        self::assertSame([['term' => ['isAvailable' => true]], ['term' => ['dealCampaign.slug' => 'black-friday']]], $body['query']['bool']['filter']);
        self::assertSame([['term' => ['onDeal' => true]]], $body['post_filter']['bool']['filter']);
        self::assertSame([['dealPercent' => ['order' => 'desc', 'missing' => '_last']], ['createdAt' => 'desc'], ['uid' => 'asc']], $body['sort']);
        foreach (['dealPrice', 'onDeal', 'dealPercent', 'dealEndsAt', 'dealCampaign'] as $field) {
            self::assertContains($field, $body['_source'], 'the card shows the deal');
        }
    }

    public function testDefaultOrderIsRelevanceWithTextAndNewestWithout(): void
    {
        self::assertSame('relevance', ProductSearchCriteria::fromQuery(['q' => 'pc'])->order);
        self::assertSame('newest', ProductSearchCriteria::fromQuery([])->order);
        self::assertSame('newest', ProductSearchCriteria::fromQuery(['order' => 'relevance'])->order, 'no relevance without text');
        self::assertSame('relevance', ProductSearchCriteria::fromQuery(['q' => 'pc', 'order' => 'random'])->order);
        self::assertSame(1, ProductSearchCriteria::fromQuery(['page' => '-4'])->page);
    }

    public function testBuildsTheFiltersAndTheSort(): void
    {
        $body = ProductSearchService::buildQuery(ProductSearchCriteria::fromQuery([
            'category' => 'Informatique',
            'subcategory' => 'Computer or Workstation',
            'productCondition' => 'used',
            'minPrice' => '100',
            'maxPrice' => '500',
            'sellerChoice' => 'true',
            'primeDelivery' => 'true',
            'newArrivals' => 'true',
            'order' => 'price_asc',
        ]), 24, 12);

        self::assertSame(24, $body['from']);
        self::assertSame(12, $body['size']);
        self::assertArrayNotHasKey('should', $body['query']['bool'], 'no text, no scoring clauses');
        // The query keeps only availability: the filters narrow the hits, not the filter counts.
        self::assertSame([['term' => ['isAvailable' => true]]], $body['query']['bool']['filter']);
        self::assertSame([
            ['term' => ['category.title' => 'Informatique']],
            ['term' => ['subcategory.title' => 'Computer or Workstation']],
            ['range' => ['effectivePrice' => ['gte' => 99.5, 'lt' => 500.5]]],
            ['term' => ['productCondition' => 'used']],
            ['term' => ['sellerChoice' => true]],
            ['term' => ['primeDelivery' => true]],
            ['range' => ['createdAt' => ['gte' => 'now-30d/d']]],
        ], $body['post_filter']['bool']['filter']);
        self::assertSame([['effectivePrice' => ['order' => 'asc', 'missing' => '_last']], ['uid' => 'asc']], $body['sort']);
        self::assertSame(ProductSearchService::CARD_FIELDS, $body['_source']);
    }

    public function testTextIsSearchedWithTyposAcrossFieldsAndAsYouType(): void
    {
        $body = ProductSearchService::buildQuery(ProductSearchCriteria::fromQuery(['q' => 'lenovo mini']), 0, 12);

        $should = $body['query']['bool']['should'];
        self::assertSame(['best_fields', 'cross_fields', 'bool_prefix'], array_column(array_column($should, 'multi_match'), 'type'));
        self::assertSame('AUTO', $should[0]['multi_match']['fuzziness']);
        self::assertContains('keywords^3', $should[0]['multi_match']['fields']);
        self::assertSame(1, $body['query']['bool']['minimum_should_match']);
        self::assertSame([['_score' => 'desc'], ['createdAt' => 'desc'], ['uid' => 'asc']], $body['sort']);
    }

    public function testReturnsCardsWithTheirIriAndTheTotal(): void
    {
        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            $sent = [$method, $url, json_decode((string) $options['body'], true)];

            return new JsonMockResponse(['hits' => ['total' => ['value' => 31], 'hits' => [
                ['_id' => 'P-1', '_source' => ['uid' => 'P-1', 'id' => 5, 'iri' => '/api/products/5', 'title' => 'Mini PC', 'actualPrice' => 90000.0, 'productRate' => 9, 'totalRates' => 2]],
            ]]]);
        });
        $service = new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products'));

        $result = $service->search(ProductSearchCriteria::fromQuery(['q' => 'mini', 'page' => '2']));

        self::assertSame(['POST', 'http://es.test/products/_search'], [$sent[0], $sent[1]]);
        self::assertSame(12, $sent[2]['from']);
        // The card shows the store's own reviews: their average (sum / count) and how many.
        self::assertContains('productRate', $sent[2]['_source']);
        self::assertContains('totalRates', $sent[2]['_source']);
        self::assertNotContains('overallRating', $sent[2]['_source'], 'not the retailer rating');
        self::assertSame(31, $result['totalItems']);
        self::assertSame([], $result['filters'], 'no aggregations, no filters');
        self::assertSame([], $result['keywords']);
        self::assertSame([['@id' => '/api/products/5', 'uid' => 'P-1', 'id' => 5, 'iri' => '/api/products/5', 'title' => 'Mini PC', 'actualPrice' => 90000.0, 'productRate' => 9, 'totalRates' => 2]], $result['member']);
    }

    public function testAPageBeyondTheResultWindowAsksForNoHits(): void
    {
        $sent = null;
        $client = new MockHttpClient(static function (string $m, string $u, array $options) use (&$sent): JsonMockResponse {
            $sent = json_decode((string) $options['body'], true);

            return new JsonMockResponse(['hits' => ['total' => ['value' => 20000], 'hits' => []]]);
        });

        $result = (new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products')))->search(new ProductSearchCriteria(page: 900));

        self::assertSame(0, $sent['size']);
        self::assertSame(20000, $result['totalItems']);
        self::assertSame([], $result['member']);
    }

    public function testResultsAreCachedUntilTheIndexChanges(): void
    {
        $searches = 0;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$searches): JsonMockResponse {
            if (str_contains($url, '/_search')) {
                ++$searches;

                return new JsonMockResponse(['hits' => ['total' => ['value' => $searches], 'hits' => []]]);
            }

            return new JsonMockResponse(['result' => 'updated']); // HEAD index, PUT document
        });
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $elasticsearch = new ElasticsearchService($client, 'http://es.test', 'products', '', $cache);
        $service = new ProductSearchService($elasticsearch, $cache);

        self::assertSame(1, $service->search(ProductSearchCriteria::fromQuery(['q' => 'pc']))['totalItems']);
        self::assertSame(1, $service->search(ProductSearchCriteria::fromQuery(['q' => ' pc ']))['totalItems'], 'same query: from the cache');
        self::assertSame(2, $service->search(ProductSearchCriteria::fromQuery(['q' => 'pc', 'page' => '2']))['totalItems'], 'another page: its own entry');
        self::assertSame(2, $searches);

        $elasticsearch->indexDocument('P-1', ['uid' => 'P-1']);

        self::assertSame(3, $service->search(ProductSearchCriteria::fromQuery(['q' => 'pc']))['totalItems'], 'a product write clears the cache');
    }

    public function testAFailureIsNotCached(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls): JsonMockResponse {
            return 1 === ++$calls
                ? new JsonMockResponse(['error' => ['reason' => 'down']], ['http_code' => 503])
                : new JsonMockResponse(['hits' => ['total' => ['value' => 4], 'hits' => []]]);
        });
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $service = new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products', '', $cache), $cache);

        try {
            $service->search(new ProductSearchCriteria());
            self::fail('the first search fails');
        } catch (\App\Exception\ElasticsearchException) {
        }

        self::assertSame(4, $service->search(new ProductSearchCriteria())['totalItems']);
    }

    public function testSimilarProductsShareTheProductKeywords(): void
    {
        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            $sent = [$method, $url, json_decode((string) $options['body'], true)];

            return new JsonMockResponse(['hits' => ['total' => ['value' => 3], 'hits' => [
                ['_id' => 'P-9', '_source' => ['uid' => 'P-9', 'id' => 9, 'iri' => '/api/products/9', 'title' => 'HP Elite Mini']],
            ]]]);
        });
        $service = new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products'));

        $result = $service->similar(5, [' Mini PC ', 'mini pc', '', 'Ordinateur de bureau'], 2, 12);

        self::assertSame(['POST', 'http://es.test/products/_search'], [$sent[0], $sent[1]]);
        $body = $sent[2];
        self::assertSame([12, 12], [$body['from'], $body['size']]);
        self::assertSame([['term' => ['isAvailable' => true]]], $body['query']['bool']['filter']);
        self::assertSame([['term' => ['id' => 5]]], $body['query']['bool']['must_not'], 'the product itself is left out');
        self::assertSame(1, $body['query']['bool']['minimum_should_match']);
        self::assertSame([
            ['term' => ['keywords.raw' => ['value' => 'Mini PC', 'boost' => 3]]],
            ['match_phrase' => ['keywords' => ['query' => 'Mini PC', 'boost' => 2]]],
            ['match_phrase' => ['title' => ['query' => 'Mini PC', 'boost' => 1]]],
            ['term' => ['keywords.raw' => ['value' => 'Ordinateur de bureau', 'boost' => 3]]],
            ['match_phrase' => ['keywords' => ['query' => 'Ordinateur de bureau', 'boost' => 2]]],
            ['match_phrase' => ['title' => ['query' => 'Ordinateur de bureau', 'boost' => 1]]],
        ], $body['query']['bool']['should'], 'each keyword once, trimmed, blanks dropped');
        self::assertSame([['_score' => 'desc'], ['createdAt' => 'desc'], ['uid' => 'asc']], $body['sort']);
        self::assertSame(['totalItems' => 3, 'member' => [['@id' => '/api/products/9', 'uid' => 'P-9', 'id' => 9, 'iri' => '/api/products/9', 'title' => 'HP Elite Mini']]], $result);
    }

    public function testAProductWithoutKeywordsHasNoSimilarProducts(): void
    {
        $client = new MockHttpClient(static fn (): JsonMockResponse => self::fail('no keywords: no search'));
        $service = new ProductSearchService(new ElasticsearchService($client, 'http://es.test', 'products'));

        self::assertSame(['totalItems' => 0, 'member' => []], $service->similar(5, ['', '  ']));
    }
}
