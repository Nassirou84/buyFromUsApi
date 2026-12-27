<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Enumeration\ProductReturnStatusEnum;
use App\Service\BrevoEmailService;
use App\Service\GcsUploaderService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An admin opens a return on a customer's behalf: same rules as the storefront (delivered, 5-day
 * window, email, quantities), same customer email, and the admin is recorded on the return.
 */
#[AllowMockObjectsWithoutExpectations]
final class AdminOrderReturnTest extends WebTestCase
{
    private KernelBrowser $client;
    private BrevoEmailService&MockObject $brevo;

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $tool = new SchemaTool($this->em());
        $tool->dropDatabase();
        $tool->createSchema($this->em()->getMetadataFactory()->getAllMetadata());

        // The customer email carries a QR code uploaded to cloud storage: neither leaves the test.
        $gcs = $this->createStub(GcsUploaderService::class);
        $gcs->method('uploadDataUri')->willReturn('https://storage.test/return-qr.png');
        static::getContainer()->set(GcsUploaderService::class, $gcs);
        $this->brevo = $this->createMock(BrevoEmailService::class);
        static::getContainer()->set(BrevoEmailService::class, $this->brevo);
    }

    /** The customer gets the "return request received" email exactly once. */
    private function expectReturnEmailTo(string $email): void
    {
        $this->brevo->expects(self::once())->method('sendLocalTemplateEmail')->with($email, self::anything(), self::anything(), self::anything());
    }

    private function user(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('Awa')->setLastName('Diallo')->setRoles($roles);
        $this->em()->persist($user);

        return $user;
    }

    /** @return list<int> order item ids */
    private function deliveredOrder(string $uid, string $deliveredAt, array $quantities, ?User $customer = null, string $status = 'delivered'): array
    {
        $em = $this->em();
        $order = (new Order())->setUid($uid)->setStatus($status)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setDeliveredAt(new DateTime($deliveredAt));
        if ($customer) {
            $order->setCustomer($customer);
        }
        $em->persist($order);
        $category = (new Category())->setTitle('Mode');
        $em->persist($category);

        $ids = [];
        foreach ($quantities as $i => $quantity) {
            $product = (new Product())->setUid('P-' . $uid . '-' . $i)->setTitle('Product ' . $i)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
                ->setCategory($category)->setSlug('product-' . $uid . '-' . $i);
            $em->persist($product);
            $item = (new OrderItem())->setProduct($product)->setQuantity($quantity)->setUnitPrice(500);
            $order->addProduct($item);
            $em->persist($item);
            $em->flush();
            $ids[] = (int) $item->getId();
        }

        return $ids;
    }

    /** @return array{0: int, 1: mixed} */
    private function request(User $as, string $method, string $uri, ?array $body = null): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], null === $body ? null : json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testEligibilityListsWhatIsLeftToReturn(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$first, $second] = $this->deliveredOrder('O-1', '-2 days', [2, 1]);
        // One unit of the first line is already claimed by another return.
        $order = $this->em()->getRepository(Order::class)->findOneBy(['uid' => 'O-1']);
        $previous = (new ProductReturn())->setUid('R-old')->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $previous->addReturnItem((new ProductReturnItem())->setOrderItem($this->em()->find(OrderItem::class, $first))->setQuantity(1)->setReason('rr.reason_wrong'));
        $this->em()->persist($previous);

        [$status, $data] = $this->request($admin, 'GET', '/api/admin/orders/O-1/return-eligibility');

        self::assertSame(200, $status);
        self::assertTrue($data['eligible'], (string) json_encode($data));
        self::assertSame('client@test.com', $data['email']);
        self::assertFalse($data['acceptStoreCredit']);
        self::assertSame((new DateTime('+3 days'))->format('Y-m-d'), substr($data['returnWindowEndsAt'], 0, 10));
        self::assertSame([$first => 1, $second => 1], array_column($data['items'], 'availableQuantity', 'id'));
    }

    public function testEligibilitySaysWhyAReturnCannotBeOpened(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $this->deliveredOrder('O-late', '-6 days', [1]);
        $this->deliveredOrder('O-transit', '-1 day', [1], null, 'in_transit');

        [, $late] = $this->request($admin, 'GET', '/api/admin/orders/O-late/return-eligibility');
        [, $transit] = $this->request($admin, 'GET', '/api/admin/orders/O-transit/return-eligibility');

        self::assertSame([false, 'return_window_expired'], [$late['eligible'], $late['reason']]);
        self::assertSame([false, 'only_delivered_orders_allowed'], [$transit['eligible'], $transit['reason']]);
    }

    public function testAnAdminOpensAReturnAndIsRecorded(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $customer = $this->user('client@test.com', ['ROLE_USER']);
        [$item] = $this->deliveredOrder('O-1', '-2 days', [2], $customer);
        // The customer gets the same "return request received" email as from the storefront.
        $this->expectReturnEmailTo('client@test.com');

        [$status, $data] = $this->request($admin, 'POST', '/api/admin/orders/O-1/returns', [
            'email' => 'client@test.com',
            'resolution' => 'credit',
            'message' => 'Called the support line.',
            'items' => [['itemId' => $item, 'quantity' => 2, 'reason' => 'rr.reason_defective']],
        ]);

        self::assertSame(201, $status, (string) json_encode($data));
        self::assertSame('Awa Diallo', $data['createdBy']);
        $this->em()->clear();
        $return = $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => $data['returnUid']]);
        self::assertSame('admin@test.com', $return?->getCreatedBy()?->getEmail());
        self::assertSame('initiated', $return->getStatus());
        self::assertSame('Called the support line.', $return->getAdditionalDetails());

        [, $detail] = $this->request($admin, 'GET', '/api/product-returns/uid/' . $data['returnUid']);
        self::assertSame('Awa Diallo', $detail['createdByAdminName']);
    }

    public function testTheStorefrontRulesStillApply(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$late] = $this->deliveredOrder('O-late', '-6 days', [1]);
        [$item] = $this->deliveredOrder('O-1', '-1 day', [1]);
        $body = fn (int $id, string $email = 'client@test.com', int $qty = 1): array => [
            'email' => $email, 'resolution' => 'refund', 'items' => [['itemId' => $id, 'quantity' => $qty, 'reason' => 'rr.reason_defective']],
        ];

        self::assertSame('return_window_expired', $this->request($admin, 'POST', '/api/admin/orders/O-late/returns', $body($late))[1]['error']);
        self::assertSame('email_mismatch', $this->request($admin, 'POST', '/api/admin/orders/O-1/returns', $body($item, 'other@test.com'))[1]['error']);
        self::assertSame('return_quantity_exceeds_available', $this->request($admin, 'POST', '/api/admin/orders/O-1/returns', $body($item, 'client@test.com', 2))[1]['error']);
        self::assertSame('store_credit_not_available_for_guest_order', $this->request($admin, 'POST', '/api/admin/orders/O-1/returns', ['resolution' => 'credit'] + $body($item))[1]['error']);
        self::assertSame(404, $this->request($admin, 'POST', '/api/admin/orders/O-missing/returns', $body($item))[0]);
        self::assertSame(0, $this->em()->getRepository(ProductReturn::class)->count([]));
    }

    public function testOnlyAdmins(): void
    {
        $customer = $this->user('client@test.com', ['ROLE_USER']);
        [$item] = $this->deliveredOrder('O-1', '-1 day', [1], $customer);

        self::assertSame(403, $this->request($customer, 'GET', '/api/admin/orders/O-1/return-eligibility')[0]);
        self::assertSame(403, $this->request($customer, 'POST', '/api/admin/orders/O-1/returns', [
            'email' => 'client@test.com', 'resolution' => 'refund', 'items' => [['itemId' => $item, 'quantity' => 1, 'reason' => 'rr.reason_defective']],
        ])[0]);
    }

    public function testAStorefrontReturnHasNoAdmin(): void
    {
        [$item] = $this->deliveredOrder('O-1', '-1 day', [1]);
        $this->expectReturnEmailTo('client@test.com');

        $this->em()->flush();
        $this->client->request('POST', '/api/product-returns/initiate', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode([
            'orderNumber' => 'O-1', 'email' => 'client@test.com', 'resolution' => 'refund',
            'items' => [['itemId' => $item, 'quantity' => 1, 'reason' => 'rr.reason_defective']],
        ]));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $uid = json_decode((string) $this->client->getResponse()->getContent(), true)['returnUid'];
        $this->em()->clear();
        self::assertNull($this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => $uid])?->getCreatedBy());
    }
}
