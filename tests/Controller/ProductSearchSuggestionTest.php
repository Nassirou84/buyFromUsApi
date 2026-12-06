<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Photo;
use App\Entity\Product;
use App\Exception\ElasticsearchException;
use App\Service\ProductSearchService;
use App\Service\ProductSearchSuggestionService;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProductSearchSuggestionTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Electronics');
        $this->em->persist($category);
        foreach ([
            ['iPhone 15 Pro 256GB', 'Apple'],
            ['iPhone 15 Pro 256GB', 'Apple'], // same product from another seller
            ['Samsung Galaxy S24', 'Samsung'],
            ['Case for iPhone 15', 'Spigen'],
        ] as $i => [$title, $brand]) {
            $this->em->persist($product = (new Product())
                ->setUid('P-' . $i)
                ->setTitle($title)
                ->setBrand($brand)
                ->setSeller('amazon')
                ->setSlug('product-' . $i)
                ->setUsdPrice(10.0)
                ->setFullPrice(12.0)
                ->setIsAvailable(true)
                ->setProductCondition(Product::PRODUCT_CONDITION_NEW)
                ->setCategory($category));
            if (0 === $i) {
                $this->em->persist((new Photo())->setUrl('https://cdn.test/p0-extra.jpg')->setProduct($product));
                $this->em->persist((new Photo())->setUrl('https://cdn.test/p0-cover.jpg')->setProduct($product)->setIsCover(true));
            }
            if (3 === $i) {
                $this->em->persist((new Photo())->setUrl('https://cdn.test/p3-first.jpg')->setProduct($product));
            }
        }
        // Found only through its tags.
        $this->em->persist((new Product())
            ->setUid('P-TAGGED')
            ->setTitle('Lenovo ThinkCentre M70q')
            ->setBrand('Lenovo')
            ->setSeller('amazon')
            ->setSlug('product-tagged')
            ->setUsdPrice(10.0)
            ->setFullPrice(12.0)
            ->setIsAvailable(true)
            ->setProductCondition(Product::PRODUCT_CONDITION_NEW)
            ->setCategory($category)
            ->setKeywords(['Mini PC', 'Office PC', 'Économe en énergie']));
        $this->em->flush();
        $this->em->clear();

        // The database path by default; tests below switch Elasticsearch on through $this->elasticsearch.
        $search = $this->createStub(ProductSearchService::class);
        $search->method('isEnabled')->willReturnCallback(fn (): bool => null !== $this->elasticsearch);
        $search->method('predict')->willReturnCallback(fn (): array => ($this->elasticsearch)());
        static::getContainer()->set(ProductSearchService::class, $search);
    }

    /** @var (Closure(): array<string, mixed>)|null what Elasticsearch predicts; null = off */
    private ?Closure $elasticsearch = null;

    private function suggest(string $query): array
    {
        $this->client->request('GET', '/api/product/search-suggestions', ['q' => $query]);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    public function testSuggestsKeysThenProductsWithoutDuplicates(): void
    {
        $data = $this->suggest('iph');

        self::assertSame('iph', $data['query']);
        self::assertSame([
            ['type' => 'product', 'title' => 'iPhone 15 Pro 256GB', 'slug' => 'product-0', 'productCondition' => 'new', 'coverImage' => 'https://cdn.test/p0-cover.jpg'],
            ['type' => 'product', 'title' => 'Case for iPhone 15', 'slug' => 'product-3', 'productCondition' => 'new', 'coverImage' => 'https://cdn.test/p3-first.jpg'],
        ], $data['suggestions']);

        self::assertSame([['type' => 'key', 'key' => 'Apple']], $this->suggest('APP')['suggestions']);
    }

    public function testSuggestsProductsTaggedWithTheText(): void
    {
        self::assertSame(['Lenovo ThinkCentre M70q'], array_column($this->suggest('mini pc')['suggestions'], 'title'));
        self::assertSame(['Lenovo ThinkCentre M70q'], array_column($this->suggest('ÉCONOME')['suggestions'], 'title'), 'accents and case');
    }

    public function testTheCatalogSearchMatchesTheKeywords(): void
    {
        foreach (['office pc', 'Mini', 'économe'] as $keyword) {
            $this->client->request('GET', '/api/products', ['keyword' => $keyword], [], ['HTTP_ACCEPT' => 'application/ld+json']);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertSame(['product-tagged'], array_column($data['member'], 'slug'), $keyword);
        }

        // The title, brand and seller are still searched.
        $this->client->request('GET', '/api/products', ['keyword' => 'galaxy'], [], ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertSame(['product-2'], array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['member'], 'slug'));
    }

    public function testPredictionsComeFromElasticsearchWhenItIsOn(): void
    {
        $this->elasticsearch = static fn (): array => [
            'brands' => ['Apple'],
            'keywords' => ['Apple Watch', 'apple'],
            'products' => [
                ['title' => 'Apple MacBook Air', 'slug' => 'macbook-air', 'productCondition' => 'new', 'coverImage' => null],
                ['title' => 'APPLE MACBOOK AIR', 'slug' => 'macbook-air-2', 'productCondition' => 'used', 'coverImage' => null],
            ],
        ];

        self::assertSame([
            ['type' => 'key', 'key' => 'Apple'],
            ['type' => 'key', 'key' => 'Apple Watch'],
            ['type' => 'product', 'title' => 'Apple MacBook Air', 'slug' => 'macbook-air', 'productCondition' => 'new', 'coverImage' => null],
        ], $this->suggest('apple')['suggestions'], 'brands, then keywords, then products; one entry per text');
    }

    public function testAnIndexWriteClearsTheCachedPredictions(): void
    {
        // On the service, within one container: over HTTP the kernel is rebooted (dropping the search stub) or, without
        // reboot, the test cache (array adapter) is reset after each request, so the cache could not be observed.
        $suggestions = static::getContainer()->get(\App\Service\ProductSearchSuggestionService::class);

        $this->elasticsearch = static fn (): array => ['brands' => [], 'keywords' => ['Mini PC'], 'products' => []];
        self::assertSame([['type' => 'key', 'key' => 'Mini PC']], $suggestions->suggest('mini'));

        $this->elasticsearch = static fn (): array => ['brands' => [], 'keywords' => ['Mini PC', 'Mini tour'], 'products' => []];
        self::assertCount(1, $suggestions->suggest('mini'), 'still the cached answer');

        static::getContainer()->get(\App\Service\ElasticsearchService::class)->clearSearchCache();
        self::assertCount(2, $suggestions->suggest('mini'));
    }

    public function testFallsBackToTheDatabaseWhenElasticsearchFails(): void
    {
        $this->elasticsearch = static fn (): array => throw new ElasticsearchException('down');

        self::assertSame(['iPhone 15 Pro 256GB', 'Case for iPhone 15'], array_column($this->suggest('iph')['suggestions'], 'title'));
    }

    public function testShortOrUnknownQueriesReturnNothingAndTheEndpointIsPublic(): void
    {
        self::assertSame([], $this->suggest('i')['suggestions']);
        self::assertSame([], $this->suggest('zzzzzz')['suggestions']);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testResultsAreServedFromCache(): void
    {
        self::assertCount(2, $this->suggest('iphone')['suggestions']);

        $this->em->createQuery('DELETE FROM ' . Product::class . ' p')->execute();

        self::assertCount(2, static::getContainer()->get(ProductSearchSuggestionService::class)->suggest('IPhone'));
    }
}
