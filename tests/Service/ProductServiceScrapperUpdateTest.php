<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Product;
use App\Repository\CategoryRepository;
use App\Repository\ProductRepository;
use App\Repository\SubcategoryRepository;
use App\Service\ElasticsearchService;
use App\Service\GcsUploaderService;
use App\Service\PhotoService;
use App\Service\ProductSearchDocumentBuilder;
use App\Service\ProductService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ProductServiceScrapperUpdateTest extends TestCase
{
    private Product $product;
    private ProductService $service;

    protected function setUp(): void
    {
        $this->product = (new Product())
            ->setUid('ABC123')
            ->setUsdPrice(100.0)
            ->setFullPrice(130.0)
            ->setLatestPrice(135.0)
            ->setIsAvailable(true)
            ->setVariants([
                ['name' => 'Red', 'price' => 100, 'image' => 'https://storage.googleapis.com/b/red.png'],
                ['name' => 'Blue', 'price' => 110],
            ]);

        $repository = $this->createStub(ProductRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            fn (array $criteria): ?Product => 'ABC123' === $criteria['uid'] ? $this->product : null,
        );

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        $this->service = new ProductService(
            $entityManager,
            $this->createStub(SluggerInterface::class),
            $this->createStub(CategoryRepository::class),
            $this->createStub(SubcategoryRepository::class),
            $this->createStub(GcsUploaderService::class),
            $this->createStub(PhotoService::class),
            $this->createStub(ValidatorInterface::class),
            new NullLogger(),
            $this->createStub(ElasticsearchService::class),
            $this->createStub(ProductSearchDocumentBuilder::class),
        );
    }

    public function testOnlySentFieldsAreUpdated(): void
    {
        $updatedAt = $this->product->getUpdatedAt();
        $this->service->applyScrapperUpdate(['uid' => 'ABC123', 'price' => 50]);

        self::assertSame(50.0, $this->product->getUsdPrice());
        self::assertSame(130.0, $this->product->getFullPrice());
        self::assertSame(135.0, $this->product->getLatestPrice());
        self::assertTrue($this->product->isAvailable());
        self::assertCount(2, $this->product->getVariants());
        self::assertNull($this->product->getLastScrappingAt());
        self::assertSame($updatedAt, $this->product->getUpdatedAt());
    }

    public function testNullFieldsAreIgnored(): void
    {
        $this->service->applyScrapperUpdate(['uid' => 'ABC123', 'price' => null, 'variants' => null, 'isAvailable' => false]);

        self::assertSame(100.0, $this->product->getUsdPrice());
        self::assertFalse($this->product->isAvailable());
    }

    public function testPositionalPayloadAndVariantMerge(): void
    {
        $this->service->applyScrapperUpdate([
            'ABC123',
            null,
            [['name' => 'red', 'price' => 90, 'stock' => 3, 'image' => 'https://retailer/new.png'], ['name' => 'Green', 'price' => 1]],
            'true',
        ]);

        self::assertSame(100.0, $this->product->getUsdPrice());
        self::assertTrue($this->product->isAvailable());
        self::assertSame([
            // The scraped price is the supplier's: the selling price stays.
            ['name' => 'Red', 'price' => 100, 'image' => 'https://storage.googleapis.com/b/red.png', 'stock' => 3, 'id' => 'variant--0'],
            ['name' => 'Blue', 'price' => 110],
        ], $this->product->getVariants());
        self::assertSame(['variant--0' => 90.0], $this->product->getVariantSourcePrices());
    }

    public function testVariantPricesAndSourceCostsAreSetFromThePriceModal(): void
    {
        $this->service->updateVariantPrices($this->product, [
            ['id' => 'variant-1-0', 'title' => 'red', 'price' => 150, 'sourcePrice' => 90],
            ['id' => 'x', 'title' => 'Green', 'price' => 1],
        ]);

        self::assertSame([
            ['name' => 'Red', 'price' => 150.0, 'image' => 'https://storage.googleapis.com/b/red.png', 'id' => 'variant-1-0'],
            ['name' => 'Blue', 'price' => 110],
        ], $this->product->getVariants());
        self::assertSame(['variant-1-0' => 90.0], $this->product->getVariantSourcePrices());
    }

    public function testInvalidVariantPriceChangesNothing(): void
    {
        $before = $this->product->getVariants();
        try {
            $this->service->updateVariantPrices($this->product, [['title' => 'Red', 'price' => 'abc']]);
            self::fail('Expected an exception.');
        } catch (InvalidArgumentException) {
            self::assertSame($before, $this->product->getVariants());
        }
    }

    public function testRenamedVariantIsMatchedOnTheSourceId(): void
    {
        $this->product->setVariants([['id' => 'a', 'title' => 'Noir', 'price' => 100]])->setVariantSourceIds(['a' => 'B01']);

        $this->service->applyScrapperUpdate(['uid' => 'ABC123', 'variants' => [['name' => 'Black', 'asin' => 'B01', 'price' => 80]]]);

        self::assertSame([['id' => 'a', 'title' => 'Noir', 'price' => 100]], $this->product->getVariants());
        self::assertSame(['a' => 80.0], $this->product->getVariantSourcePrices());
    }

    public function testUnknownUidReturnsNull(): void
    {
        self::assertNull($this->service->applyScrapperUpdate(['uid' => 'NOPE', 'price' => 10]));
    }

    public function testInvalidPriceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->applyScrapperUpdate(['uid' => 'ABC123', 'price' => 'abc']);
    }
}
