<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Product;
use App\Exception\ProductEditException;
use App\Service\ProductService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Product::extendedWarranty is off by default, set by the admin (yes/no) and exposed when reading a product.
 */
final class ProductExtendedWarrantyTest extends KernelTestCase
{
    public function testAdminTogglesItAndItIsExposed(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Cat');
        $em->persist($category);
        $product = (new Product())
            ->setTitle('Product')
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice(1000.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setSlug('product')
            ->setUid('P-WARRANTY');
        $em->persist($product);
        $em->flush();
        self::assertFalse($product->isExtendedWarranty());

        $service = static::getContainer()->get(ProductService::class);
        $service->editProduct($product, ['extendedWarranty' => 'true']);
        $em->clear();
        $product = $em->getRepository(Product::class)->findOneBy(['uid' => 'P-WARRANTY']);
        self::assertTrue($product->isExtendedWarranty());

        $normalizer = static::getContainer()->get(NormalizerInterface::class);
        foreach (['product:read', 'product:read:details'] as $group) {
            $data = $normalizer->normalize($product, null, ['groups' => [$group]]);
            self::assertTrue($data['extendedWarranty'] ?? null, $group . ' exposes it');
        }

        $service->editProduct($product, ['extendedWarranty' => 'false']);
        self::assertFalse($product->isExtendedWarranty());
        $service->editProduct($product, ['title' => 'Renamed']);
        self::assertFalse($product->isExtendedWarranty(), 'left alone when not sent');

        // Used products only get the 10-day return.
        try {
            $service->editProduct($product, ['productCondition' => 'used', 'extendedWarranty' => 'true']);
            self::fail('A used product cannot have an extended warranty.');
        } catch (ProductEditException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertArrayHasKey('extendedWarranty', $e->getViolations());
        }
        $em->clear();
        $product = $em->getRepository(Product::class)->findOneBy(['uid' => 'P-WARRANTY']);
        self::assertSame('new', $product->getProductCondition(), 'nothing saved');
        self::assertFalse($product->isExtendedWarranty());

        $service->editProduct($product, ['extendedWarranty' => 'true']);
        try {
            $service->editProduct($product, ['productCondition' => 'used']);
            self::fail('Turning a covered product into a used one must drop the warranty first.');
        } catch (ProductEditException $e) {
            self::assertSame(422, $e->getStatusCode());
        }
    }
}
