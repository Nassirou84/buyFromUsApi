<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Exception\ElasticsearchException;
use App\Service\ProductSearchCriteria;
use App\Service\ProductSearchService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/search/products: public, Elasticsearch mocked.
 */
final class ProductSearchControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function mockSearch(bool $enabled = true): ProductSearchService
    {
        $search = $this->createMock(ProductSearchService::class);
        $search->method('isEnabled')->willReturn($enabled);
        static::getContainer()->set(ProductSearchService::class, $search);

        return $search;
    }

    /** @return array<string, mixed> */
    private function get(array $query): array
    {
        $this->client->request('GET', '/api/search/products', $query);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testAnonymousShoppersSearch(): void
    {
        $member = [['@id' => '/api/products/5', 'uid' => 'P-1', 'title' => 'Mini PC', 'coverImage' => 'https://cdn.test/a.jpg']];
        $filters = [['name' => 'brand', 'type' => 'term', 'multiple' => true, 'essential' => false, 'values' => [['value' => 'Lenovo', 'count' => 13, 'selected' => true]]]];
        $this->mockSearch()->expects(self::once())->method('search')
            ->with(self::callback(static fn (ProductSearchCriteria $c): bool => 'mini pc' === $c->query
                && 'Informatique' === $c->category && 2 === $c->page && 'price_asc' === $c->order && ['Lenovo'] === $c->brands))
            ->willReturn(['totalItems' => 13, 'member' => $member, 'filters' => $filters, 'keywords' => ['mini pc lenovo']]);

        $data = $this->get(['q' => 'mini pc', 'category' => 'Informatique', 'brand' => ['Lenovo'], 'page' => '2', 'order' => 'price_asc']);

        self::assertResponseIsSuccessful();
        self::assertSame(['query' => 'mini pc', 'order' => 'price_asc', 'page' => 2, 'itemsPerPage' => 12, 'totalItems' => 13, 'member' => $member, 'filters' => $filters, 'keywords' => ['mini pc lenovo']], $data);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testUnavailableWhenElasticsearchIsOff(): void
    {
        $this->mockSearch(false)->expects(self::never())->method('search');

        self::assertSame(['error' => 'search_unavailable'], $this->get(['q' => 'pc']));
        self::assertResponseStatusCodeSame(503);
    }

    public function testUnavailableWhenElasticsearchFails(): void
    {
        $this->mockSearch()->expects(self::once())->method('search')->willThrowException(new ElasticsearchException('down'));

        self::assertSame(['error' => 'search_unavailable'], $this->get(['q' => 'pc']));
        self::assertResponseStatusCodeSame(503);
    }
}
