<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Service\OrderService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * OrderService::completeDelivery(): the driver-facing "I handed the parcel over" action
 * for a plain AssignDelivery::TYPE_DELIVERY run.
 */
final class OrderServiceCompleteDeliveryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private OrderService $service;
    private User $driver;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->service = static::getContainer()->get(OrderService::class);

        $this->driver = (new User())->setEmail('driver@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em->persist($this->driver);
    }

    private function order(string $status = OrderStatusEnum::OUT_FOR_DELIVERY->value): Order
    {
        $order = (new Order())->setUid('O-' . uniqid())->setStatus($status)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setStreet('1 Rue du Test')
            ->setCity('Abidjan')->setState('Lagunes')->setAccessToken(bin2hex(random_bytes(8)));
        $this->em->persist($order);

        return $order;
    }

    private function assignDelivery(
        Order $order,
        string $type = AssignDelivery::TYPE_DELIVERY,
        bool $started = true,
        bool $completed = false,
        ?string $pin = '123456',
    ): AssignDelivery {
        $assignDelivery = (new AssignDelivery())->setDriver($this->driver)->setType($type)->setAssignOrder($order)
            ->setIsStarted($started)->setIsCompleted($completed)->setDeliveryPin($pin)
            ->setStartedAt($started ? new DateTime() : null);
        $this->em->persist($assignDelivery);
        $this->em->flush();

        return $assignDelivery;
    }

    public function testCompletesTheDeliveryAndMarksTheOrderDelivered(): void
    {
        $order = $this->order();
        $assignDelivery = $this->assignDelivery($order);

        $result = $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'Customer',
        ]);

        self::assertTrue($result->isCompleted());
        self::assertNotNull($result->getCompletedAt());
        self::assertSame('Jane Doe', $result->getSignedName());
        self::assertSame(AssignDelivery::COLLECTED_BY_SELF, $result->getCollectedBy());
        self::assertSame(OrderStatusEnum::DELIVERED->value, $order->getStatus());
        self::assertNotNull($order->getDeliveredAt());
    }

    #[DataProvider('collectedByAliasProvider')]
    public function testNormalizesEveryCollectedByAlias(string $input, string $expected): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $result = $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => $input,
        ]);

        self::assertSame($expected, $result->getCollectedBy());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function collectedByAliasProvider(): iterable
    {
        yield 'Customer' => ['Customer', AssignDelivery::COLLECTED_BY_SELF];
        yield 'self' => ['self', AssignDelivery::COLLECTED_BY_SELF];
        yield 'mixed case with spaces' => [' SeLf ', AssignDelivery::COLLECTED_BY_SELF];
        yield 'someone else' => ['someone else', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
        yield 'someoneelse' => ['someoneelse', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
        yield 'someone_else' => ['someone_else', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
    }

    public function testRejectsAnInvalidCollectedByValue(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'the dog',
        ]);
    }

    public function testRejectsAWrongDeliveryPin(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => 'wrong',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsAMissingSignedName(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsADeliveryThatWasNeverStarted(): void
    {
        $assignDelivery = $this->assignDelivery($this->order(), started: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('delivery_not_started');
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsADeliveryThatIsAlreadyCompleted(): void
    {
        $assignDelivery = $this->assignDelivery($this->order(), completed: true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('delivery_already_completed');
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsAnAssignDeliveryThatIsNotAPlainDelivery(): void
    {
        $assignDelivery = $this->assignDelivery($this->order(), type: AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('assign_delivery_is_not_a_delivery');
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsWhenTheOrderCannotTransitionToDelivered(): void
    {
        // Workflow guard: an order that never reached out_for_delivery cannot be delivered.
        $assignDelivery = $this->assignDelivery($this->order(OrderStatusEnum::PROCESSED->value));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('order_cannot_be_marked_delivered');
        $this->service->completeDelivery($assignDelivery, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }
}
