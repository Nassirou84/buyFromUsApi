<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Enumeration\ProductReturnDecisionEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Service\ProductReturnService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * ProductReturnService::batchAssignReturnCollection / sendBackReturnItem must schedule
 * the driver run the same way OrderService::batchAssignDelivery does, so the driver's
 * "today"/"upcoming" lists (AssignDeliveryRepository) can actually pick these runs up.
 */
final class ProductReturnServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ProductReturnService $service;
    private User $driver;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->service = static::getContainer()->get(ProductReturnService::class);

        $this->driver = (new User())->setEmail('driver@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em->persist($this->driver);
    }

    private function order(string $uid): Order
    {
        $order = (new Order())->setUid($uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setEmail('client@test.com')
            ->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $this->em->persist($order);

        return $order;
    }

    private function product(string $uid): Product
    {
        $category = (new Category())->setTitle('Category ' . $uid);
        $this->em->persist($category);
        $product = (new Product())->setUid($uid)->setTitle('Product ' . $uid)->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(12.0)->setIsAvailable(true)->setProductCondition('new')->setSlug('product-' . $uid)
            ->setCategory($category);
        $this->em->persist($product);

        return $product;
    }

    private function initiatedReturn(string $uid, Order $order): ProductReturn
    {
        $return = (new ProductReturn())->setUid($uid)->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $this->em->persist($return);

        return $return;
    }

    private function rejectedItem(ProductReturn $return, Order $order): ProductReturnItem
    {
        $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($this->product('P-' . uniqid()))->setQuantity(1)->setUnitPrice(1000);
        $this->em->persist($orderItem);
        $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(1)->setReason('rr.reason_defective')->setDecision(ProductReturnDecisionEnum::REJECTED->value);
        $return->addReturnItem($item);
        $this->em->persist($item);

        return $item;
    }

    public function testBatchAssignReturnCollectionSetsScheduledFor(): void
    {
        $order = $this->order('O-1');
        $this->initiatedReturn('R-1', $order);
        $this->em->flush();

        $scheduledFor = new DateTime('+2 days');
        $this->service->batchAssignReturnCollection([['uid' => 'R-1']], $this->driver, $scheduledFor);

        $this->em->clear();
        $reloaded = $this->em->getRepository(ProductReturn::class)->findOneBy(['uid' => 'R-1']);
        $assignment = $reloaded->getAssignDeliveries()->first();
        self::assertNotFalse($assignment);
        self::assertSame($scheduledFor->format('Y-m-d H:i:s'), $assignment->getScheduledFor()->format('Y-m-d H:i:s'));
    }

    public function testSendBackReturnItemSetsScheduledFor(): void
    {
        $order = $this->order('O-2');
        $return = $this->initiatedReturn('R-2', $order);
        $item = $this->rejectedItem($return, $order);
        $return->setStatus(ProductReturnStatusEnum::COLLECTED->value);
        $this->em->flush();

        $scheduledFor = new DateTime('+3 days');
        $assignment = $this->service->sendBackReturnItem($item, $this->driver, $scheduledFor);

        self::assertEquals($scheduledFor, $assignment->getScheduledFor());
    }
}
