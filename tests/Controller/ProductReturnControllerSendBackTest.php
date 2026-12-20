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
 * POST /api/product-returns/item/{itemId}/send-back: scheduling must match
 * batch-assign-delivery's delivery_date handling, so the driver's "today"/"upcoming"
 * lists (AssignDeliveryRepository) can actually pick these runs up.
 */
final class ProductReturnControllerSendBackTest extends WebTestCase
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

    private function admin(): User
    {
        $user = (new User())->setEmail('admin@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_ADMIN']);
        $this->em()->persist($user);

        return $user;
    }

    private function driver(): User
    {
        $user = (new User())->setEmail('driver@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em()->persist($user);

        return $user;
    }

    private function rejectedCollectedItem(): ProductReturnItem
    {
        $order = (new Order())->setUid('O-1')->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $this->em()->persist($order);

        $return = (new ProductReturn())->setUid('R-1')->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::COLLECTED->value)->setCreatedAt(new DateTime());
        $this->em()->persist($return);

        $category = (new Category())->setTitle('Category');
        $this->em()->persist($category);
        $product = (new Product())->setUid('P-1')->setTitle('Product')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(12.0)->setIsAvailable(true)->setProductCondition('new')->setSlug('product-1')
            ->setCategory($category);
        $this->em()->persist($product);

        $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($product)->setQuantity(1)->setUnitPrice(1000);
        $this->em()->persist($orderItem);

        $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(1)->setReason('rr.reason_defective')->setDecision(ProductReturnDecisionEnum::REJECTED->value);
        $return->addReturnItem($item);
        $this->em()->persist($item);

        return $item;
    }

    /** @return array{0: int, 1: mixed} */
    private function post(User $as, int $itemId, array $body): array
    {
        $this->client->loginUser($as, 'api');
        $this->client->request('POST', "/api/product-returns/item/{$itemId}/send-back", [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testRequiresRedeliveryDate(): void
    {
        $item = $this->rejectedCollectedItem();
        $driver = $this->driver();
        $admin = $this->admin();
        $this->em()->flush();

        [$status, $data] = $this->post($admin, $item->getId(), ['driver_id' => $driver->getId()]);

        self::assertSame(400, $status);
        self::assertSame('redelivery_date_is_required', $data['error']);
    }

    public function testRejectsInvalidRedeliveryDate(): void
    {
        $item = $this->rejectedCollectedItem();
        $driver = $this->driver();
        $admin = $this->admin();
        $this->em()->flush();

        [$status, $data] = $this->post($admin, $item->getId(), ['driver_id' => $driver->getId(), 'redelivery_date' => 'not-a-date']);

        self::assertSame(400, $status);
        self::assertSame('invalid_redelivery_date', $data['error']);
    }

    public function testSchedulesTheRedeliveryRun(): void
    {
        $item = $this->rejectedCollectedItem();
        $driver = $this->driver();
        $admin = $this->admin();
        $this->em()->flush();

        [$status, $data] = $this->post($admin, $item->getId(), ['driver_id' => $driver->getId(), 'redelivery_date' => '2027-02-10']);

        self::assertSame(200, $status);
        self::assertTrue($data['success']);

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(ProductReturnItem::class)->find($item->getId());
        $assignment = $reloaded->getAssignDeliveries()->first();
        self::assertNotFalse($assignment);
        self::assertSame('2027-02-10', $assignment->getScheduledFor()->format('Y-m-d'));
    }
}
