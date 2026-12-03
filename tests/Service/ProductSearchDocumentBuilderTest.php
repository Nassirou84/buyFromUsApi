<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Automobile;
use App\Entity\CarCompatibility;
use App\Entity\Category;
use App\Entity\Photo;
use App\Entity\Product;
use App\Entity\Subcategory;
use App\Service\ProductSearchDocumentBuilder;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The Elasticsearch document of a product: what the storefront card shows, plus the searchable text.
 */
final class ProductSearchDocumentBuilderTest extends KernelTestCase
{
    private function product(): Product
    {
        $category = (new Category())->setTitle('Informatique');
        $subcategory = (new Subcategory())->setTitle('Computer or Workstation')->setCategory($category)->setMarkup(30);
        $product = (new Product())
            ->setUid('P-ES-1')
            ->setTitle('Lenovo ThinkCentre M70q')
            ->setSlug('lenovo-thinkcentre-m70q')
            ->setDescription('<p>Mini PC <b>silencieux</b> &amp; économe.</p><ul><li>Intel Core i5</li></ul>')
            ->setBrand('Lenovo')
            ->setSeller('amazon')
            ->setUsdPrice(500.0)
            ->setFullPrice(520.0)
            ->setLatestPrice(600.0)
            ->setIsAvailable(true)
            ->setSellerChoice(true)
            ->setPrimeDelivery(false)
            ->setExtendedWarranty(true)
            ->setProductCondition('refurbished')
            ->setCategory($category)
            ->setSubcategory($subcategory)
            ->setKeywords(['Mini PC', 'Office PC'])
            ->setFeatures(['Wi-Fi 6', ' ', 'Bluetooth 5.1'])
            ->setDetails([['name' => 'RAM', 'value' => '16 Go'], ['name' => 'Stockage', 'value' => ''], 'broken'])
            ->setVariants([['title' => '16 Go / 512 Go'], ['name' => '8 Go / 256 Go'], ['title' => '16 Go / 512 Go'], ['price' => 3]]);
        $product->addPhoto((new Photo())->setUrl('https://cdn.test/side.jpg'));
        $product->addPhoto((new Photo())->setUrl('https://cdn.test/cover.jpg')->setIsCover(true));
        $product->addCarCompatibility((new CarCompatibility())->setAutomobile(
            (new Automobile())->setAutomobileType('car')->setBrand('Toyota')->setModel('Corolla')->setYear(2020),
        ));

        return $product;
    }

    public function testHoldsWhatTheProductCardShows(): void
    {
        self::bootKernel();
        $product = $this->product();

        $document = (new ProductSearchDocumentBuilder())->build($product);

        self::assertSame('P-ES-1', $document['uid']);
        self::assertSame('Lenovo ThinkCentre M70q', $document['title']);
        self::assertSame('lenovo-thinkcentre-m70q', $document['slug']);
        self::assertSame('https://cdn.test/cover.jpg', $document['coverImage']);
        self::assertSame($product->getActualPrice(), $document['actualPrice']);
        self::assertSame($product->getLastPrice(), $document['lastPrice']);
        self::assertSame(600.0, $document['latestPrice']);
        self::assertSame('refurbished', $document['productCondition']);
        self::assertTrue($document['sellerChoice']);
    }

    public function testHoldsTheSearchableTextAndFilters(): void
    {
        self::bootKernel();

        $document = (new ProductSearchDocumentBuilder())->build($this->product());

        self::assertSame("Mini PC silencieux & économe.\nIntel Core i5", $document['description']);
        self::assertSame('Lenovo', $document['brand']);
        self::assertSame(['Mini PC', 'Office PC'], $document['keywords']);
        self::assertSame(['Wi-Fi 6', 'Bluetooth 5.1'], $document['features']);
        self::assertSame(['RAM: 16 Go'], $document['specifications']);
        self::assertSame(['16 Go / 512 Go', '8 Go / 256 Go'], $document['variants']);
        self::assertSame(['Toyota Corolla 2020'], $document['compatibleCars']);
        self::assertSame(['id' => null, 'title' => 'Informatique'], $document['category']);
        self::assertSame(['id' => null, 'title' => 'Computer or Workstation'], $document['subcategory']);
        self::assertTrue($document['isAvailable']);
        self::assertFalse($document['primeDelivery']);
        self::assertTrue($document['extendedWarranty']);
    }

    public function testEveryDocumentFieldIsMapped(): void
    {
        self::bootKernel();

        // The index is "dynamic: strict": a field missing from the mapping would make Elasticsearch reject the document.
        self::assertSame(
            array_keys(ProductSearchDocumentBuilder::MAPPINGS['properties']),
            array_keys((new ProductSearchDocumentBuilder())->build($this->product())),
        );
    }

    public function testEveryIndexedFieldIsAProductField(): void
    {
        $properties = array_map(static fn (ReflectionProperty $p): string => $p->getName(), (new ReflectionClass(Product::class))->getProperties());

        self::assertSame([], array_values(array_diff(ProductSearchDocumentBuilder::INDEXED_FIELDS, $properties)));
    }
}
