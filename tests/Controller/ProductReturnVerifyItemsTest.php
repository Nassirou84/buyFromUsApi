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
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /api/product-returns/{uid}/verify-items: a driver brought the parcel back. Before inspection
 * starts (grading, decisions, completion) the admin checks each item's serial number against the
 * order, or confirms an item that has none.
 */
final class ProductReturnVerifyItemsTest extends WebTestCase
{
    private KernelBrowser $client;

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $tool = new SchemaTool($this->em());
        $tool->dropDatabase();
        $tool->createSchema($this->em()->getMetadataFactory()->getAllMetadata());
    }

    private function user(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('Kofi')->setLastName('Mensah')->setRoles($roles);
        $this->em()->persist($user);

        return $user;
    }

    /**
     * A return the driver already collected, with one line per given serial number (null: none).
     *
     * @param list<?string> $serials
     *
     * @return list<int> the return item ids, in order
     */
    private function collectedReturn(string $uid, array $serials): array
    {
        $em = $this->em();
        $order = (new Order())->setUid('O-' . $uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $em->persist($order);
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::COLLECTED->value)->setCreatedAt(new DateTime());
        $em->persist($return);

        $category = (new Category())->setTitle('Mode');
        $em->persist($category);

        $items = [];
        foreach ($serials as $i => $serial) {
            $product = (new Product())->setUid('P-' . $uid . '-' . $i)->setTitle('Product ' . $i)->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(10.0)->setFullPrice(1000.0)->setIsAvailable(true)->setProductCondition('new')
                ->setCategory($category)->setSlug('product-' . $uid . '-' . $i);
            $em->persist($product);
            $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($product)->setQuantity(1)->setUnitPrice(500);
            if (null !== $serial) {
                $orderItem->setProductSerialNumber($serial);
            }
            $em->persist($orderItem);
            $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(1)->setReason('rr.reason_defective');
            $return->addReturnItem($item);
            $em->persist($item);
            $items[] = $item;
        }
        $em->flush();

        return array_map(static fn (ProductReturnItem $item): int => (int) $item->getId(), $items);
    }

    /** @return array{0: int, 1: mixed} */
    private function request(User $as, string $method, string $path, ?array $body = null): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], null === $body ? null : json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    /** @return array{0: int, 1: mixed} */
    private function verify(User $as, string $uid, array $items): array
    {
        return $this->request($as, 'POST', '/api/product-returns/' . $uid . '/verify-items', ['items' => $items]);
    }

    private function reload(string $uid): ?ProductReturn
    {
        $this->em()->clear();

        return $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => $uid]);
    }

    private function setReturnStatus(string $uid, ProductReturnStatusEnum $status): void
    {
        $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => $uid])?->setStatus($status->value);
        $this->em()->flush();
    }

    public function testInspectionIsBlockedUntilTheItemsAreChecked(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$item] = $this->collectedReturn('R-1', ['SN-1']);

        [$status, $data] = $this->request($admin, 'PATCH', '/api/product-returns/uid/R-1/item/' . $item . '/condition', ['condition' => 'like_new', 'controls' => []]);
        self::assertSame(409, $status);
        self::assertSame('return_items_not_verified', $data['error']);

        foreach (['approve', 'reject'] as $action) {
            [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/item/' . $item . '/' . $action);
            self::assertSame(409, $status, $action);
            self::assertSame('return_items_not_verified', $data['error']);
        }

        [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/R-1/complete');
        self::assertSame(409, $status);
        self::assertSame('return_items_not_verified', $data['error']);

        $return = $this->reload('R-1');
        self::assertNull($return?->getReturnItems()->first()?->getDecision());
        self::assertSame('collected', $return?->getStatus());
    }

    public function testMatchingSerialNumbersUnlockTheInspection(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$withSerial, $withoutSerial] = $this->collectedReturn('R-1', ['SN-ABC-123', null]);

        [$status, $data] = $this->verify($admin, 'R-1', [
            ['id' => $withSerial, 'serialNumber' => ' sn-abc-123 '],
            ['id' => $withoutSerial, 'received' => true],
        ]);

        self::assertSame(200, $status);
        self::assertSame('collected', $data['productReturn']['status']);
        self::assertSame('Kofi Mensah', $data['productReturn']['itemsVerification']['verifiedByName']);
        self::assertSame((new DateTime())->format('Y-m-d'), substr((string) $data['productReturn']['itemsVerification']['verifiedAt'], 0, 10));
        self::assertNull($data['productReturn']['facilityCollection']);

        $items = [];
        foreach ($this->reload('R-1')?->getReturnItems() ?? [] as $returnItem) {
            $items[(int) $returnItem->getId()] = $returnItem->getItemControls();
        }
        self::assertSame(['item_match'], $items[$withSerial], 'the matched serial ticks "item match"');
        self::assertNotContains('item_match', $items[$withoutSerial] ?? [], 'an item without a serial number is left alone');

        [$status] = $this->request($admin, 'PATCH', '/api/product-returns/uid/R-1/item/' . $withSerial . '/condition', ['condition' => 'like_new', 'controls' => []]);
        self::assertSame(200, $status);
        [$status] = $this->request($admin, 'POST', '/api/product-returns/item/' . $withSerial . '/approve');
        self::assertSame(200, $status);
        self::assertTrue($this->reload('R-1')?->isItemsVerified());
    }

    public function testAWrongOrMissingCheckVerifiesNothing(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$first, $noSerial] = $this->collectedReturn('R-1', ['SN-1', null]);

        [$status, $data] = $this->verify($admin, 'R-1', [['id' => $first, 'serialNumber' => 'SN-2'], ['id' => $noSerial, 'received' => true]]);
        self::assertSame(400, $status);
        self::assertSame('serial_number_mismatch', $data['error']);

        [$status, $data] = $this->verify($admin, 'R-1', [['id' => $first, 'serialNumber' => 'SN-1']]);
        self::assertSame(400, $status);
        self::assertSame('return_items_check_required', $data['error']);

        [$status, $data] = $this->verify($admin, 'R-1', [['id' => $first, 'serialNumber' => 'SN-1'], ['id' => $noSerial]]);
        self::assertSame(400, $status);
        self::assertSame('item_not_received', $data['error']);

        self::assertFalse($this->reload('R-1')?->isItemsVerified());
    }

    public function testOnlyACollectedReturnCanBeCheckedAndOnlyOnce(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$item] = $this->collectedReturn('R-1', ['SN-1']);
        $this->setReturnStatus('R-1', ProductReturnStatusEnum::INITIATED);

        [$status, $data] = $this->verify($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);
        self::assertSame(409, $status);
        self::assertSame('return_not_collected', $data['error']);

        $this->setReturnStatus('R-1', ProductReturnStatusEnum::COLLECTED);
        [$status] = $this->verify($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);
        self::assertSame(200, $status);

        [$status, $data] = $this->verify($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);
        self::assertSame(409, $status);
        self::assertSame('return_items_already_verified', $data['error']);
    }

    public function testACollectionAtTheFacilityAlreadyChecksTheItems(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$item] = $this->collectedReturn('R-1', ['SN-1']);
        $this->setReturnStatus('R-1', ProductReturnStatusEnum::INITIATED);

        [$status, $data] = $this->request($admin, 'POST', '/api/product-returns/R-1/collect-at-facility', ['items' => [['id' => $item, 'serialNumber' => 'SN-1']]]);
        self::assertSame(200, $status);
        self::assertSame('Kofi Mensah', $data['productReturn']['itemsVerification']['verifiedByName']);
        self::assertSame(['item_match'], $data['productReturn']['returnItems'][0]['itemControls']);

        [$status] = $this->request($admin, 'POST', '/api/product-returns/item/' . $item . '/approve');
        self::assertSame(200, $status);
    }

    public function testOnlyAdmins(): void
    {
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        [$item] = $this->collectedReturn('R-1', ['SN-1']);

        [$status] = $this->verify($driver, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);

        self::assertSame(403, $status);
        self::assertFalse($this->reload('R-1')?->isItemsVerified());
    }
}
