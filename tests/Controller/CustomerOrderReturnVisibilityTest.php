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
use App\Enumeration\ProductReturnDecisionEnum;
use App\Enumeration\ProductReturnStatusEnum;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A customer's own order view shows whether it has a return, and its customer-safe status and
 * result, without leaking the admin-only internal note or staff identities.
 */
final class CustomerOrderReturnVisibilityTest extends WebTestCase
{
    private KernelBrowser $client;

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
    }

    private function user(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('Awa')->setLastName('Diallo')->setRoles($roles);
        $this->em()->persist($user);

        return $user;
    }

    /** @return array{0: Order, 1: OrderItem} */
    private function deliveredOrderWithItem(string $uid, User $customer): array
    {
        $em = $this->em();
        $order = (new Order())->setUid($uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setDeliveredAt(new DateTime('-2 days'))
            ->setCustomer($customer);
        $em->persist($order);
        $category = (new Category())->setTitle('Mode');
        $em->persist($category);
        $product = (new Product())->setUid('P-' . $uid)->setTitle('Return me')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
            ->setCategory($category)->setSlug('product-' . $uid);
        $em->persist($product);
        $item = (new OrderItem())->setProduct($product)->setQuantity(1)->setUnitPrice(500);
        $order->addProduct($item);
        $em->persist($item);
        $em->flush();

        return [$order, $item];
    }

    /** @return array{0: int, 1: mixed} */
    private function request(User $as, string $method, string $uri): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request($method, $uri, [], [], ['HTTP_ACCEPT' => 'application/ld+json']);

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testACustomerSeesTheirReturnsStatusAndResult(): void
    {
        $customer = $this->user('client@test.com', ['ROLE_USER']);
        [$order, $item] = $this->deliveredOrderWithItem('O-1', $customer);

        $return = (new ProductReturn())->setUid('R-1')->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::COMPLETED->value)
            ->setCreatedAt(new DateTime('-1 day'))->setCompletedAt(new DateTime())
            ->setTotalToBeRefunded(500)->setReturnNote('Internal: called twice, be lenient.');
        $returnItem = (new ProductReturnItem())->setOrderItem($item)->setQuantity(1)
            ->setReason('rr.reason_defective')->setDecision(ProductReturnDecisionEnum::APPROVED->value)
            ->setDecidedAt(new DateTime());
        $return->addReturnItem($returnItem);
        $this->em()->persist($return);
        $this->em()->flush();
        // The owning side (ProductReturn::returnOrder) was set directly, so the identity-mapped
        // $order's inverse collection won't reflect it until the next request re-fetches from DB.
        $this->em()->clear();

        [$status, $data] = $this->request($customer, 'GET', '/api/customer/' . $customer->getId() . '/orders');

        self::assertSame(200, $status, (string) json_encode($data));
        $order = $data['member'][0];
        self::assertCount(1, $order['productReturns']);
        $apiReturn = $order['productReturns'][0];
        self::assertSame('R-1', $apiReturn['uid']);
        self::assertSame('completed', $apiReturn['status']);
        self::assertSame('refund', $apiReturn['refundtype']);
        self::assertSame(500, $apiReturn['totalToBeRefunded']);
        self::assertCount(1, $apiReturn['returnItems']);
        self::assertSame('approved', $apiReturn['returnItems'][0]['decision']);
        self::assertSame('Return me', $apiReturn['returnItems'][0]['orderItem']['product']['title']);

        // The admin's internal note never reaches the customer.
        self::assertArrayNotHasKey('returnNote', $apiReturn);
    }

    public function testAnOrderWithNoReturnHasAnEmptyList(): void
    {
        $customer = $this->user('client@test.com', ['ROLE_USER']);
        $this->deliveredOrderWithItem('O-1', $customer);

        [$status, $data] = $this->request($customer, 'GET', '/api/customer/' . $customer->getId() . '/orders');

        self::assertSame(200, $status, (string) json_encode($data));
        self::assertSame([], $data['member'][0]['productReturns']);
    }
}
