<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Order;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Service\CustomerSummaryService;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * GET /api/admin/customers/summary: the figures shown above the admin customer list.
 */
final class AdminCustomerSummaryTest extends WebTestCase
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
        $this->user('admin', 'now', [User::ROLE_ADMIN]);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param list<string> $roles */
    private function user(string $name, string $createdAt, array $roles = []): User
    {
        $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
        $user->setCreatedAt(new DateTimeImmutable($createdAt));
        $this->em()->persist($user);
        $this->em()->flush();
        $this->userIds[$name] = (int) $user->getId();

        return $user;
    }

    private function order(User $customer, string $createdAt, float $price, string $status = OrderStatusEnum::DELIVERED->value, bool $paid = true): void
    {
        $order = (new Order())->setUid('O-' . bin2hex(random_bytes(4)))->setStatus($status)->setIsPaidSuccessfully($paid)
            ->setOrderPrice($price)->setFullName('Client')->setEmail($customer->getEmail())
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setCustomer($customer);
        $order->setCreatedAt(new DateTime($createdAt));
        $this->em()->persist($order);
        $this->em()->flush();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(?string $as): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->userIds[$as]), 'api');
        }
        $client->request('GET', '/api/admin/customers/summary', [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    public function testOnlyAdminsCanReadTheSummary(): void
    {
        $this->user('customer', 'now');

        self::assertSame(401, $this->request(null)[0]);
        self::assertSame(403, $this->request('customer')[0]);
    }

    public function testTheSummaryAddsUpTheCustomers(): void
    {
        $loyal = $this->user('loyal', '-100 days');
        $this->order($loyal, '-10 days', 1000);
        $this->order($loyal, '-200 days', 9000);
        $this->order($loyal, '-5 days', 50000, OrderStatusEnum::CANCELLED->value);

        $recent = $this->user('recent', '-10 days');
        $this->order($recent, '-3 days', 3000);

        $this->user('idle', '-40 days');
        $unpaid = $this->user('unpaid', '-5 days');
        $this->order($unpaid, '-1 day', 70000, OrderStatusEnum::PENDING->value, false);

        // Staff accounts and their orders are not customers.
        $this->order($this->em()->find(User::class, $this->userIds['admin']), '-1 day', 80000);

        [$status, $summary] = $this->request('admin');

        self::assertSame(200, $status);
        self::assertSame(['count' => 4, 'orderedRecently' => 2, 'periodDays' => 90], $summary['customers']);
        self::assertSame(['count' => 2, 'previousCount' => 1, 'periodDays' => 30], $summary['newCustomers']);
        // The two paid orders of the last 90 days: (1000 + 3000) / 2.
        self::assertSame(['amount' => 2000, 'orders' => 2, 'currency' => 'XOF', 'periodDays' => 90], $summary['averageBasket']);
        // "loyal" ordered twice, "recent" once.
        self::assertEquals(['rate' => 50.0, 'repeatCustomers' => 1, 'orderingCustomers' => 2], $summary['repeatRate']);
    }

    public function testNoOrdersMeansNoBasketAndNoRate(): void
    {
        [, $summary] = $this->request('admin');

        self::assertSame(0, $summary['customers']['count']);
        self::assertNull($summary['averageBasket']['amount']);
        self::assertNull($summary['repeatRate']['rate']);
    }

    public function testTheSummaryIsCachedForFiveMinutes(): void
    {
        $clock = new MockClock();
        $service = new CustomerSummaryService($this->em(), new ArrayAdapter(0, false, 0, 0, $clock));

        self::assertSame(0, $service->getSummary()['customers']['count']);
        $this->user('late', 'now');

        $clock->sleep(CustomerSummaryService::CACHE_TTL - 1);
        self::assertSame(0, $service->getSummary()['customers']['count'], 'Still the cached figures within five minutes.');

        $clock->sleep(2);
        self::assertSame(1, $service->getSummary()['customers']['count'], 'Recomputed once the five minutes are over.');
    }
}
