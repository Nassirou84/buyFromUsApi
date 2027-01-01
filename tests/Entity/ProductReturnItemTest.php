<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\AssignDelivery;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use DateTime;
use PHPUnit\Framework\TestCase;

final class ProductReturnItemTest extends TestCase
{
    public function testGetRedeliveryIncludesScheduledFor(): void
    {
        $item = new ProductReturnItem();
        $driver = (new User())->setEmail('driver@test.com')->setPassword('x')->setFirstName('a')->setLastName('b');
        $scheduledFor = new DateTime('2027-03-01');
        $assignment = (new AssignDelivery())->setType(AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM)->setDriver($driver)->setScheduledFor($scheduledFor);
        $item->addAssignDelivery($assignment);

        self::assertSame($scheduledFor, $item->getRedelivery()['scheduledFor']);
    }

    public function testIsNotDroppedOffAtTheFacilityByDefault(): void
    {
        $item = new ProductReturnItem();

        self::assertFalse($item->isDroppedOff());
        self::assertNull($item->getDropOffPhoto());
        self::assertNull($item->getDroppedOffAt());
    }

    public function testMarkDroppedOffRecordsThePhotoAndTime(): void
    {
        $at = new DateTime('2026-12-31 18:42');
        $item = (new ProductReturnItem())->markDroppedOff('https://cdn.test/p.jpg', $at);

        self::assertTrue($item->isDroppedOff());
        self::assertSame('https://cdn.test/p.jpg', $item->getDropOffPhoto());
        self::assertSame($at, $item->getDroppedOffAt());
    }
}
