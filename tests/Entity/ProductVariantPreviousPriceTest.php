<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Product;
use PHPUnit\Framework\TestCase;

/**
 * A variant's was-price ("previousPrice") follows the main item's markdown:
 * same percentage off as lastPrice vs actualPrice.
 */
final class ProductVariantPreviousPriceTest extends TestCase
{
    public function testVariantsGetTheMainItemMarkdown(): void
    {
        $product = $this->product(latestPrice: 125.0, variants: [
            ['title' => 'Base', 'price' => 100.0],
            ['title' => 'Pro', 'price' => '$200.00'],
        ]);

        $markdown = $product->getLastPrice() / $product->getActualPrice();
        self::assertEqualsWithDelta(1.25, $markdown, 0.001);

        [$base, $pro] = $product->getActualVariants();

        // The variant at the listing price shows exactly the product's was-price.
        self::assertSame($product->getActualPrice(), $base['actualPrice']);
        self::assertSame($product->getLastPrice(), $base['previousPrice']);

        self::assertSame(round($pro['actualPrice'] * $markdown), $pro['previousPrice']);
        self::assertEqualsWithDelta(1.25, $pro['previousPrice'] / $pro['actualPrice'], 0.001);
    }

    public function testNoWasPriceWhenTheMainItemHasNone(): void
    {
        foreach ([null, 100.0, 90.0] as $latestPrice) {
            $product = $this->product(latestPrice: $latestPrice, variants: [['title' => 'Base', 'price' => 100.0]]);

            self::assertNull($product->getActualVariants()[0]['previousPrice'], 'latestPrice=' . var_export($latestPrice, true));
        }
    }

    public function testUnpricedVariantHasNoWasPrice(): void
    {
        $product = $this->product(latestPrice: 125.0, variants: [['title' => 'Unknown', 'price' => 'N/A']]);

        $variant = $product->getActualVariants()[0];
        self::assertNull($variant['actualPrice']);
        self::assertNull($variant['previousPrice']);
    }

    /**
     * @param list<array<string, mixed>> $variants
     */
    private function product(?float $latestPrice, array $variants): Product
    {
        return (new Product())
            ->setUsdPrice(100.0)
            ->setFullPrice(100.0)
            ->setLatestPrice($latestPrice)
            ->setVariants($variants);
    }
}
