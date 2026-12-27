<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\AssignDelivery;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Service\OrderService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * OrderService::completeDelivery(): the driver-facing "I handed the parcel over" action
 * for a plain AssignDelivery::TYPE_DELIVERY run.
 */
final class OrderServiceCompleteDeliveryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private OrderService $service;
    private User $driver;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($this->em);
        $tool->dropDatabase();
        $tool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->service = static::getContainer()->get(OrderService::class);

        $this->driver = (new User())->setEmail('driver@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em->persist($this->driver);
    }

    private function order(string $status = OrderStatusEnum::OUT_FOR_DELIVERY->value): Order
    {
        $order = (new Order())->setUid('O-' . uniqid())->setStatus($status)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setStreet('1 Rue du Test')
            ->setCity('Abidjan')->setState('Lagunes')->setAccessToken(bin2hex(random_bytes(8)));
        $this->em->persist($order);

        return $order;
    }

    private function assignDelivery(
        Order $order,
        string $type = AssignDelivery::TYPE_DELIVERY,
        bool $started = true,
        bool $completed = false,
        ?string $pin = '123456',
    ): AssignDelivery {
        $assignDelivery = (new AssignDelivery())->setDriver($this->driver)->setType($type)->setAssignOrder($order)
            ->setIsStarted($started)->setIsCompleted($completed)->setDeliveryPin($pin)
            ->setStartedAt($started ? new DateTime() : null);
        $this->em->persist($assignDelivery);
        $this->em->flush();

        return $assignDelivery;
    }

    public function testCompletesTheDeliveryAndMarksTheOrderDelivered(): void
    {
        $order = $this->order();
        $assignDelivery = $this->assignDelivery($order);

        $result = $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'Customer',
        ]);

        self::assertTrue($result->isCompleted());
        self::assertNotNull($result->getCompletedAt());
        self::assertSame('Jane Doe', $result->getSignedName());
        self::assertSame(AssignDelivery::COLLECTED_BY_SELF, $result->getCollectedBy());
        self::assertSame(OrderStatusEnum::DELIVERED->value, $order->getStatus());
        self::assertNotNull($order->getDeliveredAt());
    }

    #[DataProvider('collectedByAliasProvider')]
    public function testNormalizesEveryCollectedByAlias(string $input, string $expected): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $result = $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => $input,
        ]);

        self::assertSame($expected, $result->getCollectedBy());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function collectedByAliasProvider(): iterable
    {
        yield 'Customer' => ['Customer', AssignDelivery::COLLECTED_BY_SELF];
        yield 'self' => ['self', AssignDelivery::COLLECTED_BY_SELF];
        yield 'mixed case with spaces' => [' SeLf ', AssignDelivery::COLLECTED_BY_SELF];
        yield 'someone else' => ['someone else', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
        yield 'someoneelse' => ['someoneelse', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
        yield 'someone_else' => ['someone_else', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
        yield 'other (driver app)' => ['other', AssignDelivery::COLLECTED_BY_SOMEONE_ELSE];
    }

    public function testRejectsAnInvalidCollectedByValue(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'the dog',
        ]);
    }

    public function testRejectsAnOrderUidThatDoesNotMatchTheOrder(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('order_uid_mismatch');
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => 'O-not-this-one',
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsAWrongDeliveryPin(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => 'wrong',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsAMissingSignedName(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsADeliveryThatWasNeverStarted(): void
    {
        $assignDelivery = $this->assignDelivery($this->order(), started: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('delivery_not_started');
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsADeliveryThatIsAlreadyCompleted(): void
    {
        $assignDelivery = $this->assignDelivery($this->order(), completed: true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('delivery_already_completed');
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    private function productReturn(string $status = ProductReturnStatusEnum::INITIATED->value): ProductReturn
    {
        $return = (new ProductReturn())->setUid('R-' . uniqid())->setReturnOrder($this->order(OrderStatusEnum::DELIVERED->value))
            ->setEmail('client@test.com')->setRefundtype(ProductReturn::REFUND)->setStatus($status)->setCreatedAt(new DateTime());
        $this->em->persist($return);

        return $return;
    }

    private function returnRun(ProductReturn $return, string $type): AssignDelivery
    {
        $assignDelivery = (new AssignDelivery())->setDriver($this->driver)->setType($type)
            ->setIsStarted(true)->setIsCompleted(false)->setDeliveryPin('123456')->setStartedAt(new DateTime());
        $return->addAssignDelivery($assignDelivery);
        $this->em->persist($assignDelivery);
        $this->em->flush();

        return $assignDelivery;
    }

    public function testCompletesAReturnPickupAndMarksTheReturnCollected(): void
    {
        $return = $this->productReturn();
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $result = $this->service->completeDelivery($assignDelivery, [
            'returnUid' => strtolower((string) $return->getUid()),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'customer',
        ]);

        self::assertTrue($result->isCompleted());
        self::assertSame('Jane Doe', $result->getSignedName());
        self::assertSame(ProductReturnStatusEnum::COLLECTED->value, $return->getStatus());
        self::assertSame(OrderStatusEnum::DELIVERED->value, $return->getReturnOrder()?->getStatus(), 'The original order is left as it was.');
    }

    public function testCompletesARedeliveryWithoutChangingTheReturnStatus(): void
    {
        $return = $this->productReturn(ProductReturnStatusEnum::COLLECTED->value);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM);

        $result = $this->service->completeDelivery($assignDelivery, [
            'returnUid' => $return->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'other',
        ]);

        self::assertTrue($result->isCompleted());
        self::assertSame(AssignDelivery::COLLECTED_BY_SOMEONE_ELSE, $result->getCollectedBy());
        self::assertSame(ProductReturnStatusEnum::COLLECTED->value, $return->getStatus());
    }

    public function testRejectsAReturnRunWhenTheReturnUidDoesNotMatch(): void
    {
        $return = $this->productReturn();
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('return_uid_mismatch');
        // The original order number is not the return number.
        $this->service->completeDelivery($assignDelivery, [
            'returnUid' => $return->getReturnOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    public function testRejectsAReturnPickupWhoseReturnWasAlreadyCollected(): void
    {
        $return = $this->productReturn(ProductReturnStatusEnum::COLLECTED->value);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('return_cannot_be_marked_collected');
        $this->service->completeDelivery($assignDelivery, [
            'returnUid' => $return->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }

    private function returnItem(ProductReturn $return, int $quantity = 1, ?string $serial = null): ProductReturnItem
    {
        $uid = 'P-' . uniqid();
        $category = (new Category())->setTitle('Category ' . $uid);
        $product = (new Product())->setUid($uid)->setTitle('Returned Widget')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(12.0)->setIsAvailable(true)->setProductCondition('new')
            ->setSlug('product-' . $uid)->setCategory($category);
        $this->em->persist($category);
        $this->em->persist($product);
        $orderItem = (new OrderItem())->setCurrentOrder($return->getReturnOrder())->setProduct($product)->setQuantity($quantity)->setUnitPrice(1000.0)
            ->setProductSerialNumber($serial);
        $this->em->persist($orderItem);
        $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity($quantity)->setReason('rr.reason_defective');
        $return->addReturnItem($item);
        $this->em->persist($item);

        return $item;
    }

    /** @return array<string, mixed> every point verified, as for a normal collection */
    private static function verified(ProductReturnItem $item, array $overrides = []): array
    {
        return [
            'id' => $item->getId(),
            'quantityVerified' => true,
            'serialVerified' => null !== $item->getOrderItem()?->getProductSerialNumber() ? true : null,
            'reasonVerified' => true,
            'packaging' => 'intact',
            'condition' => 'as_expected',
            ...$overrides,
        ];
    }

    /**
     * @param list<array<string, mixed>> $itemChecks
     * @param array<string, mixed>       $extra
     */
    private function completeReturnPickup(AssignDelivery $assignDelivery, ProductReturn $return, array $itemChecks, array $extra = []): AssignDelivery
    {
        return $this->service->completeDelivery($assignDelivery, [
            'returnUid' => $return->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'customer',
            'itemChecks' => $itemChecks,
            ...$extra,
        ]);
    }

    /** @param list<array<string, mixed>> $itemChecks */
    private function refuseReturnPickup(AssignDelivery $assignDelivery, ProductReturn $return, array $itemChecks, mixed $reason = 'The serial number on the box is different.'): AssignDelivery
    {
        // No PIN, signed name or collector: nothing is handed over.
        return $this->service->completeDelivery($assignDelivery, [
            'returnUid' => $return->getUid(),
            'denied' => true,
            'deniedReason' => $reason,
            'itemChecks' => $itemChecks,
        ]);
    }

    public function testAReturnPickupStoresTheDriverChecksOnTheAssignDeliveryNotOnTheItems(): void
    {
        $return = $this->productReturn();
        $first = $this->returnItem($return, 1, 'SN-1');
        $second = $this->returnItem($return, 2);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->completeReturnPickup($assignDelivery, $return, [
            self::verified($first),
            self::verified($second, ['packaging' => 'damaged', 'condition' => 'damaged']),
        ]);

        $checks = $assignDelivery->getCollectionChecks();
        self::assertNotNull($checks);
        self::assertCount(2, $checks);
        self::assertSame(
            ['returnItemId' => $first->getId(), 'quantityVerified' => true, 'serialVerified' => true, 'reasonVerified' => true, 'packaging' => 'intact', 'condition' => 'as_expected'],
            $checks[0],
        );
        self::assertSame(
            ['returnItemId' => $second->getId(), 'quantityVerified' => true, 'serialVerified' => null, 'reasonVerified' => true, 'packaging' => 'damaged', 'condition' => 'damaged'],
            $checks[1],
        );
        self::assertNull($first->getItemCondition(), 'The admin inspection fields are left alone.');
        self::assertNull($first->getItemControls());
        self::assertSame(ProductReturnStatusEnum::COLLECTED->value, $return->getStatus(), 'A damaged answer does not block the pickup.');
        self::assertNotTrue($return->isDeniedCollection());
        self::assertNotTrue($assignDelivery->isReturnDenied());
    }

    public function testAReturnPickupRequiresACheckForEveryItem(): void
    {
        $return = $this->productReturn();
        $first = $this->returnItem($return);
        $this->returnItem($return);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        try {
            $this->completeReturnPickup($assignDelivery, $return, [self::verified($first)]);
            self::fail('Expected return_items_check_required');
        } catch (InvalidArgumentException $e) {
            self::assertSame('return_items_check_required', $e->getMessage());
        }
        self::assertFalse((bool) $assignDelivery->isCompleted());
        self::assertSame(ProductReturnStatusEnum::INITIATED->value, $return->getStatus());
        self::assertNull($assignDelivery->getCollectionChecks());
    }

    public function testAReturnPickupRejectsAnItemThatIsNotPartOfTheReturn(): void
    {
        $return = $this->productReturn();
        $item = $this->returnItem($return);
        $otherItem = $this->returnItem($this->productReturn());
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('return_items_check_required');
        $this->completeReturnPickup($assignDelivery, $return, [self::verified($item), self::verified($otherItem)]);
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('unverifiedCollectionProvider')]
    public function testCollectingAReturnRequiresEveryPointVerified(array $overrides): void
    {
        $return = $this->productReturn();
        $item = $this->returnItem($return, 1, 'SN-1');
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('return_items_not_verified');
        $this->completeReturnPickup($assignDelivery, $return, [self::verified($item, $overrides)]);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function unverifiedCollectionProvider(): iterable
    {
        yield 'quantity not verified' => [['quantityVerified' => false]];
        yield 'serial not verified' => [['serialVerified' => false]];
        yield 'reason not verified' => [['reasonVerified' => false]];
        yield 'packaging not answered' => [['packaging' => null]];
        yield 'condition not answered' => [['condition' => null]];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidItemCheckProvider')]
    public function testAReturnPickupRejectsAMalformedCheck(array $overrides): void
    {
        $return = $this->productReturn();
        $item = $this->returnItem($return);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_return_item_check');
        $this->completeReturnPickup($assignDelivery, $return, [self::verified($item, $overrides)]);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function invalidItemCheckProvider(): iterable
    {
        yield 'unknown packaging' => [['packaging' => 'torn']];
        yield 'unknown condition' => [['condition' => 'grade_a']];
        yield 'quantity is not a boolean' => [['quantityVerified' => 'yes']];
        yield 'serial answered for an item without one' => [['serialVerified' => true]];
    }

    public function testARefusedPickupCompletesTheRunAndDocumentsWhy(): void
    {
        $return = $this->productReturn();
        $item = $this->returnItem($return, 1, 'SN-1');
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->refuseReturnPickup($assignDelivery, $return, [
            self::verified($item, ['serialVerified' => false, 'packaging' => 'damaged', 'condition' => null]),
        ], '  The serial number on the box is different.  ');

        self::assertTrue($assignDelivery->isCompleted());
        self::assertNotNull($assignDelivery->getCompletedAt());
        self::assertTrue($assignDelivery->isReturnDenied());
        self::assertSame('The serial number on the box is different.', $assignDelivery->getDeniedReason());
        self::assertNull($assignDelivery->getSignedName());
        self::assertNull($assignDelivery->getCollectedBy());
        self::assertSame(
            [['returnItemId' => $item->getId(), 'quantityVerified' => true, 'serialVerified' => false, 'reasonVerified' => true, 'packaging' => 'damaged', 'condition' => null]],
            $assignDelivery->getCollectionChecks(),
        );
        self::assertTrue($return->isDeniedCollection());
        self::assertSame(ProductReturnStatusEnum::INITIATED->value, $return->getStatus(), 'The return stays open for a new pickup.');
    }

    #[DataProvider('missingDenialReasonProvider')]
    public function testARefusedPickupNeedsAReasonOfAtLeastTenCharacters(mixed $reason): void
    {
        $return = $this->productReturn();
        $item = $this->returnItem($return);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        try {
            $this->refuseReturnPickup($assignDelivery, $return, [self::verified($item)], $reason);
            self::fail('Expected denied_reason_is_required');
        } catch (InvalidArgumentException $e) {
            self::assertSame('denied_reason_is_required', $e->getMessage());
        }
        self::assertFalse((bool) $assignDelivery->isCompleted());
        self::assertNotTrue($return->isDeniedCollection());
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function missingDenialReasonProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'too short once trimmed' => ['   no     '];
    }

    public function testARefusedPickupStillChecksTheReturnNumber(): void
    {
        $return = $this->productReturn();
        $item = $this->returnItem($return);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_RETURN_COLLECTION);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('return_uid_mismatch');
        $this->service->completeDelivery($assignDelivery, [
            'returnUid' => 'R-not-this-one',
            'denied' => true,
            'deniedReason' => 'The customer was not there.',
            'itemChecks' => [self::verified($item)],
        ]);
    }

    public function testOnlyAReturnPickupCanBeRefused(): void
    {
        $assignDelivery = $this->assignDelivery($this->order());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('collection_denial_not_allowed');
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'denied' => true,
            'deniedReason' => 'The customer refused the parcel.',
        ]);
    }

    public function testARedeliveryNeedsNoItemChecks(): void
    {
        $return = $this->productReturn(ProductReturnStatusEnum::COLLECTED->value);
        $this->returnItem($return);
        $assignDelivery = $this->returnRun($return, AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM);

        $result = $this->completeReturnPickup($assignDelivery, $return, []);

        self::assertTrue($result->isCompleted());
        self::assertNull($result->getCollectionChecks());
    }

    public function testRejectsWhenTheOrderCannotTransitionToDelivered(): void
    {
        // Workflow guard: an order that never reached out_for_delivery cannot be delivered.
        $assignDelivery = $this->assignDelivery($this->order(OrderStatusEnum::PROCESSED->value));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('order_cannot_be_marked_delivered');
        $this->service->completeDelivery($assignDelivery, [
            'orderUid' => $assignDelivery->getAssignOrder()?->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);
    }
}
