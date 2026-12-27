<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use PHPUnit\Framework\TestCase;

/**
 * The number of order lines a driver sees on their delivery/collection list.
 */
final class AssignDeliveryItemsCountTest extends TestCase
{
    private function orderWithItems(int $count): Order
    {
        $order = new Order();
        for ($i = 0; $i < $count; ++$i) {
            $order->addProduct(new OrderItem());
        }

        return $order;
    }

    public function testCountsTheDeliveryOrdersItems(): void
    {
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_DELIVERY)
            ->setAssignOrder($this->orderWithItems(3));

        self::assertSame(3, $assignDelivery->getItemsCount());
    }

    public function testIsZeroWhenTheDeliveryHasNoOrder(): void
    {
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_DELIVERY);

        self::assertSame(0, $assignDelivery->getItemsCount());
    }

    public function testCountsTheReturnedItemsNotTheOriginalOrdersForAReturnCollection(): void
    {
        $order = $this->orderWithItems(5);
        $productReturn = (new ProductReturn())->setReturnOrder($order);
        foreach ([1, 3] as $quantity) {
            $productReturn->addReturnItem((new ProductReturnItem())->setOrderItem(new OrderItem())->setQuantity($quantity));
        }
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)
            ->setProductReturn($productReturn);

        self::assertSame(2, $assignDelivery->getItemsCount(), 'Two returned lines, whatever their quantity or the order size.');
    }

    public function testIsZeroForAReturnCollectionWithoutReturn(): void
    {
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION);

        self::assertSame(0, $assignDelivery->getItemsCount());
    }

    public function testCountsTheSingleItemSentBackForARedelivery(): void
    {
        $orderItem = (new OrderItem())->setCurrentOrder($this->orderWithItems(4));
        $productReturnItem = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(2);
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM)
            ->setProductReturnItem($productReturnItem);

        self::assertSame(1, $assignDelivery->getItemsCount());
    }
}
