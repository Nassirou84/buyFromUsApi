<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\Subcategory;
use App\Service\KeywordNormalizer;
use App\Service\ProductService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Keywords (tags): defaults on the subcategory, copied onto a new product, edited by the admin, exposed when read.
 */
final class ProductKeywordsTest extends KernelTestCase
{
    public function testNormalizesTheList(): void
    {
        self::assertSame(
            ['Mini PC', 'Gaming PC', 'Office PC', '42'],
            KeywordNormalizer::normalize(['  Mini   PC ', 'Gaming PC', '', 'mini pc', null, ['nested'], 'Office PC', 42]),
        );
        self::assertSame([str_repeat('a', KeywordNormalizer::MAX_LENGTH)], KeywordNormalizer::normalize([str_repeat('a', 80)]));
        self::assertCount(KeywordNormalizer::MAX_COUNT, KeywordNormalizer::normalize(array_map(static fn (int $i): string => 'tag ' . $i, range(1, 40))));
        self::assertSame([], KeywordNormalizer::normalize('Mini PC'));
    }

    public function testSubcategoryDefaultsAndProductKeywordsAreStoredEditedAndExposed(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Informatique');
        $em->persist($category);
        $subcategory = (new Subcategory())
            ->setTitle('Computer or Workstation')
            ->setCategory($category)
            ->setMarkup(40)
            ->setKeywords(['Mini PC', 'Gaming PC', 'Server', 'Office PC', 'All in one PC', 'server']);
        $em->persist($subcategory);
        $product = (new Product())
            ->setTitle('Product')
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice(1000.0)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setSubcategory($subcategory)
            ->setSlug('product')
            ->setUid('P-KEYWORDS');
        $em->persist($product);
        $em->flush();

        self::assertSame(['Mini PC', 'Gaming PC', 'Server', 'Office PC', 'All in one PC'], $subcategory->getKeywords());
        self::assertSame([], $product->getKeywords());

        static::getContainer()->get(ProductService::class)->editProduct($product, ['keywords' => ['Mini PC', ' Fanless ', 'fanless']]);
        $em->clear();
        $product = $em->getRepository(Product::class)->findOneBy(['uid' => 'P-KEYWORDS']);
        self::assertSame(['Mini PC', 'Fanless'], $product->getKeywords());

        $normalizer = static::getContainer()->get(NormalizerInterface::class);
        foreach (['product:read', 'product:read:details'] as $group) {
            $data = $normalizer->normalize($product, null, ['groups' => [$group]]);
            self::assertSame(['Mini PC', 'Fanless'], $data['keywords'] ?? null, $group . ' exposes them');
        }
        foreach (['subcategory:read', 'category:read:admin'] as $group) {
            $data = $normalizer->normalize($product->getSubcategory(), null, ['groups' => [$group]]);
            self::assertSame(['Mini PC', 'Gaming PC', 'Server', 'Office PC', 'All in one PC'], $data['keywords'] ?? null, $group . ' exposes the defaults');
        }

        // Leaving `keywords` out of an edit keeps them; an empty list clears them.
        static::getContainer()->get(ProductService::class)->editProduct($product, ['title' => 'Renamed']);
        self::assertSame(['Mini PC', 'Fanless'], $product->getKeywords());
        static::getContainer()->get(ProductService::class)->editProduct($product, ['keywords' => []]);
        self::assertSame([], $product->getKeywords());
    }
}
