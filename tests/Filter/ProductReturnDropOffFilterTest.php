<?php

declare(strict_types=1);

namespace App\Tests\Filter;

use App\Entity\Category;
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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use function array_column;
use function sort;

/**
 * `?dropOff=` on the admin returns list narrows it to the drop-off status the cards show:
 * every item dropped off at the facility, only some, or collected and still with the driver.
 */
final class ProductReturnDropOffFilterTest extends WebTestCase
{
    private KernelBrowser $client;

    private User $admin;

    private ?Category $category = null;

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

        $this->admin = (new User())->setEmail('admin@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_ADMIN']);
        $this->em()->persist($this->admin);
    }

    /**
     * A return in $status whose items are dropped off or not, one flag per item.
     *
     * @param list<bool> $droppedOff
     */
    private function returnWith(string $uid, string $status, array $droppedOff, bool $verified = false, bool $atFacility = false): void
    {
        $order = (new Order())->setUid('O-' . $uid)->setStatus(OrderStatusEnum::DELIVERED->value)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Ama Koffi')->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus($status)->setCreatedAt(new DateTime());
        if ($verified) {
            $return->markItemsVerified($this->admin, new DateTime());
        }
        if ($atFacility) {
            $return->markCollectedAtFacility($this->admin, new DateTime());
        }
        if (null === $this->category) {
            $this->category = (new Category())->setTitle('Category');
            $this->em()->persist($this->category);
        }
        $this->em()->persist($order);
        $this->em()->persist($return);

        foreach ($droppedOff as $i => $isDroppedOff) {
            $productUid = 'P-' . $uid . '-' . $i;
            $product = (new Product())->setUid($productUid)->setTitle('Kettle')->setSeller('amazon')->setBrand('Brand')
                ->setUsdPrice(10.0)->setFullPrice(12.0)->setIsAvailable(true)->setProductCondition('new')
                ->setSlug('product-' . $productUid)->setCategory($this->category);
            $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($product)->setQuantity(1)->setUnitPrice(1000.0);
            $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(1)->setReason('rr.reason_defective');
            if ($isDroppedOff) {
                $item->markDroppedOff('https://cdn.test/p.jpg', new DateTime());
            }
            $return->addReturnItem($item);
            foreach ([$product, $orderItem, $item] as $entity) {
                $this->em()->persist($entity);
            }
        }
    }

    private function seed(): void
    {
        $collected = ProductReturnStatusEnum::COLLECTED->value;
        $this->returnWith('R-all', $collected, [true, true]);
        $this->returnWith('R-partial', $collected, [true, false]);
        $this->returnWith('R-driver', $collected, [false]);
        $this->returnWith('R-checked', $collected, [false], verified: true);
        $this->returnWith('R-facility', $collected, [false], atFacility: true);
        $this->returnWith('R-initiated', ProductReturnStatusEnum::INITIATED->value, [false]);
    }

    /** @return list<string> */
    private function uids(string $query): array
    {
        $this->em()->flush();
        $this->client->loginUser($this->admin, 'api');
        $this->client->request('GET', '/api/product_returns' . $query, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $uids = array_column($data['member'] ?? $data, 'uid');
        sort($uids);

        return $uids;
    }

    public function testDroppedOffListsReturnsWithEveryItemAtTheFacility(): void
    {
        $this->seed();

        self::assertSame(['R-all'], $this->uids('?dropOff=dropped_off'));
    }

    public function testPartialListsReturnsWithOnlySomeItemsDroppedOff(): void
    {
        $this->seed();

        self::assertSame(['R-partial'], $this->uids('?dropOff=partial'));
    }

    public function testWithDriverListsCollectedReturnsNothingDroppedOffAndUnchecked(): void
    {
        $this->seed();

        self::assertSame(['R-driver'], $this->uids('?dropOff=with_driver'));
    }

    public function testWithoutTheFilterTheListIsWhole(): void
    {
        $this->seed();

        self::assertSame(['R-all', 'R-checked', 'R-driver', 'R-facility', 'R-initiated', 'R-partial'], $this->uids(''));
    }

    public function testAnUnknownValueIsRejected(): void
    {
        $this->em()->flush();
        $this->client->loginUser($this->admin, 'api');
        $this->client->request('GET', '/api/product_returns?dropOff=nonsense', [], [], ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    public function testCombinesWithTheStatusFilter(): void
    {
        $this->seed();

        self::assertSame([], $this->uids('?dropOff=with_driver&status=initiated'));
    }
}
