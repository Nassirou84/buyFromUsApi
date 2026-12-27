<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Product;
use PHPUnit\Framework\TestCase;

/**
 * The listing cards show how many options a product has ("3 options") and the lowest price among them ("From ...").
 */
final class ProductVariantCountTest extends TestCase
{
    public function testCountsTheVariantsWithATitleOrName(): void
    {
        $product = $this->product([
            ['title' => '128 Go', 'price' => 100.0],
            ['name' => '256 Go', 'price' => 150.0],
            ['price' => 90.0],
            'not a variant',
        ]);

        self::assertSame(2, $product->getVariantCount());
    }

    public function testFromPriceIsTheLowestOfTheItemAndItsVariants(): void
    {
        $product = $this->product([
            ['title' => 'Cheaper', 'price' => 50.0],
            ['title' => 'Dearer', 'price' => 200.0],
            ['title' => 'Unpriced', 'price' => 'N/A'],
        ]);
        $cheaper = $product->getActualVariants()[0]['actualPrice'];

        self::assertLessThan($product->getActualPrice(), $cheaper);
        self::assertSame($cheaper, $product->getFromPrice());
    }

    public function testFromPriceIsAVariantsPriceEvenWhenTheItemIsCheaper(): void
    {
        $product = $this->product([['title' => 'Pro', 'price' => 200.0]]);

        self::assertSame($product->getActualVariants()[0]['actualPrice'], $product->getFromPrice());
    }

    public function testNothingWithoutVariants(): void
    {
        foreach ([null, []] as $variants) {
            $product = $this->product($variants);

            self::assertSame(0, $product->getVariantCount());
            self::assertNull($product->getFromPrice());
        }
    }

    /**
     * @param list<mixed>|null $variants
     */
    private function product(?array $variants): Product
    {
        return (new Product())
            ->setUsdPrice(100.0)
            ->setFullPrice(100.0)
            ->setVariants($variants);
    }
}
