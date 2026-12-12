<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CreditTrail;
use App\Entity\Order;
use App\Entity\Payment;
use App\Entity\Refund;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Service\BrevoEmailService;
use App\Service\PaystackService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Admin cancellation of a paid order: the admin must choose how the customer gets their money back, a refund
 * to their payment method or store credit, among what the order allows.
 */
#[AllowMockObjectsWithoutExpectations]
final class AdminOrderCancellationTest extends WebTestCase
{
    private int $adminId;
    private int $customerId;
    private PaystackService&MockObject $paystack;
    private BrevoEmailService&MockObject $brevo;

    /** @var list<array{string, int}> Paystack refunds requested: [transaction reference, amount] */
    private array $refunds = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $admin = (new User())->setEmail('admin@test.com')->setFirstName('Test')->setLastName('Admin')->setRoles([User::ROLE_SUPER_ADMIN])->setPassword('x');
        $customer = (new User())->setEmail('client@test.com')->setFirstName('Awa')->setLastName('Client')->setPassword('x');
        $customer->setCreditBalance(0);
        $em->persist($admin);
        $em->persist($customer);
        $em->flush();
        $this->adminId = (int) $admin->getId();
        $this->customerId = (int) $customer->getId();

        $this->brevo = $this->createMock(BrevoEmailService::class);
        $this->refunds = [];
        $this->paystack = $this->createMock(PaystackService::class);
        $this->paystack->method('refund')->willReturnCallback(function (string $reference, int $amount): array {
            $this->refunds[] = [$reference, $amount];

            return ['id' => 'rfd_' . count($this->refunds), 'status' => 'pending'];
        });
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function request(string $method, string $uri, ?array $body = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        static::getContainer()->set(PaystackService::class, $this->paystack);
        // The cancellation email is sent synchronously: no Brevo in tests.
        static::getContainer()->set(BrevoEmailService::class, $this->brevo);
        $client->loginUser($this->em()->find(User::class, $this->adminId), 'api');
        $client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    /**
     * A placed (paid) order of the customer, paid with these amounts by provider ("paystack" or "store_credit").
     *
     * @param array<string, int> $paid
     */
    private function order(string $uid, array $paid, string $status = OrderStatusEnum::PLACED->value): void
    {
        $em = $this->em();
        $order = (new Order())->setUid($uid)->setStatus($status)->setIsPaidSuccessfully([] !== $paid)
            ->setOrderPrice((float) array_sum($paid))->setFullName('Awa Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setCustomer($em->find(User::class, $this->customerId));
        $order->setPaystackReference('flot_' . $uid);
        $order->setStoreCreditUsed($paid['store_credit'] ?? 0);
        $em->persist($order);
        foreach ($paid as $provider => $amount) {
            $payment = new Payment();
            $payment->setTransactionId($provider . '_' . $uid);
            $payment->setAmount((float) $amount);
            $payment->setCurrencyCode('XOF');
            $payment->setTaxedAmount($amount * 0.18);
            $payment->setFees(0.0);
            $payment->setTaxRate(18);
            $payment->setStatus(Payment::STATUS_SUCCESS);
            $payment->setPaymentMethod('paystack' === $provider ? 'card' : 'store_credit');
            $payment->setPaymentProvider($provider);
            $payment->setUserOrder($order);
            $order->addPayment($payment);
            $em->persist($payment);
        }
        $em->flush();
    }

    /** @return array{string, int} the order's status and the customer's credit balance */
    private function state(string $uid): array
    {
        $em = $this->em();
        $em->clear();

        return [
            (string) $em->getRepository(Order::class)->findOneBy(['uid' => $uid])?->getStatus(),
            (int) $em->find(User::class, $this->customerId)?->getCreditBalance(),
        ];
    }

    public function testThePaidOrderCannotBeCancelledWithoutChoosingHowToPayBack(): void
    {
        $this->order('O-card', ['paystack' => 1000]);

        [$status, $options] = $this->request('GET', '/api/admin/orders/O-card/cancellation-options');
        self::assertSame(200, $status);
        self::assertSame([1000, 0, ['refund', 'credit'], true], [$options['gatewayAmount'], $options['creditAmount'], $options['resolutions'], $options['resolutionRequired']]);

        [$status, $body] = $this->request('POST', '/api/admin/orders/O-card/cancel', []);
        self::assertSame([400, 'cancellation_resolution_required'], [$status, $body['error'] ?? null]);
        self::assertSame([OrderStatusEnum::PLACED->value, 0], $this->state('O-card'));
        self::assertSame(400, $this->request('POST', '/api/admin/orders/O-card/cancel', ['resolution' => 'none'])[0]);
        self::assertSame([], $this->refunds);
    }

    public function testRefundSendsThePaymentBack(): void
    {
        $this->order('O-card', ['paystack' => 1000]);

        [$status, $body] = $this->request('POST', '/api/admin/orders/O-card/cancel', ['resolution' => 'refund']);

        self::assertSame([200, 'refund', true], [$status, $body['resolution'], $body['customerNotified']]);
        self::assertSame([['paystack_O-card', 1000]], $this->refunds);
        self::assertSame([OrderStatusEnum::CANCELLED->value, 0], $this->state('O-card'));
        self::assertSame(Refund::REASON_ORDER_CANCELLATION, $this->em()->getRepository(Refund::class)->findAll()[0]->getReason());
    }

    public function testStoreCreditGivesEverythingBackAsCredit(): void
    {
        $this->order('O-mix', ['paystack' => 700, 'store_credit' => 300]);

        self::assertSame(200, $this->request('POST', '/api/admin/orders/O-mix/cancel', ['resolution' => 'credit'])[0]);

        self::assertSame([], $this->refunds);
        self::assertSame([OrderStatusEnum::CANCELLED->value, 1000], $this->state('O-mix'));
        $trail = $this->em()->getRepository(CreditTrail::class)->findBy(['orderUid' => 'O-mix']);
        self::assertSame([CreditTrail::ACTION_CREDIT, 1000, $this->adminId], [$trail[0]->getAction(), $trail[0]->getAmount(), $trail[0]->getCreditedBy()?->getId()]);
    }

    public function testRefundSendsTheStoreCreditShareBackAsCredit(): void
    {
        $this->order('O-mix', ['paystack' => 700, 'store_credit' => 300]);

        self::assertSame(200, $this->request('POST', '/api/admin/orders/O-mix/cancel', ['resolution' => 'refund'])[0]);

        self::assertSame([['paystack_O-mix', 700]], $this->refunds);
        self::assertSame([OrderStatusEnum::CANCELLED->value, 300], $this->state('O-mix'));
    }

    public function testAnOrderPaidWithStoreCreditCanOnlyBeCredited(): void
    {
        $this->order('O-credit', ['store_credit' => 1000]);

        self::assertSame(['credit'], $this->request('GET', '/api/admin/orders/O-credit/cancellation-options')[1]['resolutions']);
        [$status, $body] = $this->request('POST', '/api/admin/orders/O-credit/cancel', ['resolution' => 'refund']);
        self::assertSame([400, 'refund_unavailable'], [$status, $body['error'] ?? null]);
        self::assertSame([OrderStatusEnum::PLACED->value, 0], $this->state('O-credit'));

        self::assertSame(200, $this->request('POST', '/api/admin/orders/O-credit/cancel', ['resolution' => 'credit'])[0]);
        self::assertSame([OrderStatusEnum::CANCELLED->value, 1000], $this->state('O-credit'));
    }

    public function testAFailedEmailDoesNotTurnTheCancellationIntoAnError(): void
    {
        // The cancellation email renders templates/email/order_cancelled.html.twig locally
        // (SendOrderCancelledMessageHandler); simulate a transport failure once it's cancelled and refunded.
        $this->brevo->method('sendLocalTemplateEmail')->willThrowException(new \RuntimeException('Brevo API unreachable'));
        $this->order('O-card', ['paystack' => 1000]);

        [$status, $body] = $this->request('POST', '/api/admin/orders/O-card/cancel', ['resolution' => 'refund']);

        self::assertSame([200, 'order_cancelled', false], [$status, $body['message'] ?? null, $body['customerNotified'] ?? null]);
        self::assertSame([OrderStatusEnum::CANCELLED->value, 0], $this->state('O-card'));
        self::assertSame([['paystack_O-card', 1000]], $this->refunds, 'refunded once');
    }

    public function testNothingIsRefundedForAnOrderThatCanNoLongerBeCancelled(): void
    {
        $this->order('O-done', ['paystack' => 1000], OrderStatusEnum::DELIVERED->value);

        [$status, $body] = $this->request('POST', '/api/admin/orders/O-done/cancel', ['resolution' => 'refund']);

        self::assertSame([400, 'order_cannot_be_cancelled'], [$status, $body['error'] ?? null]);
        self::assertSame([], $this->refunds);
    }
}
