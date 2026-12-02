<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Product;
use App\Service\ProductService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Product::showConditionChart is off by default, set by the admin and exposed when reading a product.
 */
final class ProductShowConditionChartTest extends KernelTestCase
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
            ->setProductCondition('used')
            ->setCategory($category)
            ->setSlug('product')
            ->setUid('P-CHART');
        $em->persist($product);
        $em->flush();
        self::assertFalse($product->isShowConditionChart());

        static::getContainer()->get(ProductService::class)->editProduct($product, ['showConditionChart' => 'true']);
        $em->clear();
        $product = $em->getRepository(Product::class)->findOneBy(['uid' => 'P-CHART']);
        self::assertTrue($product->isShowConditionChart());

        $normalizer = static::getContainer()->get(NormalizerInterface::class);
        foreach (['product:read', 'product:read:details'] as $group) {
            $data = $normalizer->normalize($product, null, ['groups' => [$group]]);
            self::assertTrue($data['showConditionChart'] ?? null, $group . ' exposes it');
        }
    }
}
