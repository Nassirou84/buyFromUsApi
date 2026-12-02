<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\Subcategory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:products:apply-subcategory-keywords adds the subcategory's default keywords to existing products.
 */
final class ProductsApplySubcategoryKeywordsCommandTest extends KernelTestCase
{
    public function testAddsTheDefaultsAfterTheProductsOwnKeywords(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $category = (new Category())->setTitle('Informatique');
        $computers = (new Subcategory())->setTitle('Computer')->setCategory($category)->setMarkup(30)->setKeywords(['Mini PC', 'Office PC']);
        $empty = (new Subcategory())->setTitle('Other')->setCategory($category)->setMarkup(30);
        foreach ([$category, $computers, $empty] as $entity) {
            $em->persist($entity);
        }
        $product = static fn (string $uid, Subcategory $sub, array $keywords): Product => (new Product())
            ->setUid($uid)->setTitle($uid)->setSeller('amazon')->setBrand('B')->setUsdPrice(10.0)->setFullPrice(12.0)
            ->setIsAvailable(true)->setProductCondition('new')->setSlug($uid)->setCategory($category)->setSubcategory($sub)->setKeywords($keywords);
        $em->persist($product('P-OWN', $computers, ['Fanless', 'mini pc']));
        $em->persist($product('P-DONE', $computers, ['Mini PC', 'Office PC']));
        $em->persist($product('P-OTHER', $empty, []));
        $em->flush();
        $keywords = static function () use ($em): array {
            $em->clear();
            $byUid = [];
            foreach ($em->getRepository(Product::class)->findAll() as $p) {
                $byUid[$p->getUid()] = $p->getKeywords();
            }

            return $byUid;
        };

        $tester = new CommandTester((new Application(self::$kernel))->find('app:products:apply-subcategory-keywords'));
        $tester->execute(['--dry-run' => true]);
        self::assertStringContainsString('[dry run] 1 product(s) would get keywords, 1 already had them, 1 in a subcategory without keywords', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(['Fanless', 'mini pc'], $keywords()['P-OWN'], 'a dry run saves nothing');

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertSame(['P-OWN' => ['Fanless', 'mini pc', 'Office PC'], 'P-DONE' => ['Mini PC', 'Office PC'], 'P-OTHER' => []], $keywords());
    }
}
