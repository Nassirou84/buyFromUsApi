<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\BasketItem;
use App\Entity\Product;
use DateTime;
use PHPUnit\Framework\TestCase;

/**
 * A basket line keeps its add-time price for 7 days (protection against USD-rate moves), then refreshes to
 * the product's current price for another 7 days once that lock has passed.
 */
final class BasketItemPriceLockTest extends TestCase
{
    public function testFreshlyAddedLineIsLockedAtTheAddedPrice(): void
    {
        $product = $this->product(fullPrice: 100.0);
        $item = $this->item($product, priceAtAdd: $product->getActualPrice());
        $item->lockCurrentPrice();

        self::assertTrue($item->isPriceLocked());

        // The product's price moves while the line sits in the basket.
        $product->setFullPrice(200.0);

        self::assertSame($item->getPriceAtAdd(), $item->getUnitPrice());
        self::assertNotEquals($product->getActualPrice(), $item->getUnitPrice());
    }

    public function testPriceFollowsTheProductOnceTheLockHasPassed(): void
    {
        $product = $this->product(fullPrice: 100.0);
        $item = $this->item($product, priceAtAdd: $product->getActualPrice());
        $item->setPriceLockedUntil((new DateTime())->modify('-1 minute'));

        self::assertFalse($item->isPriceLocked());

        $product->setFullPrice(200.0);

        self::assertSame($product->getActualPrice(), $item->getUnitPrice());
    }

    public function testRefreshOnlyActsOnAnExpiredLockAndRelocksForAnotherWeek(): void
    {
        $product = $this->product(fullPrice: 100.0);
        $item = $this->item($product, priceAtAdd: $product->getActualPrice());
        $item->lockCurrentPrice();

        self::assertFalse($item->refreshExpiredPriceLock(), 'still within the week: nothing to refresh');

        $item->setPriceLockedUntil((new DateTime())->modify('-1 minute'));
        $product->setFullPrice(200.0);

        self::assertTrue($item->refreshExpiredPriceLock());
        self::assertSame($product->getActualPrice(), $item->getPriceAtAdd());
        self::assertTrue($item->isPriceLocked(), 'refreshing re-locks the new price');
        self::assertGreaterThan((new DateTime())->modify('+6 days'), $item->getPriceLockedUntil());
    }

    public function testALineNeverLockedFollowsTheLivePrice(): void
    {
        $product = $this->product(fullPrice: 100.0);
        $item = $this->item($product, priceAtAdd: $product->getActualPrice());

        self::assertFalse($item->isPriceLocked());
        self::assertSame($product->getActualPrice(), $item->getUnitPrice());
    }

    private function product(float $fullPrice): Product
    {
        return (new Product())->setUsdPrice($fullPrice)->setFullPrice($fullPrice);
    }

    private function item(Product $product, ?float $priceAtAdd): BasketItem
    {
        $item = new BasketItem();
        $item->setProduct($product);
        $item->setQuantity(1);
        if (null !== $priceAtAdd) {
            $item->setPriceAtAdd($priceAtAdd);
        }

        return $item;
    }
}
