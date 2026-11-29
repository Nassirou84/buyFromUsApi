<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\CreditTrail;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Payment;
use App\Entity\Product;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Service\OrderService;
use App\Service\PaymentFinalizationService;
use App\Service\StoreCreditService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Store credit at checkout: applied (debited + CreditTrail) when the pending order is
 * created, settled without Paystack when it covers the whole order, recorded as its
 * own Payment next to the Paystack one when it covers part, and given back when the
 * checkout is aborted.
 */
final class StoreCreditCheckoutTest extends WebTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testCreditCoveringTheOrderIsSettledWithoutPaystack(): void
    {
        $user = $this->persistUser(5000);
        $order = $this->persistOrderWithCredit($user, 'O-full01', 1000.0);

        self::assertSame(1000, $order->getStoreCreditUsed());
        self::assertSame(0.0, $order->getAmountDue());
        self::assertSame(4000, $this->reload($user)->getCreditBalance());

        $result = static::getContainer()->get(PaymentFinalizationService::class)->finalizeWithStoreCredit($order);

        self::assertSame('finalized', $result['outcome']);
        $this->em->clear();
        $order = $this->em->getRepository(Order::class)->findOneBy(['uid' => 'O-full01']);
        self::assertTrue($order->isPaidSuccessfully());
        self::assertSame(OrderStatusEnum::PLACED->value, $order->getStatus());

        $payments = $this->em->getRepository(Payment::class)->findBy(['userOrder' => $order]);
        self::assertCount(1, $payments);
        self::assertSame('store_credit', $payments[0]->getPaymentProvider());
        self::assertSame(1000.0, $payments[0]->getAmount());

        $trail = $this->em->getRepository(CreditTrail::class)->findBy(['orderUid' => 'O-full01']);
        self::assertCount(1, $trail);
        self::assertSame(CreditTrail::ACTION_DEBIT, $trail[0]->getAction());
        self::assertSame(1000, $trail[0]->getAmount());
        self::assertSame(4000, $trail[0]->getBalanceAfter());

        // Replay: no second payment.
        $again = static::getContainer()->get(PaymentFinalizationService::class)->finalizeWithStoreCredit($order);
        self::assertSame('already_processed', $again['outcome']);
        self::assertCount(1, $this->em->getRepository(Payment::class)->findBy(['userOrder' => $order]));
    }

    public function testPartialCreditLeavesTheRestForPaystackAndRecordsBothPayments(): void
    {
        $user = $this->persistUser(300);
        $order = $this->persistOrderWithCredit($user, 'O-part01', 1000.0);

        self::assertSame(300, $order->getStoreCreditUsed());
        self::assertSame(700.0, $order->getAmountDue());
        self::assertSame(0, $this->reload($user)->getCreditBalance());

        $finalizer = static::getContainer()->get(PaymentFinalizationService::class);
        self::assertSame('amount_due', $finalizer->finalizeWithStoreCredit($order)['outcome']);

        // Paystack collected only the amount due (subunit).
        $result = $finalizer->finalize([
            'status' => 'success',
            'amount' => 70000,
            'currency' => 'XOF',
            'channel' => 'card',
            'metadata' => ['order_uid' => 'O-part01'],
        ], (string) $order->getPaystackReference());

        self::assertSame('finalized', $result['outcome']);
        $this->em->clear();
        $order = $this->em->getRepository(Order::class)->findOneBy(['uid' => 'O-part01']);
        self::assertTrue($order->isPaidSuccessfully());

        $byProvider = [];
        foreach ($this->em->getRepository(Payment::class)->findBy(['userOrder' => $order]) as $payment) {
            $byProvider[$payment->getPaymentProvider()] = $payment->getAmount();
        }
        self::assertSame(['paystack' => 700.0, 'store_credit' => 300.0], $this->sorted($byProvider));
    }

    public function testAbortGivesTheCreditBack(): void
    {
        $user = $this->persistUser(5000);
        $this->persistOrderWithCredit($user, 'O-abrt01', 1000.0);
        $this->em->clear();

        self::assertTrue(static::getContainer()->get(OrderService::class)->abortPendingOrder('O-abrt01'));

        $this->em->clear();
        self::assertSame(5000, $this->em->getRepository(User::class)->find($user->getId())->getCreditBalance());

        $actions = array_map(
            static fn (CreditTrail $t): string => $t->getAction() . ':' . $t->getAmount(),
            $this->em->getRepository(CreditTrail::class)->findBy(['orderUid' => 'O-abrt01'], ['id' => 'ASC']),
        );
        self::assertSame([CreditTrail::ACTION_DEBIT . ':1000', CreditTrail::ACTION_CREDIT . ':1000'], $actions);
    }

    public function testNoCreditMeansNothingApplied(): void
    {
        $user = $this->persistUser(0);
        $order = $this->persistOrderWithCredit($user, 'O-none01', 1000.0);

        self::assertSame(0, $order->getStoreCreditUsed());
        self::assertSame(1000.0, $order->getAmountDue());
        self::assertSame([], $this->em->getRepository(CreditTrail::class)->findAll());
    }

    private function persistUser(int $credit): User
    {
        $user = (new User())->setEmail('credit-' . bin2hex(random_bytes(3)) . '@test.com')
            ->setPassword('x')->setFirstName('a')->setLastName('b');
        $user->setCreditBalance($credit);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Mirrors OrderService::createPendingOrder(): order + item + credit applied in one transaction.
     */
    private function persistOrderWithCredit(User $user, string $uid, float $price): Order
    {
        $category = (new Category())->setTitle('Cat ' . $uid);
        $this->em->persist($category);
        $product = (new Product())
            ->setTitle('Product ' . $uid)
            ->setSeller('amazon')
            ->setBrand('TestBrand')
            ->setUsdPrice(10.0)
            ->setFullPrice($price)
            ->setIsAvailable(true)
            ->setProductCondition('new')
            ->setCategory($category)
            ->setUid('P-' . substr($uid, 2));
        $this->em->persist($product);

        $order = new Order();
        $order->setUid($uid);
        $order->setPaystackReference('flot_' . $uid . '_test');
        $order->setStatus(OrderStatusEnum::PENDING->value);
        $order->setIsPaidSuccessfully(false);
        $order->setOrderPrice($price);
        $order->setFullName('Test Buyer');
        $order->setEmail($user->getEmail());
        $order->setStreet('1 Rue du Test');
        $order->setCity('Abidjan');
        $order->setState('Lagunes');
        $order->setAccessToken(bin2hex(random_bytes(8)));
        $order->setCustomer($user);

        $item = new OrderItem();
        $item->setCurrentOrder($order);
        $item->setProduct($product);
        $item->setQuantity(1);
        $item->setUnitPrice($price);
        $order->addProduct($item);

        $this->em->wrapInTransaction(function () use ($order, $item, $user): void {
            $this->em->persist($order);
            $this->em->persist($item);
            static::getContainer()->get(StoreCreditService::class)->applyToOrder($user, $order);
            $this->em->flush();
        });

        return $order;
    }

    private function reload(User $user): User
    {
        $this->em->refresh($user);

        return $user;
    }

    /**
     * @param array<string, float|null> $values
     *
     * @return array<string, float|null>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
