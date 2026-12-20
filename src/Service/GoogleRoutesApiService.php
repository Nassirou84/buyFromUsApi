<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function count;
use function is_array;
use function is_string;

/**
 * Orders a driver's delivery stops by how close they are to a source point (typically the
 * driver's current position) and reports, through the Google Routes API, how long the
 * resulting trip will take: per stop and in total.
 *
 * Ordering is by straight-line distance from the source, not driving distance or duration:
 * sorting by a detour-based measure can zig-zag back and forth across the city, while radial
 * distance keeps the trip moving steadily outward.
 *
 * Reuses the Places/Geocoding secret (`GooglePlacesApiService::SECRET_KEY_NAME`): that key
 * must also have the Routes API enabled.
 */
final class GoogleRoutesApiService
{
    public const COMPUTE_ROUTES_URL = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    private const TIMEOUT_SECONDS = 10;
    private const EARTH_RADIUS_METERS = 6_371_000.0;

    private ?string $apiKey = null;

    public function __construct(
        private readonly SecretManagerService $secretManagerService,
        private readonly GooglePlacesApiService $placesApiService,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * Maps a driver's assigned deliveries to the stop shape {@see orderStopsByDistance()}
     * expects, resolving each delivery's address through whichever order it carries it from:
     * a direct delivery's own order, a return collection's return order, or a redelivery's
     * original order item.
     *
     * @param list<AssignDelivery> $assignDeliveries
     *
     * @return list<array{id: int, lat: ?float, lng: ?float, address: ?string}>
     */
    public function mapAssignDeliveriesToStops(array $assignDeliveries): array
    {
        $stops = [];
        foreach ($assignDeliveries as $assignDelivery) {
            $order = $this->resolveOrder($assignDelivery);

            $stops[] = [
                'id' => $assignDelivery->getId(),
                'lat' => null !== $order?->getLat() ? (float) $order->getLat() : null,
                'lng' => null !== $order?->getLng() ? (float) $order->getLng() : null,
                'address' => $order?->getFullAddress(),
            ];
        }

        return $stops;
    }

    private function resolveOrder(AssignDelivery $assignDelivery): ?Order
    {
        return match ($assignDelivery->getType()) {
            AssignDelivery::TYPE_RETURN_COLLECTION => $assignDelivery->getProductReturn()?->getReturnOrder(),
            AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM => $assignDelivery->getProductReturnItem()?->getOrderItem()?->getCurrentOrder(),
            default => $assignDelivery->getAssignOrder(),
        };
    }

    /**
     * @param list<array{id: int|string, address?: ?string, lat?: ?float, lng?: ?float}> $stops each
     *                                                                                          stop needs either lat/lng or an address to geocode
     *
     * @return array{
     *     stops: list<array{
     *         id: int|string,
     *         lat: float,
     *         lng: float,
     *         legDurationSeconds: int,
     *         legDistanceMeters: int,
     *         cumulativeDurationSeconds: int,
     *         cumulativeDistanceMeters: int,
     *     }>,
     *     totalDurationSeconds: int,
     *     totalDistanceMeters: int,
     *     failed: list<array{id: int|string, reason: string}>,
     * }
     *
     * @throws InvalidArgumentException when the source coordinates are out of range
     * @throws RuntimeException         when Google can't be reached or answers an error
     */
    public function orderStopsByDistance(float $sourceLat, float $sourceLng, array $stops): array
    {
        $this->assertCoordinates($sourceLat, $sourceLng);

        $resolved = [];
        $failed = [];
        foreach ($stops as $stop) {
            $lat = $stop['lat'] ?? null;
            $lng = $stop['lng'] ?? null;

            if (null === $lat || null === $lng) {
                $address = trim((string) ($stop['address'] ?? ''));
                if ('' === $address) {
                    $failed[] = ['id' => $stop['id'], 'reason' => 'missing_address_or_coordinates'];
                    continue;
                }

                try {
                    $geocoded = $this->placesApiService->geocodeAddress($address);
                } catch (RuntimeException $e) {
                    $failed[] = ['id' => $stop['id'], 'reason' => 'geocoding_failed: ' . $e->getMessage()];
                    continue;
                }

                if (null === $geocoded || null === $geocoded['lat'] || null === $geocoded['lng']) {
                    $failed[] = ['id' => $stop['id'], 'reason' => 'address_not_found'];
                    continue;
                }

                $lat = $geocoded['lat'];
                $lng = $geocoded['lng'];
            }

            $resolved[] = [
                'id' => $stop['id'],
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'distanceFromSource' => $this->haversineDistanceMeters($sourceLat, $sourceLng, (float) $lat, (float) $lng),
            ];
        }

        usort($resolved, static fn (array $a, array $b): int => $a['distanceFromSource'] <=> $b['distanceFromSource']);

        if ([] === $resolved) {
            return ['stops' => [], 'totalDurationSeconds' => 0, 'totalDistanceMeters' => 0, 'failed' => $failed];
        }

        $legs = $this->computeRouteLegs($sourceLat, $sourceLng, $resolved);

        $cumulativeDuration = 0;
        $cumulativeDistance = 0;
        $orderedStops = [];
        foreach ($resolved as $i => $stop) {
            $leg = $legs[$i];
            $cumulativeDuration += $leg['durationSeconds'];
            $cumulativeDistance += $leg['distanceMeters'];

            $orderedStops[] = [
                'id' => $stop['id'],
                'lat' => $stop['lat'],
                'lng' => $stop['lng'],
                'legDurationSeconds' => $leg['durationSeconds'],
                'legDistanceMeters' => $leg['distanceMeters'],
                'cumulativeDurationSeconds' => $cumulativeDuration,
                'cumulativeDistanceMeters' => $cumulativeDistance,
            ];
        }

        return [
            'stops' => $orderedStops,
            'totalDurationSeconds' => $cumulativeDuration,
            'totalDistanceMeters' => $cumulativeDistance,
            'failed' => $failed,
        ];
    }

    /**
     * One leg per consecutive pair: source -> stop[0] -> stop[1] -> ... -> stop[n-1], in the
     * order already decided by distance. `optimizeWaypointOrder` stays off so Google never
     * reorders them.
     *
     * @param list<array{id: int|string, lat: float, lng: float, distanceFromSource: float}> $orderedStops
     *
     * @return list<array{durationSeconds: int, distanceMeters: int}>
     */
    private function computeRouteLegs(float $sourceLat, float $sourceLng, array $orderedStops): array
    {
        $waypoints = array_map(
            static fn (array $stop): array => ['location' => ['latLng' => ['latitude' => $stop['lat'], 'longitude' => $stop['lng']]]],
            $orderedStops,
        );
        $destination = array_pop($waypoints);

        // TWO_WHEELER (motorcycle): drivers deliver by motorcycle, not car. Google's coverage
        // for it is narrow -- outside it, Google returns zero routes rather than an error -- so
        // fall back to DRIVE instead of failing the whole batch.
        $route = $this->fetchRoute($sourceLat, $sourceLng, $destination, $waypoints, 'TWO_WHEELER')
            ?? $this->fetchRoute($sourceLat, $sourceLng, $destination, $waypoints, 'DRIVE');

        if (null === $route) {
            throw new RuntimeException('google_routes_error: no route returned');
        }

        $legs = [];
        foreach ($route['legs'] as $leg) {
            $legs[] = [
                'durationSeconds' => $this->parseDurationSeconds((string) ($leg['duration'] ?? '0s')),
                'distanceMeters' => (int) ($leg['distanceMeters'] ?? 0),
            ];
        }

        if (count($legs) !== count($orderedStops)) {
            throw new RuntimeException('google_routes_error: unexpected number of legs');
        }

        return $legs;
    }

    /**
     * @param array<string, mixed>       $destination
     * @param list<array<string, mixed>> $waypoints
     *
     * @return array{legs: list<array<string, mixed>>}|null null when Google has no route for
     *                                                      this travel mode in this area
     */
    private function fetchRoute(float $sourceLat, float $sourceLng, array $destination, array $waypoints, string $travelMode): ?array
    {
        $data = $this->request('POST', self::COMPUTE_ROUTES_URL, [
            'headers' => [
                'X-Goog-Api-Key' => $this->apiKey(),
                'X-Goog-FieldMask' => 'routes.legs.duration,routes.legs.distanceMeters',
            ],
            'json' => [
                'origin' => ['location' => ['latLng' => ['latitude' => $sourceLat, 'longitude' => $sourceLng]]],
                'destination' => $destination,
                'intermediates' => $waypoints,
                'travelMode' => $travelMode,
                'optimizeWaypointOrder' => false,
            ],
        ]);

        $route = $data['routes'][0] ?? null;

        return is_array($route) && is_array($route['legs'] ?? null) ? $route : null;
    }

    /** Google returns durations as e.g. "1234s". */
    private function parseDurationSeconds(string $duration): int
    {
        return (int) rtrim($duration, 's');
    }

    private function haversineDistanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $lat1Rad = deg2rad($lat1);
        $lat2Rad = deg2rad($lat2);
        $deltaLat = deg2rad($lat2 - $lat1);
        $deltaLng = deg2rad($lng2 - $lng1);

        $a = sin($deltaLat / 2) ** 2 + cos($lat1Rad) * cos($lat2Rad) * sin($deltaLng / 2) ** 2;

        return self::EARTH_RADIUS_METERS * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function assertCoordinates(float $lat, float $lng): void
    {
        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            throw new InvalidArgumentException('invalid_coordinates');
        }
    }

    /**
     * Fetched on first use: the same secret as `GooglePlacesApiService`, so no extra round
     * trip to Secret Manager when that service has already fetched it this process.
     */
    private function apiKey(): string
    {
        return $this->apiKey ??= $this->secretManagerService->getSecret(GooglePlacesApiService::SECRET_KEY_NAME);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, array $options): array
    {
        try {
            $response = $this->httpClient->request($method, $url, $options + ['timeout' => self::TIMEOUT_SECONDS]);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new RuntimeException('google_routes_unreachable: ' . $e->getMessage(), 0, $e);
        }

        if ($status >= 400) {
            $message = $data['error']['message'] ?? ('HTTP ' . $status);

            throw new RuntimeException('google_routes_error: ' . (is_string($message) ? $message : 'HTTP ' . $status));
        }

        return $data;
    }
}
