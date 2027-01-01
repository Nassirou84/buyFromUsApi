<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
use App\Entity\Category;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\Photo;
use App\Entity\Product;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\User;
use App\Enumeration\ProductReturnStatusEnum;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The three driver-scoped delivery lists: today, upcoming, completed.
 */
final class DriverAssignDeliveriesTest extends WebTestCase
{
    private \Symfony\Bundle\FrameworkBundle\KernelBrowser $client;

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

    private function driver(string $email = 'driver@test.com'): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em()->persist($user);

        return $user;
    }

    private function customer(): User
    {
        $user = (new User())->setEmail('customer@test.com')->setPassword('x')->setFirstName('a')->setLastName('b');
        $this->em()->persist($user);

        return $user;
    }

    private function driverRun(User $driver, ?string $scheduledFor, bool $completed, string $type = AssignDelivery::TYPE_DELIVERY): AssignDelivery
    {
        $run = (new AssignDelivery())->setDriver($driver)->setType($type)->setIsCompleted($completed)
            ->setScheduledFor(null === $scheduledFor ? null : new DateTime($scheduledFor))
            ->setCompletedAt($completed ? new DateTime() : null);
        $this->em()->persist($run);

        return $run;
    }

    private function order(string $uid): Order
    {
        $order = (new Order())->setUid($uid)->setStatus('delivered')->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setStreet('1 Rue du Test')
            ->setCity('Abidjan')->setState('Lagunes')->setAccessToken(bin2hex(random_bytes(8)));
        $this->em()->persist($order);

        return $order;
    }

    private function productWithCoverImage(string $title, string $uid, string $imageUrl): Product
    {
        $category = (new Category())->setTitle('Category ' . $uid);
        $this->em()->persist($category);
        $product = (new Product())->setUid($uid)->setTitle($title)->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(12.0)->setIsAvailable(true)->setProductCondition('new')
            ->setSlug('product-' . $uid)->setCategory($category);
        $photo = (new Photo())->setUrl($imageUrl)->setProduct($product);
        $product->addPhoto($photo);
        $this->em()->persist($product);
        $this->em()->persist($photo);

        return $product;
    }

    private function returnCollectionRun(User $driver, string $scheduledFor): AssignDelivery
    {
        $order = $this->order('O-' . uniqid());
        $product = $this->productWithCoverImage('Returned Widget', 'P-' . uniqid(), 'https://cdn.test/photo.jpg');
        $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($product)->setQuantity(1)->setUnitPrice(1000.0);
        $this->em()->persist($orderItem);

        $return = (new ProductReturn())->setUid('R-' . uniqid())->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::INITIATED->value);
        $returnItem = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(2)->setReason('rr.reason_defective');
        $return->addReturnItem($returnItem);
        $this->em()->persist($return);
        $this->em()->persist($returnItem);

        $run = (new AssignDelivery())->setDriver($driver)->setType(AssignDelivery::TYPE_RETURN_COLLECTION)
            ->setIsCompleted(false)->setScheduledFor(new DateTime($scheduledFor))->setProductReturn($return);
        $this->em()->persist($run);

        return $run;
    }

    /** @return array{0: int, 1: mixed} */
    private function request(string $path, ?User $as): array
    {
        if (null !== $as) {
            // loginUser() serializes the user by id, so it must already be flushed.
            $this->em()->flush();
            $this->client->loginUser($as, 'api');
        }
        $this->client->request('GET', $path, [], [], ['HTTP_ACCEPT' => 'application/json']);

        return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
    }

    public function testTodayRequiresDriverRole(): void
    {
        self::assertSame(401, $this->request('/api/driver/assign-deliveries/today', null)[0]);
        self::assertSame(403, $this->request('/api/driver/assign-deliveries/today', $this->customer())[0]);
    }

    public function testTodayIncludesAnyCompletionStateAndAllTypesScopedToTheCallingDriver(): void
    {
        $driver = $this->driver();
        $other = $this->driver('other@test.com');
        $pending = $this->driverRun($driver, 'today', completed: false);
        $done = $this->driverRun($driver, 'today', completed: true, type: AssignDelivery::TYPE_RETURN_COLLECTION);
        $this->driverRun($driver, '+1 day', completed: false); // not today
        $this->driverRun($other, 'today', completed: false); // other driver
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/today', $driver);

        self::assertSame(200, $status);
        self::assertEqualsCanonicalizing([$pending->getId(), $done->getId()], array_column($data, 'id'));
    }

    public function testUpcomingRequiresDriverRole(): void
    {
        self::assertSame(401, $this->request('/api/driver/assign-deliveries/upcoming', null)[0]);
        self::assertSame(403, $this->request('/api/driver/assign-deliveries/upcoming', $this->customer())[0]);
    }

    public function testUpcomingExcludesTodayCompletedUnscheduledAndOtherDriversOrderedSoonestFirst(): void
    {
        $driver = $this->driver();
        $other = $this->driver('other@test.com');
        $sooner = $this->driverRun($driver, '+1 day', completed: false);
        $later = $this->driverRun($driver, '+5 days', completed: false, type: AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM);
        $this->driverRun($driver, 'today', completed: false); // today, not upcoming
        $this->driverRun($driver, '+2 days', completed: true); // completed, not upcoming
        $this->driverRun($driver, null, completed: false); // unscheduled
        $this->driverRun($other, '+1 day', completed: false); // other driver
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/upcoming', $driver);

        self::assertSame(200, $status);
        self::assertSame([$sooner->getId(), $later->getId()], array_column($data, 'id'));
    }

    public function testCompletedRequiresDriverRole(): void
    {
        self::assertSame(401, $this->request('/api/driver/assign-deliveries/completed', null)[0]);
        self::assertSame(403, $this->request('/api/driver/assign-deliveries/completed', $this->customer())[0]);
    }

    public function testCompletedIsNewestFirstScopedToDriverAndExcludesOpenRunsAndToday(): void
    {
        $driver = $this->driver();
        $other = $this->driver('other@test.com');
        $older = $this->driverRun($driver, '-5 days', completed: true);
        $newer = $this->driverRun($driver, '-1 day', completed: true, type: AssignDelivery::TYPE_RETURN_COLLECTION);
        $completedToday = $this->driverRun($driver, 'today', completed: true); // completed, but today
        $this->driverRun($driver, '+1 day', completed: false); // not completed
        $this->driverRun($other, '-1 day', completed: true); // other driver
        $this->em()->flush();
        $older->setCompletedAt(new DateTime('-5 days'));
        $newer->setCompletedAt(new DateTime('-1 day'));
        $completedToday->setCompletedAt(new DateTime());
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/completed', $driver);

        self::assertSame(200, $status);
        self::assertSame([$newer->getId(), $older->getId()], array_column($data, 'id'));
    }

    public function testTodayIncludesTheReturnedItemsTitleQuantityAndImageForAReturnCollection(): void
    {
        $driver = $this->driver();
        $run = $this->returnCollectionRun($driver, 'today');
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/today', $driver);

        self::assertSame(200, $status);
        $item = $data[0]['productReturn']['returnItems'][0];
        self::assertSame($run->getId(), $data[0]['id']);
        self::assertSame(2, $item['quantity']);
        self::assertSame('Returned Widget', $item['orderItem']['product']['title']);
        self::assertSame('https://cdn.test/photo.jpg', $item['orderItem']['product']['coverImage']);
    }

    public function testTodayListsTheOrderedItemsOfADeliveryWithoutTheirPrices(): void
    {
        $driver = $this->driver();
        $order = $this->order('O-' . uniqid());
        $product = $this->productWithCoverImage('Blue Kettle', 'P-' . uniqid(), 'https://cdn.test/kettle.jpg');
        $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($product)->setQuantity(3)->setUnitPrice(1000.0)
            ->setProductSerialNumber('SN-777');
        $order->addProduct($orderItem);
        $this->em()->persist($orderItem);
        $this->driverRun($driver, 'today', completed: false)->setAssignOrder($order);
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/today', $driver);

        self::assertSame(200, $status);
        $item = $data[0]['assignOrder']['products'][0];
        self::assertSame(3, $item['quantity']);
        self::assertSame('SN-777', $item['productSerialNumber']);
        self::assertSame('Blue Kettle', $item['product']['title']);
        self::assertSame('https://cdn.test/kettle.jpg', $item['product']['coverImage']);
        self::assertArrayNotHasKey('unitPrice', $item);
    }

    public function testCompletedTellsTheDriverWhichReturnPickupsWereRefusedAndWhy(): void
    {
        $driver = $this->driver();
        $refused = $this->returnCollectionRun($driver, '-1 day')->setIsStarted(true)->setIsCompleted(true)
            ->setCompletedAt(new DateTime('-1 day'))->setIsReturnDenied(true)->setDeniedReason('Different product handed over.');
        $collected = $this->returnCollectionRun($driver, '-2 days')->setIsStarted(true)->setIsCompleted(true)
            ->setCompletedAt(new DateTime('-2 days'));
        $this->em()->flush();

        [$status, $data] = $this->request('/api/driver/assign-deliveries/completed', $driver);

        self::assertSame(200, $status);
        $byId = array_column($data, null, 'id');
        self::assertTrue($byId[$refused->getId()]['isReturnDenied']);
        self::assertFalse($byId[$collected->getId()]['isReturnDenied']);
        self::assertSame('Different product handed over.', $byId[$refused->getId()]['deniedReason']);
        self::assertNull($byId[$collected->getId()]['deniedReason'] ?? null);
    }
}
