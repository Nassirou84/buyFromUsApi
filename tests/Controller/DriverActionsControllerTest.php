<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\ProductReturn;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Enumeration\ProductReturnStatusEnum;
use App\Service\GooglePlacesApiService;
use App\Service\GoogleRoutesApiService;
use App\Service\SecretManagerService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

use function count;

/**
 * POST /api/driver/actions/{start-batch,start-delivery/{id},complete-delivery/{id}}.
 * Google is never called: GoogleRoutesApiService (final, so it can't be mocked) is replaced
 * in the container with a real instance built from a MockHttpClient and a faked secret.
 */
final class DriverActionsControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    /**
     * The default leg every test gets unless it calls queueGoogleRoutesResponses(); mutated
     * directly (not re-registered) so the container's GoogleRoutesApiService -- set only once
     * per test, since the test container forbids replacing a service twice -- can be steered
     * from inside a test body too.
     *
     * @var list<JsonMockResponse>
     */
    private array $googleRoutesResponseQueue = [];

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

        // A single-leg route is enough for most tests; testStartBatch... queues more canned
        // legs when it orders several stops at once.
        $this->queueGoogleRoutesResponses(self::routesResponse(600, 5000));
        $this->registerFakeGoogleRoutes();
    }

    private function queueGoogleRoutesResponses(JsonMockResponse ...$responses): void
    {
        $this->googleRoutesResponseQueue = $responses;
    }

    private function registerFakeGoogleRoutes(): void
    {
        $httpClient = new MockHttpClient(fn (): JsonMockResponse => array_shift($this->googleRoutesResponseQueue) ?? self::routesResponse(600, 5000));

        $secrets = $this->createStub(SecretManagerService::class);
        $secrets->method('getSecret')->willReturn('fake-google-api-key');

        static::getContainer()->set(
            GoogleRoutesApiService::class,
            new GoogleRoutesApiService($secrets, new GooglePlacesApiService($secrets, $httpClient), $httpClient),
        );
    }

    private static function routesResponse(int ...$legSecondsAndMeters): JsonMockResponse
    {
        $legs = [];
        for ($i = 0; $i < count($legSecondsAndMeters); $i += 2) {
            $legs[] = ['duration' => $legSecondsAndMeters[$i] . 's', 'distanceMeters' => $legSecondsAndMeters[$i + 1]];
        }

        return new JsonMockResponse(['routes' => [['legs' => $legs]]]);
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

    private function order(string $status = OrderStatusEnum::OUT_FOR_DELIVERY->value, string $lat = '5.3', string $lng = '-4.0'): Order
    {
        $order = (new Order())->setUid('O-' . uniqid())->setStatus($status)->setIsPaidSuccessfully(true)
            ->setOrderPrice(1000.0)->setFullName('Client')->setStreet('1 Rue du Test')->setCity('Abidjan')->setState('Lagunes')
            ->setAccessToken(bin2hex(random_bytes(8)))->setLat($lat)->setLng($lng);
        $this->em()->persist($order);

        return $order;
    }

    private function assignDelivery(
        User $driver,
        Order $order,
        ?string $scheduledFor = 'today',
        bool $started = false,
        bool $completed = false,
        ?string $pin = '123456',
    ): AssignDelivery {
        $assignDelivery = (new AssignDelivery())->setDriver($driver)->setType(AssignDelivery::TYPE_DELIVERY)->setAssignOrder($order)
            ->setScheduledFor(null === $scheduledFor ? null : new DateTime($scheduledFor))
            ->setIsStarted($started)->setIsCompleted($completed)->setDeliveryPin($pin)
            ->setStartedAt($started ? new DateTime() : null);
        $this->em()->persist($assignDelivery);
        $this->em()->flush();

        return $assignDelivery;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: mixed}
     */
    private function post(string $path, ?User $as, array $body = []): array
    {
        $this->em()->flush();
        if (null !== $as) {
            // loginUser() serializes the user by id, so it must already be flushed.
            $this->client->loginUser($as, 'api');
        }

        $this->client->request('POST', $path, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode($body));

        return [
            $this->client->getResponse()->getStatusCode(),
            json_decode((string) $this->client->getResponse()->getContent(), true),
        ];
    }

    // ---- start-batch ----

    public function testStartBatchRequiresDriverRole(): void
    {
        self::assertSame(401, $this->post('/api/driver/actions/start-batch', null)[0]);
        self::assertSame(403, $this->post('/api/driver/actions/start-batch', $this->customer())[0]);
    }

    public function testStartBatchRequiresLatAndLng(): void
    {
        [$status] = $this->post('/api/driver/actions/start-batch', $this->driver());

        self::assertSame(400, $status);
    }

    public function testStartBatchOrdersTodaysDeliveriesAndPersistsTheItinerary(): void
    {
        $driver = $this->driver();
        // "far" is farther from the driver's position than "near": near must be visited first.
        $far = $this->assignDelivery($driver, $this->order(lat: '6.0', lng: '-4.0'));
        $near = $this->assignDelivery($driver, $this->order(lat: '5.31', lng: '-4.0'));
        $this->queueGoogleRoutesResponses(self::routesResponse(300, 2000, 600, 5000));

        [$status, $data] = $this->post('/api/driver/actions/start-batch', $driver, ['lat' => 5.3, 'lng' => -4.0]);

        self::assertSame(200, $status);
        self::assertNotEmpty($data['itinaryId']);
        self::assertSame([$near->getId(), $far->getId()], array_column($data['stops'], 'id'));

        $this->em()->clear();
        $persistedNear = $this->em()->getRepository(AssignDelivery::class)->find($near->getId());
        $persistedFar = $this->em()->getRepository(AssignDelivery::class)->find($far->getId());

        self::assertSame($data['itinaryId'], $persistedNear->getItinaryId());
        self::assertSame($data['itinaryId'], $persistedFar->getItinaryId());
        self::assertSame(1, $persistedNear->getDeliveryOrder());
        self::assertSame(2, $persistedFar->getDeliveryOrder());
        self::assertNotNull($persistedNear->getEstimatedArrivalTime());
        self::assertNotNull($persistedFar->getEstimatedArrivalTime());
    }

    // ---- start-delivery/{id} ----

    public function testStartDeliveryRequiresDriverRole(): void
    {
        $assignDelivery = $this->assignDelivery($this->driver(), $this->order());

        self::assertSame(401, $this->post('/api/driver/actions/start-delivery/' . $assignDelivery->getId(), null)[0]);
        self::assertSame(403, $this->post('/api/driver/actions/start-delivery/' . $assignDelivery->getId(), $this->customer())[0]);
    }

    public function testStartDeliveryReturns404ForAMissingOrOtherDriversDelivery(): void
    {
        $owner = $this->driver();
        $other = $this->driver('other-driver@test.com');
        $assignDelivery = $this->assignDelivery($owner, $this->order());

        self::assertSame(404, $this->post('/api/driver/actions/start-delivery/' . $assignDelivery->getId(), $other, ['lat' => 5.3, 'lng' => -4.0])[0]);
        self::assertSame(404, $this->post('/api/driver/actions/start-delivery/999999', $owner, ['lat' => 5.3, 'lng' => -4.0])[0]);
    }

    public function testStartDeliveryRequiresLatAndLng(): void
    {
        $driver = $this->driver();
        $assignDelivery = $this->assignDelivery($driver, $this->order());

        self::assertSame(400, $this->post('/api/driver/actions/start-delivery/' . $assignDelivery->getId(), $driver)[0]);
    }

    public function testStartDeliverySetsIsStartedAndTheEstimatedArrivalTimeFromGoogle(): void
    {
        $driver = $this->driver();
        $assignDelivery = $this->assignDelivery($driver, $this->order());
        $before = new DateTime();

        [$status, $data] = $this->post('/api/driver/actions/start-delivery/' . $assignDelivery->getId(), $driver, ['lat' => 5.3, 'lng' => -4.0]);

        self::assertSame(200, $status);
        self::assertTrue($data['isStarted']);
        self::assertNotNull($data['startedAt']);
        self::assertNotNull($data['estimatedArrivalTime']);
        self::assertGreaterThan(
            (clone $before)->modify('+599 seconds'),
            new DateTime($data['estimatedArrivalTime']),
            'The fake route leg is 600s long, so the ETA must be about 600s after the request.',
        );
    }

    // ---- start-delivery (several at once) ----

    public function testStartDeliveriesRequiresDriverRole(): void
    {
        $assignDelivery = $this->assignDelivery($this->driver(), $this->order());
        $body = ['ids' => [$assignDelivery->getId()], 'lat' => 5.3, 'lng' => -4.0];

        self::assertSame(401, $this->post('/api/driver/actions/start-delivery', null, $body)[0]);
        self::assertSame(403, $this->post('/api/driver/actions/start-delivery', $this->customer(), $body)[0]);
    }

    public function testStartDeliveriesRequiresANonEmptyListOfIdsAndLatLng(): void
    {
        $driver = $this->driver();
        $assignDelivery = $this->assignDelivery($driver, $this->order());

        self::assertSame(400, $this->post('/api/driver/actions/start-delivery', $driver, ['lat' => 5.3, 'lng' => -4.0])[0]);
        self::assertSame(400, $this->post('/api/driver/actions/start-delivery', $driver, ['ids' => [], 'lat' => 5.3, 'lng' => -4.0])[0]);
        self::assertSame(400, $this->post('/api/driver/actions/start-delivery', $driver, ['ids' => ['abc'], 'lat' => 5.3, 'lng' => -4.0])[0]);
        self::assertSame(400, $this->post('/api/driver/actions/start-delivery', $driver, ['ids' => [$assignDelivery->getId()]])[0]);
    }

    public function testStartDeliveriesReturns404AndStartsNothingWhenAnyIdIsNotTheDrivers(): void
    {
        $driver = $this->driver();
        $mine = $this->assignDelivery($driver, $this->order());
        $theirs = $this->assignDelivery($this->driver('other-driver@test.com'), $this->order());

        [$status] = $this->post('/api/driver/actions/start-delivery', $driver, [
            'ids' => [$mine->getId(), $theirs->getId()], 'lat' => 5.3, 'lng' => -4.0,
        ]);

        self::assertSame(404, $status);
        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(AssignDelivery::class)->find($mine->getId())->isStarted());
    }

    public function testStartDeliveriesStartsEveryDeliveryAtTheSameAddressTogether(): void
    {
        $driver = $this->driver();
        $first = $this->assignDelivery($driver, $this->order(lat: '5.31', lng: '-4.0'));
        $second = $this->assignDelivery($driver, $this->order(lat: '5.31', lng: '-4.0'));
        // One route request: driver -> first stop (600s), then a zero-length leg to the same door.
        $this->queueGoogleRoutesResponses(self::routesResponse(600, 5000, 0, 0));
        $before = new DateTime();

        [$status, $data] = $this->post('/api/driver/actions/start-delivery', $driver, [
            'ids' => [$first->getId(), $second->getId()], 'lat' => 5.3, 'lng' => -4.0,
        ]);

        self::assertSame(200, $status);
        self::assertSame([$first->getId(), $second->getId()], array_column($data['deliveries'], 'id'));
        foreach ($data['deliveries'] as $started) {
            self::assertTrue($started['isStarted']);
            self::assertNotNull($started['startedAt']);
            self::assertGreaterThan((clone $before)->modify('+599 seconds'), new DateTime($started['estimatedArrivalTime']));
        }

        $this->em()->clear();
        $repository = $this->em()->getRepository(AssignDelivery::class);
        self::assertTrue($repository->find($first->getId())->isStarted());
        self::assertTrue($repository->find($second->getId())->isStarted());
    }

    // ---- one delivery in progress at a time ----

    public function testStartingIsRefusedWhileAnotherDeliveryIsInProgress(): void
    {
        $driver = $this->driver();
        $this->assignDelivery($driver, $this->order(), started: true);
        $next = $this->assignDelivery($driver, $this->order());

        [$status, $data] = $this->post('/api/driver/actions/start-delivery', $driver, ['ids' => [$next->getId()], 'lat' => 5.3, 'lng' => -4.0]);
        self::assertSame(409, $status);
        self::assertSame('delivery_in_progress', $data['error']);

        [$status, $data] = $this->post('/api/driver/actions/start-delivery/' . $next->getId(), $driver, ['lat' => 5.3, 'lng' => -4.0]);
        self::assertSame(409, $status);
        self::assertSame('delivery_in_progress', $data['error']);

        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(AssignDelivery::class)->find($next->getId())->isStarted());
    }

    public function testStartingIsAllowedOnceThePreviousDeliveryIsCompleted(): void
    {
        $driver = $this->driver();
        $this->assignDelivery($driver, $this->order(), started: true, completed: true);
        $next = $this->assignDelivery($driver, $this->order());

        [$status] = $this->post('/api/driver/actions/start-delivery', $driver, ['ids' => [$next->getId()], 'lat' => 5.3, 'lng' => -4.0]);

        self::assertSame(200, $status);
    }

    public function testAnotherDriversDeliveryInProgressDoesNotBlockStarting(): void
    {
        $driver = $this->driver();
        $this->assignDelivery($this->driver('other-driver@test.com'), $this->order(), started: true);
        $next = $this->assignDelivery($driver, $this->order());

        [$status] = $this->post('/api/driver/actions/start-delivery', $driver, ['ids' => [$next->getId()], 'lat' => 5.3, 'lng' => -4.0]);

        self::assertSame(200, $status);
    }

    // ---- complete-delivery/{id} ----

    public function testCompleteDeliveryRequiresDriverRole(): void
    {
        $assignDelivery = $this->assignDelivery($this->driver(), $this->order(), started: true);

        self::assertSame(401, $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), null)[0]);
        self::assertSame(403, $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), $this->customer())[0]);
    }

    public function testCompleteDeliveryReturns404ForAnotherDriversDelivery(): void
    {
        $owner = $this->driver();
        $other = $this->driver('other-driver@test.com');
        $assignDelivery = $this->assignDelivery($owner, $this->order(), started: true);

        self::assertSame(404, $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), $other, [
            'deliveryPin' => '123456', 'signedName' => 'Jane Doe', 'collectedBy' => 'self',
        ])[0]);
    }

    public function testCompleteDeliveryMarksTheDeliveryAndTheOrderDelivered(): void
    {
        $driver = $this->driver();
        $order = $this->order();
        $assignDelivery = $this->assignDelivery($driver, $order, started: true);

        [$status, $data] = $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), $driver, [
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'Customer',
            'orderUid' => ' ' . strtolower($order->getUid()) . ' ',
        ]);

        self::assertSame(200, $status);
        self::assertTrue($data['isCompleted']);
        self::assertSame('Jane Doe', $data['signedName']);
        self::assertSame(AssignDelivery::COLLECTED_BY_SELF, $data['collectedBy']);
        self::assertSame(OrderStatusEnum::DELIVERED->value, $data['orderStatus']);

        $this->em()->clear();
        $persistedOrder = $this->em()->getRepository(Order::class)->find($order->getId());
        self::assertSame(OrderStatusEnum::DELIVERED->value, $persistedOrder->getStatus());
        self::assertNotNull($persistedOrder->getDeliveredAt());
    }

    public function testCompleteDeliveryRejectsAWrongPinWithoutCompletingIt(): void
    {
        $driver = $this->driver();
        $order = $this->order();
        $assignDelivery = $this->assignDelivery($driver, $order, started: true);

        [$status, $data] = $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), $driver, [
            'orderUid' => $order->getUid(),
            'deliveryPin' => 'wrong',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);

        self::assertSame(400, $status);
        self::assertSame('invalid_delivery_pin', $data['error']);
        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(AssignDelivery::class)->find($assignDelivery->getId())->isCompleted());
    }

    public function testCompleteDeliveryRejectsADeliveryThatWasNeverStarted(): void
    {
        $driver = $this->driver();
        $order = $this->order();
        $assignDelivery = $this->assignDelivery($driver, $order, started: false);

        [$status, $data] = $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), $driver, [
            'orderUid' => $order->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'Jane Doe',
            'collectedBy' => 'self',
        ]);

        self::assertSame(409, $status);
        self::assertSame('delivery_not_started', $data['error']);
    }

    public function testCompleteDeliveryAcceptsOtherAsSomeoneElseCollecting(): void
    {
        $driver = $this->driver();
        $order = $this->order();
        $assignDelivery = $this->assignDelivery($driver, $order, started: true);

        [$status, $data] = $this->post('/api/driver/actions/complete-delivery/' . $assignDelivery->getId(), $driver, [
            'orderUid' => $order->getUid(),
            'deliveryPin' => '123456',
            'signedName' => 'John Neighbour',
            'collectedBy' => 'other',
        ]);

        self::assertSame(200, $status);
        self::assertSame(AssignDelivery::COLLECTED_BY_SOMEONE_ELSE, $data['collectedBy']);
    }

    public function testCompleteDeliveryRejectsAMissingOrWrongOrderUidWithoutCompletingIt(): void
    {
        $driver = $this->driver();
        $assignDelivery = $this->assignDelivery($driver, $this->order(), started: true);
        $body = ['deliveryPin' => '123456', 'signedName' => 'Jane Doe', 'collectedBy' => 'self'];
        $path = '/api/driver/actions/complete-delivery/' . $assignDelivery->getId();

        [$status, $data] = $this->post($path, $driver, $body);
        self::assertSame(400, $status);
        self::assertSame('order_uid_mismatch', $data['error']);

        [$status, $data] = $this->post($path, $driver, $body + ['orderUid' => 'O-not-this-one']);
        self::assertSame(400, $status);
        self::assertSame('order_uid_mismatch', $data['error']);

        $this->em()->clear();
        self::assertFalse($this->em()->getRepository(AssignDelivery::class)->find($assignDelivery->getId())->isCompleted());
    }

    public function testCompleteDeliveryCompletesAReturnPickupAgainstTheReturnUid(): void
    {
        $driver = $this->driver();
        $return = (new ProductReturn())->setUid('R-' . uniqid())->setReturnOrder($this->order(OrderStatusEnum::DELIVERED->value))
            ->setEmail('client@test.com')->setRefundtype(ProductReturn::REFUND)
            ->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $assignDelivery = (new AssignDelivery())->setDriver($driver)->setType(AssignDelivery::TYPE_RETURN_COLLECTION)
            ->setIsStarted(true)->setIsCompleted(false)->setDeliveryPin('123456')->setStartedAt(new DateTime());
        $return->addAssignDelivery($assignDelivery);
        $this->em()->persist($return);
        $this->em()->persist($assignDelivery);
        $this->em()->flush();
        $path = '/api/driver/actions/complete-delivery/' . $assignDelivery->getId();
        $body = ['deliveryPin' => '123456', 'signedName' => 'Jane Doe', 'collectedBy' => 'customer'];

        [$status, $data] = $this->post($path, $driver, $body + ['returnUid' => 'R-wrong']);
        self::assertSame(400, $status);
        self::assertSame('return_uid_mismatch', $data['error']);

        [$status, $data] = $this->post($path, $driver, $body + ['returnUid' => $return->getUid()]);
        self::assertSame(200, $status);
        self::assertTrue($data['isCompleted']);
        self::assertSame(ProductReturnStatusEnum::COLLECTED->value, $data['returnStatus']);
    }

    public function testCompleteDeliveryRecordsARefusedReturnPickupWithoutAPin(): void
    {
        $driver = $this->driver();
        $return = (new ProductReturn())->setUid('R-' . uniqid())->setReturnOrder($this->order(OrderStatusEnum::DELIVERED->value))
            ->setEmail('client@test.com')->setRefundtype(ProductReturn::REFUND)
            ->setStatus(ProductReturnStatusEnum::INITIATED->value)->setCreatedAt(new DateTime());
        $assignDelivery = (new AssignDelivery())->setDriver($driver)->setType(AssignDelivery::TYPE_RETURN_COLLECTION)
            ->setIsStarted(true)->setIsCompleted(false)->setDeliveryPin('123456')->setStartedAt(new DateTime());
        $return->addAssignDelivery($assignDelivery);
        $this->em()->persist($return);
        $this->em()->persist($assignDelivery);
        $this->em()->flush();
        $path = '/api/driver/actions/complete-delivery/' . $assignDelivery->getId();
        $body = ['returnUid' => $return->getUid(), 'denied' => true, 'itemChecks' => []];

        [$status, $data] = $this->post($path, $driver, $body + ['deniedReason' => 'no']);
        self::assertSame(400, $status);
        self::assertSame('denied_reason_is_required', $data['error']);

        [$status, $data] = $this->post($path, $driver, $body + ['deniedReason' => 'The customer handed over a different product.']);
        self::assertSame(200, $status);
        self::assertTrue($data['isCompleted']);
        self::assertTrue($data['isReturnDenied']);
        self::assertTrue($data['isDeniedCollection']);
        self::assertSame(ProductReturnStatusEnum::INITIATED->value, $data['returnStatus']);
    }
}
