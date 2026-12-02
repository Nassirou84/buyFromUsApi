<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Product;
use App\Exception\ElasticsearchException;
use App\Service\ProductSearchService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/search/products/{id}/similar: public, Elasticsearch mocked.
 */
final class ProductSimilarSearchControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $productId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Ordinateur');
        $em->persist($category);
        $em->persist($product = (new Product())
            ->setUid('P-1')
            ->setTitle('Lenovo ThinkCentre M70q')
            ->setBrand('Lenovo')
            ->setSeller('amazon')
            ->setSlug('lenovo-m70q')
            ->setUsdPrice(10.0)
            ->setFullPrice(12.0)
            ->setIsAvailable(true)
            ->setProductCondition(Product::PRODUCT_CONDITION_NEW)
            ->setCategory($category)
            ->setKeywords(['mini pc', 'ordinateur de bureau']));
        $em->flush();
        $this->productId = (int) $product->getId();
    }

    private function mockSearch(bool $enabled = true): ProductSearchService
    {
        $search = $this->createMock(ProductSearchService::class);
        $search->method('isEnabled')->willReturn($enabled);
        static::getContainer()->set(ProductSearchService::class, $search);

        return $search;
    }

    /** @return array<string, mixed> */
    private function get(int|string $id, array $query = []): array
    {
        $this->client->request('GET', "/api/search/products/{$id}/similar", $query);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testRecommendsProductsSharingTheProductKeywords(): void
    {
        $member = [['@id' => '/api/products/9', 'uid' => 'P-9', 'title' => 'HP Elite Mini']];
        $this->mockSearch()->expects(self::once())->method('similar')
            ->with($this->productId, ['mini pc', 'ordinateur de bureau'], 2, 12)
            ->willReturn(['totalItems' => 31, 'member' => $member]);

        $data = $this->get($this->productId, ['page' => '2']);

        self::assertResponseIsSuccessful();
        self::assertSame(['page' => 2, 'itemsPerPage' => 12, 'totalItems' => 31, 'member' => $member], $data);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testUnknownProduct(): void
    {
        $this->mockSearch()->expects(self::never())->method('similar');

        self::assertSame(['error' => 'product_not_found'], $this->get(999999));
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnavailableWhenElasticsearchIsOff(): void
    {
        $this->mockSearch(false)->expects(self::never())->method('similar');

        self::assertSame(['error' => 'search_unavailable'], $this->get($this->productId));
        self::assertResponseStatusCodeSame(503);
    }

    public function testUnavailableWhenElasticsearchFails(): void
    {
        $this->mockSearch()->expects(self::once())->method('similar')->willThrowException(new ElasticsearchException('down'));

        self::assertSame(['error' => 'search_unavailable'], $this->get($this->productId));
        self::assertResponseStatusCodeSame(503);
    }
}
