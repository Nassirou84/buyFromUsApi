<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Inventory;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnStatusEnum;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * /api/admin/inventory: the manager's inventory list, serial number lookup, adding stock and updating quantities.
 */
final class AdminInventoryTest extends WebTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        static::createClient();
        $em = $this->em();
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $users = [];
        foreach (['admin' => [User::ROLE_ADMIN], 'customer' => []] as $name => $roles) {
            $user = (new User())->setEmail($name . '@test.com')->setFirstName('Awa')->setLastName(ucfirst($name))->setRoles($roles)->setPassword('x');
            $em->persist($user);
            $users[$name] = $user;
        }
        $category = (new Category())->setTitle('Audio');
        $em->persist($category);
        $products = [];
        foreach (['casque' => 'Casque Bluetooth', 'enceinte' => 'Enceinte portable'] as $slug => $title) {
            $product = (new Product())->setUid('P-' . $slug)->setTitle($title)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
                ->setCategory($category)->setSlug($slug);
            $em->persist($product);
            $products[$slug] = $product;
        }
        $order = (new Order())->setUid('O-1')->setStatus(OrderStatusEnum::DELIVERED->value)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('customer@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setCustomer($users['customer']);
        $em->persist($order);
        // A speaker sold with serial SN-SOLD-1, then returned in grade A.
        $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($products['enceinte'])->setQuantity(1)->setUnitPrice(1000);
        $orderItem->setProductSerialNumber('SN-SOLD-1');
        $em->persist($orderItem);
        $return = (new ProductReturn())->setUid('R-1')->setReturnOrder($order)->setEmail('customer@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $em->persist($return);
        $returnItem = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(1)->setReason('defective')
            ->setItemCondition(ProductReturnItem::CONDITION_GRADE_A);
        $return->addReturnItem($returnItem);
        $em->persist($returnItem);
        $returned = (new Inventory())->setProduct($products['enceinte'])->setProductReturnItem($returnItem)->setQuantity(1)
            ->setType(Inventory::TYPE_RETURN)->setIsAvailable(true)->setCanBeResold(true)->setCreatedAt(new DateTime('-2 days'));
        $em->persist($returned);
        $em->flush();

        $this->ids = [
            'admin' => (int) $users['admin']->getId(),
            'customer' => (int) $users['customer']->getId(),
            'casque' => (int) $products['casque']->getId(),
            'enceinte' => (int) $products['enceinte']->getId(),
            'returned' => (int) $returned->getId(),
        ];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(?string $as, string $method, string $uri, ?array $body = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        if (null !== $as) {
            $client->loginUser($this->em()->find(User::class, $this->ids[$as]), 'api');
        }
        $client->request($method, $uri, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], null === $body ? null : (string) json_encode($body));

        return [$client->getResponse()->getStatusCode(), json_decode((string) $client->getResponse()->getContent(), true) ?? []];
    }

    public function testOnlyAdminsCanUseTheInventory(): void
    {
        self::assertSame(401, $this->call(null, 'GET', '/api/admin/inventory')[0]);
        self::assertSame(403, $this->call('customer', 'GET', '/api/admin/inventory')[0]);
        self::assertSame(403, $this->call('customer', 'GET', '/api/admin/inventory/lookup?serialNumber=SN-SOLD-1')[0]);
        self::assertSame(403, $this->call('customer', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 1])[0]);
        self::assertSame(403, $this->call('customer', 'PATCH', '/api/admin/inventory/' . $this->ids['returned'], ['quantity' => 3])[0]);
    }

    public function testAddingStockRecordsTheAdminAndShowsTheSourceInTheList(): void
    {
        [$status, $added] = $this->call('admin', 'POST', '/api/admin/inventory', [
            'productId' => $this->ids['casque'], 'quantity' => 4, 'serialNumber' => '  SN-NEW-9  ', 'canBeResold' => true,
        ]);

        self::assertSame(201, $status);
        self::assertSame(4, $added['quantity']);
        self::assertSame('SN-NEW-9', $added['serialNumber']);
        self::assertTrue($added['isAvailable']);
        self::assertSame('Casque Bluetooth', $added['product']['title']);
        self::assertSame('stock', $added['source']['type']);
        self::assertSame(['fullName' => 'Awa Admin', 'email' => 'admin@test.com'], $added['source']['addedBy']);

        [$status, $page] = $this->call('admin', 'GET', '/api/admin/inventory');
        self::assertSame(200, $status);
        self::assertSame(2, $page['totalItems']);
        // Newest first: the stock just added, then the return from two days ago with its RMA and order.
        self::assertSame($added['id'], $page['items'][0]['id']);
        $fromReturn = $page['items'][1]['source'];
        self::assertSame('return', $fromReturn['type']);
        self::assertSame('R-1', $fromReturn['returnUid']);
        self::assertSame('O-1', $fromReturn['orderUid']);
        self::assertSame('grade_a', $fromReturn['itemCondition']);
        self::assertNull($fromReturn['addedBy']);
    }

    public function testTheListFiltersBySourceAndSearch(): void
    {
        $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 2, 'serialNumber' => 'ABC-123']);

        self::assertSame(['return'], array_column(array_column($this->call('admin', 'GET', '/api/admin/inventory?type=return')[1]['items'], 'source'), 'type'));
        self::assertSame(1, $this->call('admin', 'GET', '/api/admin/inventory?type=stock')[1]['totalItems']);
        self::assertSame(1, $this->call('admin', 'GET', '/api/admin/inventory?search=enceinte')[1]['totalItems']);
        self::assertSame(1, $this->call('admin', 'GET', '/api/admin/inventory?search=abc-1')[1]['totalItems']);
        self::assertSame(0, $this->call('admin', 'GET', '/api/admin/inventory?available=0')[1]['totalItems']);
        self::assertSame(400, $this->call('admin', 'GET', '/api/admin/inventory?type=gift')[0]);
    }

    public function testLookupFindsTheEntryThenTheSoldUnitThenNothing(): void
    {
        $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 2, 'serialNumber' => 'SN-STOCK-1']);

        // Already in stock: the entry, whose quantity the manager offers to update. Case does not matter.
        [$status, $found] = $this->call('admin', 'GET', '/api/admin/inventory/lookup?serialNumber=sn-stock-1');
        self::assertSame(200, $status);
        self::assertSame('inventory', $found['match']);
        self::assertSame($this->ids['casque'], $found['product']['id']);
        self::assertSame(2, $found['inventory']['quantity']);

        // Not in stock but sold in an order: the product is known.
        [, $sold] = $this->call('admin', 'GET', '/api/admin/inventory/lookup?serialNumber=SN-SOLD-1');
        self::assertSame('order_item', $sold['match']);
        self::assertSame($this->ids['enceinte'], $sold['product']['id']);
        self::assertSame('O-1', $sold['orderUid']);
        self::assertNull($sold['inventory']);

        [, $unknown] = $this->call('admin', 'GET', '/api/admin/inventory/lookup?serialNumber=NOPE');
        self::assertNull($unknown['match']);
        self::assertNull($unknown['product']);

        self::assertSame(400, $this->call('admin', 'GET', '/api/admin/inventory/lookup?serialNumber=%20')[0]);
    }

    public function testASerialNumberIsOnlyAddedOnce(): void
    {
        [, $first] = $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 1, 'serialNumber' => 'SN-DUP']);
        [$status, $conflict] = $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 1, 'serialNumber' => 'sn-dup']);

        self::assertSame(409, $status);
        self::assertSame('serial_number_exists', $conflict['error']);
        self::assertSame($first['id'], $conflict['inventory']['id']);
        self::assertSame(1, $this->call('admin', 'GET', '/api/admin/inventory?type=stock')[1]['totalItems']);
    }

    public function testAddRejectsBadInput(): void
    {
        self::assertSame(400, $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 0])[0]);
        self::assertSame(400, $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => '2'])[0]);
        self::assertSame(400, $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => $this->ids['casque'], 'quantity' => 1, 'serialNumber' => str_repeat('x', 101)])[0]);
        self::assertSame(404, $this->call('admin', 'POST', '/api/admin/inventory', ['productId' => 999999, 'quantity' => 1])[0]);
    }

    public function testUpdatingAnEntryChangesItsQuantityAndFlags(): void
    {
        [$status, $updated] = $this->call('admin', 'PATCH', '/api/admin/inventory/' . $this->ids['returned'], ['quantity' => 3, 'isAvailable' => false]);

        self::assertSame(200, $status);
        self::assertSame(3, $updated['quantity']);
        self::assertFalse($updated['isAvailable']);
        self::assertTrue($updated['canBeResold']);
        self::assertNotNull($updated['updatedAt']);
        // The source of a returned item is kept.
        self::assertSame('return', $updated['source']['type']);

        self::assertSame(400, $this->call('admin', 'PATCH', '/api/admin/inventory/' . $this->ids['returned'], ['quantity' => -1])[0]);
        self::assertSame(400, $this->call('admin', 'PATCH', '/api/admin/inventory/' . $this->ids['returned'], [])[0]);
        self::assertSame(404, $this->call('admin', 'PATCH', '/api/admin/inventory/999999', ['quantity' => 1])[0]);
    }
}
