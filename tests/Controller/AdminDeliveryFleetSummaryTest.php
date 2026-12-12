<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\ProductReturn;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Repository\OrderRepository;
use App\Repository\ProductReturnRepository;
use App\Service\DeliveryFleetSummaryService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * GET /api/admin/delivery-fleet/summary: the figures shown above the delivery fleet page.
 */
final class AdminDeliveryFleetSummaryTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $this->userIds = [];
        foreach ([
            'operator' => [User::ROLE_OPERATOR],
            'admin' => [User::ROLE_ADMIN],
            'd1' => [User::ROLE_DRIVER],
            'd2' => [User::ROLE_DRIVER],
            'd3' => [User::ROLE_DRIVER],
        ] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $em->flush();
            $this->userIds[$name] = (int) $user->getId();
        }
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function driver(string $name): User
    {
        return $this->em()->find(User::class, $this->userIds[$name]);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(?string $as): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->userIds[$as]), 'api');
        }
        $client->request('GET', '/api/admin/delivery-fleet/summary', [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    private function order(string $uid, string $status = OrderStatusEnum::OUT_FOR_DELIVERY->value, bool $priority = false): Order
    {
        $order = (new Order())->setUid($uid)->setStatus($status)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $order->setIsPriority($priority);
        $this->em()->persist($order);

        return $order;
    }

    /** One driver run; $started / $completed are dates, or null when that step has not happened. */
    private function driverRun(string $driver, ?string $type, ?Order $order = null, ?string $started = null, ?string $completed = null, ?string $scheduledFor = null): AssignDelivery
    {
        $run = (new AssignDelivery())->setType($type)->setDriver($this->driver($driver))
            ->setIsStarted(null !== $started)->setIsCompleted(null !== $completed)
            ->setStartedAt(null === $started ? null : new DateTime($started))
            ->setCompletedAt(null === $completed ? null : new DateTime($completed))
            ->setScheduledFor(null === $scheduledFor ? null : new DateTime($scheduledFor));
        if ($order) {
            $run->setAssignOrder($order);
        }
        $this->em()->persist($run);

        return $run;
    }

    public function testOnlyOperatorsAndSuperAdminsCanReadTheSummary(): void
    {
        self::assertSame(401, $this->request(null)[0]);
        self::assertSame(403, $this->request('admin')[0]);
        self::assertSame(403, $this->request('d1')[0]);
        self::assertSame(200, $this->request('operator')[0]);
    }

    public function testTheSummaryAddsUpTheFleet(): void
    {
        // Dispatch queue: two orders ready without a driver (one priority), one already assigned.
        $this->order('O-q1', priority: true);
        $this->order('O-q2');
        $assigned = $this->order('O-a');

        // Open runs: d1 is on the road with a delivery and has an old (untyped) one waiting; d2 has a collection to start.
        $this->driverRun('d1', AssignDelivery::TYPE_DELIVERY, $assigned, started: '-20 minutes');
        $this->driverRun('d1', null);
        $collected = (new ProductReturn())->setUid('R-1')->setReturnOrder($this->order('O-r1', OrderStatusEnum::DELIVERED->value))
            ->setEmail('client@test.com')->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $collected->addAssignDelivery($this->driverRun('d2', AssignDelivery::TYPE_RETURN_COLLECTION));
        $this->em()->persist($collected);
        // A return nobody was sent to collect yet.
        $this->em()->persist((new ProductReturn())->setUid('R-2')->setReturnOrder($this->order('O-r2', OrderStatusEnum::DELIVERED->value))
            ->setEmail('client@test.com')->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime()));

        // Completed deliveries: 30 minutes on its scheduled day today, 60 minutes a day late three days ago.
        $this->driverRun('d3', AssignDelivery::TYPE_DELIVERY, started: 'today 00:00', completed: 'today 00:30', scheduledFor: 'today');
        $this->driverRun('d3', AssignDelivery::TYPE_DELIVERY, started: '-3 days 09:00', completed: '-3 days 10:00', scheduledFor: '-4 days');
        // Not counted: a return collection, and a delivery older than 30 days.
        $this->driverRun('d3', AssignDelivery::TYPE_RETURN_COLLECTION, started: '-1 day 09:00', completed: '-1 day 15:00');
        $this->driverRun('d3', AssignDelivery::TYPE_DELIVERY, started: '-40 days 09:00', completed: '-40 days 11:00');
        $this->em()->flush();

        [$status, $summary] = $this->request('operator');

        self::assertSame(200, $status);
        self::assertSame(['total' => 3, 'onRoad' => 1, 'busy' => 2, 'free' => 1], $summary['drivers']);
        self::assertSame(['open' => 3, 'inProgress' => 1, 'deliveries' => 2, 'collections' => 1, 'redeliveries' => 0], $summary['runs']);
        self::assertSame(['ordersToAssign' => 2, 'priorityOrders' => 1, 'returnsToCollect' => 1], $summary['queue']);
        self::assertEquals([
            'periodDays' => 30,
            'completed' => 2,
            'completedToday' => 1,
            'averageMinutes' => 45,
            'onTimeRate' => 50.0,
            'scheduledCompleted' => 2,
        ], $summary['performance']);
    }

    public function testAnIdleFleetHasNoAverages(): void
    {
        [, $summary] = $this->request('operator');

        self::assertSame(['total' => 3, 'onRoad' => 0, 'busy' => 0, 'free' => 3], $summary['drivers']);
        self::assertNull($summary['performance']['averageMinutes']);
        self::assertNull($summary['performance']['onTimeRate']);
    }

    public function testTheSummaryIsCachedForFiveMinutes(): void
    {
        $clock = new MockClock();
        $container = static::getContainer();
        $service = new DeliveryFleetSummaryService(
            $this->em(),
            $container->get(OrderRepository::class),
            $container->get(ProductReturnRepository::class),
            new ArrayAdapter(0, false, 0, 0, $clock),
        );

        self::assertSame(0, $service->getSummary()['runs']['open']);
        $this->driverRun('d1', AssignDelivery::TYPE_DELIVERY);
        $this->em()->flush();

        $clock->sleep(DeliveryFleetSummaryService::CACHE_TTL - 1);
        self::assertSame(0, $service->getSummary()['runs']['open'], 'Still the cached figures within five minutes.');

        $clock->sleep(2);
        self::assertSame(1, $service->getSummary()['runs']['open'], 'Recomputed once the five minutes are over.');
    }
}
