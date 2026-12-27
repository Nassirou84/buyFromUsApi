<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\Refund;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnDecisionEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Service\ProductReturnSummaryService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * GET /api/admin/product-returns/summary: the figures shown above the admin returns queue.
 */
final class AdminProductReturnSummaryTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $userIds = [];
    private int $productId;

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
        static::getContainer()->get(CacheInterface::class)->delete(ProductReturnSummaryService::CACHE_KEY);

        foreach (['admin' => [User::ROLE_ADMIN], 'driver' => [User::ROLE_COURRIER], 'customer' => []] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Test')->setLastName($name)->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $users[$name] = $user;
        }
        $category = (new Category())->setTitle('Mode');
        $em->persist($category);
        $product = (new Product())->setUid('P-1')->setTitle('Robe')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
            ->setCategory($category)->setSlug('robe');
        $em->persist($product);
        $em->flush();
        $this->productId = (int) $product->getId();
        $this->userIds = array_map(static fn (User $u): int => (int) $u->getId(), $users);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(?string $as): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->userIds[$as]), 'api');
        }
        $client->request('GET', '/api/admin/product-returns/summary', [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    private function order(string $uid, ?string $deliveredAt): Order
    {
        $order = (new Order())->setUid($uid)->setStatus(OrderStatusEnum::DELIVERED->value)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Awa Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $order->setDeliveredAt(null === $deliveredAt ? null : new DateTime($deliveredAt));
        $this->em()->persist($order);

        return $order;
    }

    /** @param list<array{string, ?string}> $lines reason and decision of each returned line */
    private function productReturn(string $uid, Order $order, string $status, string $createdAt, array $lines): ProductReturn
    {
        $em = $this->em();
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus($status)->setCreatedAt(new DateTime($createdAt));
        $em->persist($return);
        foreach ($lines as [$reason, $decision]) {
            $orderItem = new OrderItem();
            $orderItem->setCurrentOrder($order);
            $orderItem->setProduct($em->find(Product::class, $this->productId));
            $orderItem->setQuantity(1);
            $orderItem->setUnitPrice(1000);
            $em->persist($orderItem);
            $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(1)->setReason($reason)->setDecision($decision);
            $return->addReturnItem($item);
            $em->persist($item);
        }

        return $return;
    }

    public function testOnlyAdminsCanReadTheSummary(): void
    {
        self::assertSame(401, $this->request(null)[0]);
        self::assertSame(403, $this->request('customer')[0]);
    }

    public function testTheSummaryAddsUpTheReturns(): void
    {
        $em = $this->em();
        $orders = [];
        foreach (range(1, 8) as $i) {
            $orders[] = $this->order('O-' . $i, '-' . $i . ' days');
        }
        $old = $this->order('O-old', '-40 days');
        $this->order('O-undelivered', null);

        // Two new requests: one still waiting for a driver, one already assigned to a driver.
        $this->productReturn('R-1', $orders[0], ProductReturnStatusEnum::INITIATED->value, 'now', [['rr.reason_defective', null]]);
        $assigned = $this->productReturn('R-2', $orders[1], ProductReturnStatusEnum::INITIATED->value, 'now', [['rr.reason_defective', null]]);
        $collection = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($em->find(User::class, $this->userIds['driver']));
        $assigned->addAssignDelivery($collection);
        $em->persist($collection);

        // A driver refused the pickup: back to waiting for a driver, and counted as refused.
        $refused = $this->productReturn('R-6', $this->order('O-refused', null), ProductReturnStatusEnum::INITIATED->value, 'now', []);
        $refusedPickup = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($em->find(User::class, $this->userIds['driver']))
            ->setIsCompleted(true)->setIsReturnDenied(true)->setDeniedReason('Customer refused to hand it over.');
        $refused->addAssignDelivery($refusedPickup)->setIsDeniedCollection(true);
        $em->persist($refusedPickup);

        // Collected and being inspected: one line decided, one still to decide.
        $inspected = $this->productReturn('R-3', $orders[2], ProductReturnStatusEnum::COLLECTED->value, '-8 days', [
            ['rr.reason_wrong', ProductReturnDecisionEnum::APPROVED->value],
            ['rr.reason_defective', null],
        ]);

        $this->productReturn('R-4', $orders[3], ProductReturnStatusEnum::COMPLETED->value, '-10 days', [['rr.reason_changed', ProductReturnDecisionEnum::APPROVED->value]])
            ->setTotalToBeRefunded(5000)->setCompletedAt(new DateTime());
        // Completed yesterday and opened in the previous 30-day window: counted in neither today nor the current rate.
        $this->productReturn('R-5', $old, ProductReturnStatusEnum::COMPLETED->value, '-45 days', [['rr.reason_other', ProductReturnDecisionEnum::APPROVED->value]])
            ->setTotalToBeRefunded(9999)->setCompletedAt(new DateTime('-1 day'));

        $payment = new Payment();
        $payment->setTransactionId('paystack_O-3')->setAmount(1000.0)->setCurrencyCode('XOF')->setTaxedAmount(180.0)->setFees(0.0)->setTaxRate(18)
            ->setStatus(Payment::STATUS_SUCCESS)->setPaymentMethod('card')->setPaymentProvider('paystack')->setUserOrder($orders[2]);
        $em->persist($payment);
        $refund = new Refund('RF-R-3-1', $payment, $em->find(User::class, $this->userIds['admin']), Refund::REASON_PRODUCT_RETURN, 1000, 0, 0, $inspected);
        $refund->markSubmitted(null, Refund::STATUS_NEEDS_ATTENTION, null, []);
        $em->persist($refund);
        $em->flush();

        [$status, $summary] = $this->request('admin');

        self::assertSame(200, $status);
        self::assertSame(['count' => 4, 'createdToday' => 3, 'awaitingPickup' => 2, 'pickupsRefused' => 1], $summary['open']);
        self::assertSame([1, 1], [$summary['inspection']['count'], $summary['inspection']['itemsPendingDecision']]);
        self::assertSame((new DateTime('-8 days'))->format('Y-m-d'), substr((string) $summary['inspection']['oldestOpenedAt'], 0, 10));
        self::assertSame(['amount' => 5000, 'count' => 1, 'currency' => 'XOF', 'refundsNeedingAttention' => 1], $summary['refundedToday']);
        // 4 of the 8 orders delivered in the last 30 days were returned; 1 of 1 in the 30 days before.
        self::assertEquals(['rate' => 50.0, 'previousRate' => 100.0, 'periodDays' => 30, 'topReason' => ['code' => 'rr.reason_defective', 'share' => 60]], $summary['returnRate']);        self::assertSame(['initiated' => 3, 'collected' => 1, 'completed' => 2], $summary['statusCounts']);
    }

    public function testTheSummaryIsCachedForFiveMinutes(): void
    {
        // The test cache pool is reset between requests, so the caching is checked on the service itself.
        $clock = new MockClock();
        $service = new ProductReturnSummaryService($this->em(), new ArrayAdapter(0, false, 0, 0, $clock));
        $order = $this->order('O-1', '-1 day');
        $this->em()->flush();

        self::assertSame(0, $service->getSummary()['open']['count']);

        $this->productReturn('R-1', $order, ProductReturnStatusEnum::INITIATED->value, 'now', [['rr.reason_defective', null]]);
        $this->em()->flush();

        $clock->sleep(ProductReturnSummaryService::CACHE_TTL - 1);
        self::assertSame(0, $service->getSummary()['open']['count'], 'Still the cached figures within five minutes.');

        $clock->sleep(2);
        self::assertSame(1, $service->getSummary()['open']['count'], 'Recomputed once the five minutes are over.');
    }

    public function testTheRateCountsEachReturnedOrderOnce(): void
    {
        $returnedTwice = $this->order('O-1', '-2 days');
        $this->order('O-2', '-3 days');
        $this->productReturn('R-1', $returnedTwice, ProductReturnStatusEnum::COMPLETED->value, '-1 day', [['rr.reason_wrong', null]]);
        $this->productReturn('R-2', $returnedTwice, ProductReturnStatusEnum::INITIATED->value, 'now', [['rr.reason_defective', null]]);
        $this->em()->flush();

        // One of the two delivered orders came back, twice: 50%, not 2 returns / 2 deliveries = 100%.
        self::assertEquals(50.0, $this->request('admin')[1]['returnRate']['rate']);
    }

    public function testNoDeliveriesMeansNoRate(): void
    {
        [, $summary] = $this->request('admin');

        self::assertSame(['rate' => null, 'previousRate' => null, 'periodDays' => 30, 'topReason' => null], $summary['returnRate']);
        self::assertNull($summary['inspection']['oldestOpenedAt']);
    }
}
