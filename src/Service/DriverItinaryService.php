<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AssignDelivery;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Persists a driver's agreed itinerary: once a driver accepts the stop order {@see
 * GoogleRoutesApiService::orderStopsByDistance()} computed, this writes that order, the ETA
 * Google reported for each stop, and a batch id shared by every stop onto the matching
 * `AssignDelivery` rows, plus a status token per delivery for tracking it on its own.
 */
final class DriverItinaryService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<AssignDelivery>                                                                                                                                                                $assignDeliveries
     * @param array{stops: list<array{id: int|string, cumulativeDurationSeconds: int}>, totalDurationSeconds: int, totalDistanceMeters: int, failed: list<array{id: int|string, reason: string}>} $itinary
     */
    public function confirmItinary(array $assignDeliveries, array $itinary): string
    {
        $itinaryId = 'IT-' . bin2hex(random_bytes(8));

        $assignDeliveriesById = [];
        foreach ($assignDeliveries as $assignDelivery) {
            $assignDeliveriesById[$assignDelivery->getId()] = $assignDelivery;
        }

        $now = new DateTime();
        foreach ($itinary['stops'] as $position => $stop) {
            $assignDelivery = $assignDeliveriesById[$stop['id']] ?? null;
            if (null === $assignDelivery) {
                continue;
            }

            $assignDelivery->setItinaryId($itinaryId);
            $assignDelivery->setDeliveryOrder($position + 1);
            $assignDelivery->setEstimatedArrivalTime((clone $now)->modify('+' . $stop['cumulativeDurationSeconds'] . ' seconds'));
            $assignDelivery->setStatusToken(bin2hex(random_bytes(32)));
        }

        $this->entityManager->flush();

        return $itinaryId;
    }

    /**
     * Marks the given deliveries as started and sets each one's ETA from the route Google
     * computed for them ({@see GoogleRoutesApiService::orderStopsByDistance()}). Deliveries at
     * the same address are started together this way, from one route request.
     *
     * @param list<AssignDelivery>                                                           $assignDeliveries
     * @param array{stops: list<array{id: int|string, cumulativeDurationSeconds: int}>, ...} $itinary
     */
    public function startDeliveries(array $assignDeliveries, array $itinary): void
    {
        $cumulativeSecondsById = array_column($itinary['stops'], 'cumulativeDurationSeconds', 'id');

        $now = new DateTime();
        foreach ($assignDeliveries as $assignDelivery) {
            $assignDelivery->setIsStarted(true);
            $assignDelivery->setStartedAt(clone $now);

            $cumulativeSeconds = $cumulativeSecondsById[$assignDelivery->getId()] ?? null;
            if (null !== $cumulativeSeconds) {
                $assignDelivery->setEstimatedArrivalTime((clone $now)->modify('+' . $cumulativeSeconds . ' seconds'));
            }
        }

        $this->entityManager->flush();
    }
}
