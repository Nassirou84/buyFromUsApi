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
}
