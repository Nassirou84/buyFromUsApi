<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Service\GooglePlacesApiService;
use App\Service\GoogleRoutesApiService;
use App\Service\SecretManagerService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

use function count;

/**
 * Google is never called: the HTTP client and the Places/Geocoding secret are faked.
 * GoogleRoutesApiService is `final`, so it can't be mocked -- a real instance is built
 * from fake collaborators instead, the same way MetaAiServiceTest fakes MetaAiService.
 */
final class GoogleRoutesApiServiceTest extends TestCase
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @param list<JsonMockResponse> $responses one per computeRoutes call, in order
     */
    private function service(array $responses): GoogleRoutesApiService
    {
        $this->requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): JsonMockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? throw new RuntimeException('No more canned responses');
        });

        $secrets = $this->createStub(SecretManagerService::class);
        $secrets->method('getSecret')->willReturn('fake-google-api-key');

        return new GoogleRoutesApiService($secrets, new GooglePlacesApiService($secrets, $client), $client);
    }

    private static function routesResponse(int ...$legSecondsAndMeters): JsonMockResponse
    {
        $legs = [];
        for ($i = 0; $i < count($legSecondsAndMeters); $i += 2) {
            $legs[] = ['duration' => $legSecondsAndMeters[$i] . 's', 'distanceMeters' => $legSecondsAndMeters[$i + 1]];
        }

        return new JsonMockResponse(['routes' => [['legs' => $legs]]]);
    }

    /** What Google sends back when a travel mode has no coverage in the area, rather than an error. */
    private static function emptyRoutesResponse(): JsonMockResponse
    {
        return new JsonMockResponse(['routes' => []]);
    }

    public function testOrdersStopsByDistanceAndAccumulatesDurationAndDistance(): void
    {
        $service = $this->service([self::routesResponse(600, 5000, 300, 2000)]);

        // far is twice as far from the source as near; near must come first regardless of input order.
        $far = ['id' => 1, 'lat' => 0.2, 'lng' => 0.0];
        $near = ['id' => 2, 'lat' => 0.1, 'lng' => 0.0];

        $result = $service->orderStopsByDistance(0.0, 0.0, [$far, $near]);

        self::assertSame([2, 1], array_column($result['stops'], 'id'));
        self::assertSame(600, $result['stops'][0]['legDurationSeconds']);
        self::assertSame(5000, $result['stops'][0]['legDistanceMeters']);
        self::assertSame(600, $result['stops'][0]['cumulativeDurationSeconds']);
        self::assertSame(900, $result['stops'][1]['cumulativeDurationSeconds']);
        self::assertSame(7000, $result['stops'][1]['cumulativeDistanceMeters']);
        self::assertSame(900, $result['totalDurationSeconds']);
        self::assertSame(7000, $result['totalDistanceMeters']);
        self::assertSame([], $result['failed']);
    }

    public function testRequestsTheTwoWheelerTravelModeWithWaypointOrderingOff(): void
    {
        $service = $this->service([self::routesResponse(120, 500)]);

        $service->orderStopsByDistance(0.0, 0.0, [['id' => 1, 'lat' => 0.1, 'lng' => 0.1]]);

        $body = json_decode((string) $this->requests[0]['options']['body'], true);
        self::assertSame('TWO_WHEELER', $body['travelMode']);
        self::assertFalse($body['optimizeWaypointOrder']);
        self::assertSame(GoogleRoutesApiService::COMPUTE_ROUTES_URL, $this->requests[0]['url']);
    }

    public function testFallsBackToDriveWhenTwoWheelerHasNoCoverageInTheArea(): void
    {
        $service = $this->service([self::emptyRoutesResponse(), self::routesResponse(900, 8000)]);

        $result = $service->orderStopsByDistance(0.0, 0.0, [['id' => 1, 'lat' => 0.1, 'lng' => 0.1]]);

        self::assertCount(2, $this->requests, 'TWO_WHEELER came back empty, so DRIVE must have been tried too.');
        self::assertSame('TWO_WHEELER', json_decode((string) $this->requests[0]['options']['body'], true)['travelMode']);
        self::assertSame('DRIVE', json_decode((string) $this->requests[1]['options']['body'], true)['travelMode']);
        self::assertSame(900, $result['stops'][0]['legDurationSeconds']);
    }

    public function testFailsWhenNeitherTwoWheelerNorDriveReturnARoute(): void
    {
        $service = $this->service([self::emptyRoutesResponse(), self::emptyRoutesResponse()]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no route returned');
        $service->orderStopsByDistance(0.0, 0.0, [['id' => 1, 'lat' => 0.1, 'lng' => 0.1]]);
    }

    public function testStopsWithoutCoordinatesOrAnAddressAreRecordedAsFailedWithoutCallingGoogle(): void
    {
        $service = $this->service([]);

        $result = $service->orderStopsByDistance(0.0, 0.0, [['id' => 'missing-both']]);

        self::assertSame([], $result['stops']);
        self::assertSame([['id' => 'missing-both', 'reason' => 'missing_address_or_coordinates']], $result['failed']);
        self::assertSame([], $this->requests, 'Google must not be called for a stop with nothing to locate it by.');
    }

    public function testRejectsAnOutOfRangeSourceCoordinate(): void
    {
        $service = $this->service([]);

        $this->expectException(InvalidArgumentException::class);
        $service->orderStopsByDistance(200.0, 0.0, []);
    }

    public function testMapAssignDeliveriesToStopsUsesTheDirectDeliverysOwnOrder(): void
    {
        $order = (new Order())->setLat('5.3')->setLng('-4.0')->setStreet('1 Rue Test')->setCity('Abidjan');
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_DELIVERY)->setAssignOrder($order);

        $stops = $this->service([])->mapAssignDeliveriesToStops([$assignDelivery]);

        self::assertCount(1, $stops);
        self::assertSame(5.3, $stops[0]['lat']);
        self::assertSame(-4.0, $stops[0]['lng']);
        self::assertSame($order->getFullAddress(), $stops[0]['address']);
    }

    public function testMapAssignDeliveriesToStopsUsesTheReturnCollectionsReturnOrder(): void
    {
        $order = (new Order())->setLat('5.3')->setLng('-4.0');
        $productReturn = (new ProductReturn())->setReturnOrder($order);
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_RETURN_COLLECTION)->setProductReturn($productReturn);

        $stops = $this->service([])->mapAssignDeliveriesToStops([$assignDelivery]);

        self::assertSame(5.3, $stops[0]['lat']);
        self::assertSame(-4.0, $stops[0]['lng']);
    }

    public function testMapAssignDeliveriesToStopsUsesTheRedeliveredItemsOriginalOrder(): void
    {
        $order = (new Order())->setLat('5.3')->setLng('-4.0');
        $orderItem = (new OrderItem())->setCurrentOrder($order);
        $productReturnItem = (new ProductReturnItem())->setOrderItem($orderItem);
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM)->setProductReturnItem($productReturnItem);

        $stops = $this->service([])->mapAssignDeliveriesToStops([$assignDelivery]);

        self::assertSame(5.3, $stops[0]['lat']);
        self::assertSame(-4.0, $stops[0]['lng']);
    }

    public function testMapAssignDeliveriesToStopsIsNullWhenNoOrderResolves(): void
    {
        $assignDelivery = (new AssignDelivery())->setType(AssignDelivery::TYPE_DELIVERY);

        $stops = $this->service([])->mapAssignDeliveriesToStops([$assignDelivery]);

        self::assertNull($stops[0]['lat']);
        self::assertNull($stops[0]['lng']);
        self::assertNull($stops[0]['address']);
    }
}
