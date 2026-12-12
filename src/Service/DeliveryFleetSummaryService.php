<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AssignDelivery;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\ProductReturnRepository;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

use const DATE_ATOM;

/**
 * Figures shown above the delivery fleet page. A "run" is one driver assignment (AssignDelivery): a delivery,
 * a return collection or a rejected item taken back. It is open until the driver completes it. The whole
 * summary is cached for five minutes.
 */
final class DeliveryFleetSummaryService
{
    public const CACHE_KEY = 'admin_delivery_fleet_summary';
    public const CACHE_TTL = 300;
    /** Window for the delivery time and on-time rate. */
    public const PERFORMANCE_PERIOD_DAYS = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrderRepository $orderRepository,
        private readonly ProductReturnRepository $productReturnRepository,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return array{
     *     drivers: array{total: int, onRoad: int, busy: int, free: int},
     *     runs: array{open: int, inProgress: int, deliveries: int, collections: int, redeliveries: int},
     *     queue: array{ordersToAssign: int, priorityOrders: int, returnsToCollect: int},
     *     performance: array{periodDays: int, completed: int, completedToday: int, averageMinutes: ?int, onTimeRate: ?float, scheduledCompleted: int},
     *     generatedAt: string,
     * }
     */
    public function getSummary(): array
    {
        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_TTL);

            return $this->compute(new DateTimeImmutable());
        });
    }

    /** @return array<string, mixed> */
    private function compute(DateTimeImmutable $now): array
    {
        $totalDrivers = (int) $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->where('u.roles LIKE :driverRole')
            ->setParameter('driverRole', '%"' . User::ROLE_DRIVER . '"%')
            ->getQuery()
            ->getSingleScalarResult();
        $busy = (int) $this->openRuns()->select('COUNT(DISTINCT IDENTITY(ad.driver))')->getQuery()->getSingleScalarResult();

        // Open runs per type. Assignments made before the type column existed have no type: they are deliveries.
        $openByType = ['delivery' => 0, AssignDelivery::TYPE_RETURN_COLLECTION => 0, AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM => 0];
        foreach ($this->openRuns()->select('ad.type AS type', 'COUNT(ad.id) AS runs')->groupBy('ad.type')->getQuery()->getArrayResult() as $row) {
            $type = $row['type'] ?? AssignDelivery::TYPE_DELIVERY;
            $openByType[$type] = ($openByType[$type] ?? 0) + (int) $row['runs'];
        }

        return [
            'drivers' => [
                'total' => $totalDrivers,
                'onRoad' => (int) $this->openRuns()->select('COUNT(DISTINCT IDENTITY(ad.driver))')
                    ->andWhere('ad.isStarted = true')->getQuery()->getSingleScalarResult(),
                'busy' => $busy,
                'free' => max(0, $totalDrivers - $busy),
            ],
            'runs' => [
                'open' => array_sum($openByType),
                'inProgress' => (int) $this->openRuns()->select('COUNT(ad.id)')->andWhere('ad.isStarted = true')->getQuery()->getSingleScalarResult(),
                'deliveries' => $openByType[AssignDelivery::TYPE_DELIVERY],
                'collections' => $openByType[AssignDelivery::TYPE_RETURN_COLLECTION],
                'redeliveries' => $openByType[AssignDelivery::TYPE_REDELIVERY_RETURN_ITEM],
            ],
            'queue' => [
                // Same queues as the dispatch panel (GET /api/admin/orders-awaiting-delivery).
                'ordersToAssign' => $this->orderRepository->countAwaitingDelivery(),
                'priorityOrders' => $this->orderRepository->countAwaitingDelivery(priorityOnly: true),
                'returnsToCollect' => $this->productReturnRepository->countAwaitingCollection(),
            ],
            'performance' => $this->performance($now),
            'generatedAt' => $now->format(DATE_ATOM),
        ];
    }

    /**
     * Order deliveries completed over the last PERFORMANCE_PERIOD_DAYS:
     * - averageMinutes: from the moment the driver started the run to the moment they completed it;
     * - onTimeRate: share of the scheduled ones completed on or before their scheduled day (percent).
     *
     * @return array{periodDays: int, completed: int, completedToday: int, averageMinutes: ?int, onTimeRate: ?float, scheduledCompleted: int}
     */
    private function performance(DateTimeImmutable $now): array
    {
        /** @var list<array{startedAt: ?DateTimeInterface, completedAt: DateTimeInterface, scheduledFor: ?DateTimeInterface}> $runs */
        $runs = $this->em->createQueryBuilder()
            ->select('ad.startedAt AS startedAt', 'ad.completedAt AS completedAt', 'ad.scheduledFor AS scheduledFor')
            ->from(AssignDelivery::class, 'ad')
            ->where('ad.isCompleted = true')
            ->andWhere('ad.completedAt >= :since')
            ->andWhere('ad.type = :delivery OR ad.type IS NULL')
            ->setParameter('since', $now->modify(sprintf('-%d days', self::PERFORMANCE_PERIOD_DAYS)))
            ->setParameter('delivery', AssignDelivery::TYPE_DELIVERY)
            ->getQuery()
            ->getArrayResult();

        $today = $now->format('Y-m-d');
        $completedToday = 0;
        $durations = [];
        $scheduled = 0;
        $onTime = 0;
        foreach ($runs as $run) {
            if ($run['completedAt']->format('Y-m-d') === $today) {
                ++$completedToday;
            }
            if (null !== $run['startedAt'] && $run['completedAt'] >= $run['startedAt']) {
                $durations[] = $run['completedAt']->getTimestamp() - $run['startedAt']->getTimestamp();
            }
            if (null !== $run['scheduledFor']) {
                ++$scheduled;
                if ($run['completedAt']->format('Y-m-d') <= $run['scheduledFor']->format('Y-m-d')) {
                    ++$onTime;
                }
            }
        }

        return [
            'periodDays' => self::PERFORMANCE_PERIOD_DAYS,
            'completed' => count($runs),
            'completedToday' => $completedToday,
            'averageMinutes' => [] === $durations ? null : (int) round(array_sum($durations) / count($durations) / 60),
            'onTimeRate' => 0 === $scheduled ? null : round($onTime / $scheduled * 100, 1),
            'scheduledCompleted' => $scheduled,
        ];
    }

    private function openRuns(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->from(AssignDelivery::class, 'ad')
            ->where('ad.isCompleted = false');
    }
}
