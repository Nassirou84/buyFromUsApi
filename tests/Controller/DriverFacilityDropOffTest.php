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
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Service\FacilityDropOffService;
use App\Service\GcsUploaderService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function array_column;

final class DriverFacilityDropOffTest extends WebTestCase
{
    // A valid 1x1 PNG, so the image type check runs on real bytes.
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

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

        $gcs = $this->createStub(GcsUploaderService::class);
        $gcs->method('uploadReturnDropOffImage')->willReturn('https://cdn.test/p.jpg');
        static::getContainer()->set(GcsUploaderService::class, $gcs);
    }

    private function driver(string $email = 'driver@test.com'): User
    {
        $user = (new User())->setEmail($email)->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_USER', 'ROLE_DRIVER']);
        $this->em()->persist($user);

        return $user;
    }

    /**
     * A return pickup of one item by $driver; $completed and $denied say how the pickup ended,
     * $collectedAt when.
     */
    private function collectedItem(
        User $driver,
        bool $completed = true,
        bool $denied = false,
        ?DateTime $droppedOffAt = null,
        string $collectedAt = 'today 10:00',
    ): ProductReturnItem
    {
        $order = (new Order())->setUid('O-' . uniqid())->setStatus(OrderStatusEnum::DELIVERED->value)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Ama Koffi')->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)));
        $return = (new ProductReturn())->setUid('R-' . uniqid())->setReturnOrder($order)->setEmail('client@test.com')
            ->setRefundtype(ProductReturn::REFUND)->setStatus(ProductReturnStatusEnum::COLLECTED->value)->setCreatedAt(new DateTime());

        $uid = 'P-' . uniqid();
        $category = (new Category())->setTitle('Category ' . $uid);
        $product = (new Product())->setUid($uid)->setTitle('Blue Kettle')->setSeller('amazon')->setBrand('Brand')
            ->setUsdPrice(10.0)->setFullPrice(12.0)->setIsAvailable(true)->setProductCondition('new')
            ->setSlug('product-' . $uid)->setCategory($category);
        $orderItem = (new OrderItem())->setCurrentOrder($order)->setProduct($product)->setQuantity(2)->setUnitPrice(1000.0)
            ->setProductSerialNumber('SN-777');
        $item = (new ProductReturnItem())->setOrderItem($orderItem)->setQuantity(2)->setReason('rr.reason_defective');
        if (null !== $droppedOffAt) {
            $item->markDroppedOff('https://cdn.test/earlier.jpg', $droppedOffAt);
        }
        $return->addReturnItem($item);

        $pickup = (new AssignDelivery())->setDriver($driver)->setType(AssignDelivery::TYPE_RETURN_COLLECTION)
            ->setIsStarted(true)->setIsCompleted($completed)->setStartedAt(new DateTime($collectedAt))
            ->setCompletedAt($completed ? new DateTime($collectedAt) : null);
        if ($denied) {
            $pickup->setIsReturnDenied(true)->setDeniedReason('The serial number is different.');
        }
        $return->addAssignDelivery($pickup);

        foreach ([$order, $category, $product, $orderItem, $return, $item, $pickup] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return $item;
    }

    /** @return array{0: int, 1: mixed} */
    private function request(string $method, string $path, User $as, ?UploadedFile $photo = null): array
    {
        $this->em()->flush();
        $this->client->loginUser($as, 'api');
        $this->client->request($method, $path, [], null === $photo ? [] : ['photo' => $photo], ['HTTP_ACCEPT' => 'application/json']);

        return [
            $this->client->getResponse()->getStatusCode(),
            json_decode((string) $this->client->getResponse()->getContent(), true),
        ];
    }

    private function photo(string $contents, string $name = 'item.png', string $mime = 'image/png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'drop-off');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function png(): UploadedFile
    {
        return $this->photo((string) base64_decode(self::PNG, true));
    }

    // ---- GET facility-drop-off ----

    public function testListsOnlyTheItemsTheDriverCollectedToday(): void
    {
        $driver = $this->driver();
        $pending = $this->collectedItem($driver);
        $droppedToday = $this->collectedItem($driver, droppedOffAt: new DateTime('today 18:00'));
        // Collected on an earlier day: left out, whether or not it was dropped off.
        $this->collectedItem($driver, collectedAt: 'yesterday 10:00');
        $this->collectedItem($driver, droppedOffAt: new DateTime('yesterday 17:00'), collectedAt: 'yesterday 10:00');
        $this->collectedItem($driver, denied: true);
        $this->collectedItem($driver, completed: false);
        $this->collectedItem($this->driver('other@test.com'));

        [$status, $data] = $this->request('GET', '/api/driver/actions/facility-drop-off', $driver);

        self::assertSame(200, $status);
        self::assertEqualsCanonicalizing([$pending->getId(), $droppedToday->getId()], array_column($data['items'], 'id'));

        $item = $data['items'][array_search($pending->getId(), array_column($data['items'], 'id'), true)];
        self::assertSame(2, $item['quantity']);
        self::assertSame($pending->getProductReturn()?->getUid(), $item['returnUid']);
        self::assertSame('Ama Koffi', $item['customerName']);
        self::assertSame('Blue Kettle', $item['orderItem']['product']['title']);
        self::assertSame('SN-777', $item['orderItem']['productSerialNumber']);
        self::assertNull($item['dropOffPhoto']);
        self::assertNull($item['droppedOffAt']);
    }

    public function testHasNoFacilityAddressUntilOneIsConfigured(): void
    {
        [, $data] = $this->request('GET', '/api/driver/actions/facility-drop-off', $this->driver());
        self::assertNull($data['facilityAddress']);
    }

    public function testGivesTheConfiguredFacilityAddress(): void
    {
        static::getContainer()->set(FacilityDropOffService::class, new FacilityDropOffService(
            $this->em(),
            static::getContainer()->get(GcsUploaderService::class),
            '  5 Boulevard de la Paix, Abidjan ',
        ));

        [, $data] = $this->request('GET', '/api/driver/actions/facility-drop-off', $this->driver());
        self::assertSame('5 Boulevard de la Paix, Abidjan', $data['facilityAddress']);
    }

    // ---- POST facility-drop-off/{id} ----

    public function testRecordsThePhotoAndTimeOfTheDropOff(): void
    {
        $driver = $this->driver();
        $item = $this->collectedItem($driver);

        [$status, $data] = $this->request('POST', '/api/driver/actions/facility-drop-off/' . $item->getId(), $driver, $this->png());

        self::assertSame(200, $status);
        self::assertSame($item->getId(), $data['id']);
        self::assertSame('https://cdn.test/p.jpg', $data['dropOffPhoto']);
        self::assertNotNull($data['droppedOffAt']);

        $this->em()->clear();
        $saved = $this->em()->getRepository(ProductReturnItem::class)->find($item->getId());
        self::assertNotNull($saved);
        self::assertSame('https://cdn.test/p.jpg', $saved->getDropOffPhoto());
        self::assertNotNull($saved->getDroppedOffAt());
        // The return's status is left to the admin who checks the items.
        self::assertSame(ProductReturnStatusEnum::COLLECTED->value, $saved->getProductReturn()?->getStatus());
    }

    public function testDoesNotRecordTheSameItemTwice(): void
    {
        $driver = $this->driver();
        $item = $this->collectedItem($driver);
        $this->request('POST', '/api/driver/actions/facility-drop-off/' . $item->getId(), $driver, $this->png());

        [$status, $data] = $this->request('POST', '/api/driver/actions/facility-drop-off/' . $item->getId(), $driver, $this->png());

        self::assertSame(409, $status);
        self::assertSame('already_dropped_off', $data['error']);
    }

    public function testCannotDropOffAnItemFromAnotherDriversOrARefusedPickup(): void
    {
        $driver = $this->driver();
        $othersItem = $this->collectedItem($this->driver('other@test.com'));
        $refusedItem = $this->collectedItem($driver, denied: true);

        foreach ([$othersItem, $refusedItem] as $item) {
            [$status, $data] = $this->request('POST', '/api/driver/actions/facility-drop-off/' . $item->getId(), $driver, $this->png());
            self::assertSame(404, $status);
            self::assertSame('return_item_not_found', $data['error']);
        }
    }

    public function testNeedsAPhotoThatIsAnImage(): void
    {
        $driver = $this->driver();
        $item = $this->collectedItem($driver);
        $path = '/api/driver/actions/facility-drop-off/' . $item->getId();

        [$status, $data] = $this->request('POST', $path, $driver);
        self::assertSame(400, $status);
        self::assertSame('photo_required', $data['error']);

        [$status, $data] = $this->request('POST', $path, $driver, $this->photo('just some text', 'note.txt', 'text/plain'));
        self::assertSame(400, $status);
        self::assertSame('invalid_photo', $data['error']);
    }

    public function testCallsAPhotoTheServerRejectedForItsSizeInvalidRatherThanMissing(): void
    {
        $driver = $this->driver();
        $item = $this->collectedItem($driver);
        $path = tempnam(sys_get_temp_dir(), 'drop-off');
        $tooBig = new UploadedFile($path, 'IMG_0001.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        [$status, $data] = $this->request('POST', '/api/driver/actions/facility-drop-off/' . $item->getId(), $driver, $tooBig);

        self::assertSame(400, $status);
        self::assertSame('invalid_photo', $data['error']);
    }

    public function testAdminsSeeTheDropOffPhotoAndTimeOnTheReturn(): void
    {
        $driver = $this->driver();
        $item = $this->collectedItem($driver);
        $this->request('POST', '/api/driver/actions/facility-drop-off/' . $item->getId(), $driver, $this->png());
        $admin = (new User())->setEmail('admin@test.com')->setPassword('x')->setFirstName('a')->setLastName('b')->setRoles(['ROLE_ADMIN']);
        $this->em()->persist($admin);

        [$status, $data] = $this->request('GET', '/api/product-returns/uid/' . $item->getProductReturn()?->getUid(), $admin);

        self::assertSame(200, $status);
        self::assertSame('https://cdn.test/p.jpg', $data['returnItems'][0]['dropOffPhoto']);
        self::assertNotNull($data['returnItems'][0]['droppedOffAt']);
    }
}
