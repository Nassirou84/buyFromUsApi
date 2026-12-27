<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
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
 * POST /api/product-returns/{uid}/collect-at-facility: the customer brought the parcel in. Each item's
 * serial number must match the one recorded on the order (or the item be confirmed when it has none)
 * before the return is marked collected.
 */
final class ProductReturnCollectAtFacilityTest extends WebTestCase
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
     * An initiated return with one line per given serial number (null: the item has none).
     *
     * @param list<?string> $serials
     *
     * @return list<int> the return item ids, in order
     */
    private function initiatedReturn(string $uid, array $serials): array
    {
        $em = $this->em();
        $order = (new Order())->setUid('O-' . $uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $em->persist($order);
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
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
    private function collect(User $as, string $uid, array $items): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request('POST', '/api/product-returns/' . $uid . '/collect-at-facility', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['items' => $items]));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    private function returnStatus(string $uid): string
    {
        $this->em()->clear();

        return (string) $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => $uid])?->getStatus();
    }

    public function testMatchingSerialNumbersMarkTheReturnCollected(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$withSerial, $withoutSerial] = $this->initiatedReturn('R-1', ['SN-ABC-123', null]);

        [$status, $data] = $this->collect($admin, 'R-1', [
            ['id' => $withSerial, 'serialNumber' => '  sn-abc-123 '],
            ['id' => $withoutSerial, 'received' => true],
        ]);

        self::assertSame(200, $status);
        self::assertSame('collected', $data['productReturn']['status']);
        self::assertSame('Kofi Mensah', $data['productReturn']['facilityCollection']['collectedByName']);
        self::assertSame((new DateTime())->format('Y-m-d'), substr((string) $data['productReturn']['facilityCollection']['collectedAt'], 0, 10));
        self::assertSame('collected', $this->returnStatus('R-1'));
        $return = $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1']);
        self::assertSame('admin@test.com', $return?->getCollectedAtFacilityBy()?->getEmail());
    }

    public function testAWrongSerialNumberCollectsNothing(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$first, $second] = $this->initiatedReturn('R-1', ['SN-1', 'SN-2']);

        [$status, $data] = $this->collect($admin, 'R-1', [
            ['id' => $first, 'serialNumber' => 'SN-1'],
            ['id' => $second, 'serialNumber' => 'SN-3'],
        ]);

        self::assertSame(400, $status);
        self::assertSame('serial_number_mismatch', $data['error']);
        self::assertSame('initiated', $this->returnStatus('R-1'));
        self::assertNull($this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1'])?->getCollectedAtFacilityAt());
    }

    public function testEveryItemMustBeAccountedFor(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$first, $noSerial] = $this->initiatedReturn('R-1', ['SN-1', null]);

        [$status, $data] = $this->collect($admin, 'R-1', [['id' => $first, 'serialNumber' => 'SN-1']]);
        self::assertSame(400, $status);
        self::assertSame('return_items_check_required', $data['error']);

        [$status, $data] = $this->collect($admin, 'R-1', [['id' => $first, 'serialNumber' => 'SN-1'], ['id' => $noSerial]]);
        self::assertSame(400, $status);
        self::assertSame('item_not_received', $data['error']);
        self::assertSame('initiated', $this->returnStatus('R-1'));
    }

    public function testCollectingCancelsTheOpenDriverPickupButKeepsRefusedOnes(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        [$item] = $this->initiatedReturn('R-1', ['SN-1']);
        $return = $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1']);
        // An earlier pickup the customer refused, then a new one the driver has started.
        $refused = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver)
            ->setIsStarted(true)->setIsCompleted(true)->setIsReturnDenied(true)->setDeniedReason('Customer not home');
        $pending = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver)
            ->setIsStarted(true)->setIsCompleted(false);
        $return->addAssignDelivery($refused);
        $return->addAssignDelivery($pending);
        $this->em()->persist($refused);
        $this->em()->persist($pending);
        $this->em()->flush();
        $refusedId = $refused->getId();
        $pendingId = $pending->getId();

        [$status, $data] = $this->collect($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);

        self::assertSame(200, $status);
        self::assertSame('collected', $data['productReturn']['status']);
        self::assertSame('collected', $this->returnStatus('R-1'));
        $assignments = $this->em()->getRepository(AssignDelivery::class);
        self::assertNull($assignments->find($pendingId), 'the open pickup is removed from the driver run');
        self::assertNotNull($assignments->find($refusedId), 'the refused pickup stays as the driver report');
        self::assertFalse($this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1'])?->hasPendingPickup());
    }

    public function testAFailedCheckKeepsTheDriverPickup(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        [$item] = $this->initiatedReturn('R-1', ['SN-1']);
        $return = $this->em()->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1']);
        $pending = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setDriver($driver)->setIsCompleted(false);
        $return->addAssignDelivery($pending);
        $this->em()->persist($pending);
        $this->em()->flush();
        $pendingId = $pending->getId();

        [$status] = $this->collect($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-2']]);

        self::assertSame(400, $status);
        $this->em()->clear();
        self::assertNotNull($this->em()->getRepository(AssignDelivery::class)->find($pendingId));
    }

    public function testAnAlreadyCollectedReturnCannotBeCollectedAgain(): void
    {
        $admin = $this->user('admin@test.com', ['ROLE_ADMIN']);
        [$item] = $this->initiatedReturn('R-1', ['SN-1']);
        $this->collect($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);

        [$status, $data] = $this->collect($admin, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);

        self::assertSame(409, $status);
        self::assertSame('return_cannot_be_marked_collected', $data['error']);
    }

    public function testOnlyAdmins(): void
    {
        $driver = $this->user('driver@test.com', ['ROLE_USER', 'ROLE_DRIVER']);
        [$item] = $this->initiatedReturn('R-1', ['SN-1']);

        [$status] = $this->collect($driver, 'R-1', [['id' => $item, 'serialNumber' => 'SN-1']]);

        self::assertSame(403, $status);
        self::assertSame('initiated', $this->returnStatus('R-1'));
    }
}
