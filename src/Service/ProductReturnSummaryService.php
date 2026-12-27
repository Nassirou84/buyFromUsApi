<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AssignDelivery;
use App\Entity\Order;
use App\Entity\ProductReturn;
use App\Entity\ProductReturnItem;
use App\Entity\Refund;
use App\Enumeration\ProductReturnStatusEnum;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

use const DATE_ATOM;

/**
 * Figures shown above the admin returns queue. Every value comes from aggregate queries and the whole
 * summary is cached for five minutes, so the page can be reloaded freely without hitting the database.
 */
final class ProductReturnSummaryService
{
    public const CACHE_KEY = 'admin_product_returns_summary_v2';
    public const CACHE_TTL = 300;
    /** Window used for the return rate and the most common reason. */
    public const RATE_PERIOD_DAYS = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return array{
     *     open: array{count: int, createdToday: int, awaitingPickup: int, pickupsRefused: int},
     *     inspection: array{count: int, itemsPendingDecision: int, oldestOpenedAt: ?string},
     *     refundedToday: array{amount: int, count: int, currency: string, refundsNeedingAttention: int},
     *     returnRate: array{rate: ?float, previousRate: ?float, periodDays: int, topReason: ?array{code: string, share: int}},
     *     statusCounts: array<string, int>,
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
        $today = $now->setTime(0, 0);
        $initiated = ProductReturnStatusEnum::INITIATED->value;
        $collected = ProductReturnStatusEnum::COLLECTED->value;

        $periodStart = $now->modify(sprintf('-%d days', self::RATE_PERIOD_DAYS));
        $previousStart = $periodStart->modify(sprintf('-%d days', self::RATE_PERIOD_DAYS));

        $oldestCollected = $this->em->createQueryBuilder()
            ->select('MIN(pr.createdAt)')
            ->from(ProductReturn::class, 'pr')
            ->where('pr.status = :collected')
            ->setParameter('collected', $collected)
            ->getQuery()
            ->getSingleScalarResult();

        $completedToday = $this->em->createQueryBuilder()
            ->select('COUNT(pr.id) AS returns', 'COALESCE(SUM(pr.totalToBeRefunded), 0) AS amount')
            ->from(ProductReturn::class, 'pr')
            ->where('pr.status = :completed')
            ->andWhere('pr.completedAt >= :today')
            ->setParameter('completed', ProductReturnStatusEnum::COMPLETED->value)
            ->setParameter('today', $today)
            ->getQuery()
            ->getSingleResult();

        return [
            'open' => [
                'count' => $this->countReturns(['pr.status IN (:open)'], ['open' => [$initiated, $collected]]),
                'createdToday' => $this->countReturns(['pr.createdAt >= :today'], ['today' => $today]),
                'awaitingPickup' => $this->countAwaitingPickup(),
                // Still initiated after a driver refused the pickup: they need a new pickup or a decision.
                'pickupsRefused' => $this->countReturns(
                    ['pr.status = :initiated', 'pr.isDeniedCollection = true'],
                    ['initiated' => $initiated],
                ),
            ],
            'inspection' => [
                'count' => $this->countReturns(['pr.status = :collected'], ['collected' => $collected]),
                'itemsPendingDecision' => (int) $this->em->createQueryBuilder()
                    ->select('COUNT(ri.id)')
                    ->from(ProductReturnItem::class, 'ri')
                    ->join('ri.productReturn', 'pr')
                    ->where('pr.status = :collected')
                    ->andWhere('ri.decision IS NULL')
                    ->setParameter('collected', $collected)
                    ->getQuery()
                    ->getSingleScalarResult(),
                'oldestOpenedAt' => null === $oldestCollected ? null : (new DateTimeImmutable((string) $oldestCollected))->format(DATE_ATOM),
            ],
            'refundedToday' => [
                'amount' => (int) $completedToday['amount'],
                'count' => (int) $completedToday['returns'],
                'currency' => 'XOF',
                // A gateway refund whose outcome is unknown blocks the return until someone reconciles it.
                'refundsNeedingAttention' => (int) $this->em->createQueryBuilder()
                    ->select('COUNT(r.id)')
                    ->from(Refund::class, 'r')
                    ->where('r.productReturn IS NOT NULL')
                    ->andWhere('r.status = :attention')
                    ->setParameter('attention', Refund::STATUS_NEEDS_ATTENTION)
                    ->getQuery()
                    ->getSingleScalarResult(),
            ],
            'returnRate' => [
                'rate' => $this->returnRate($periodStart, null),
                'previousRate' => $this->returnRate($previousStart, $periodStart),
                'periodDays' => self::RATE_PERIOD_DAYS,
                'topReason' => $this->topReason($periodStart),
            ],
            // Returns per status, for the counts on the returns page's status filters.
            'statusCounts' => $this->statusCounts(),
            'generatedAt' => $now->format(DATE_ATOM),
        ];
    }

    /**
     * Every status of ProductReturnStatusEnum, 0 when none, plus any other status found in the table.
     *
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = array_fill_keys(array_map(static fn (ProductReturnStatusEnum $s): string => $s->value, ProductReturnStatusEnum::cases()), 0);
        $rows = $this->em->createQueryBuilder()
            ->select('pr.status AS status', 'COUNT(pr.id) AS total')
            ->from(ProductReturn::class, 'pr')
            ->where('pr.status IS NOT NULL')
            ->groupBy('pr.status')
            ->getQuery()
            ->getArrayResult();
        foreach ($rows as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param list<string>         $conditions
     * @param array<string, mixed> $parameters
     */
    private function countReturns(array $conditions, array $parameters): int
    {
        $qb = $this->em->createQueryBuilder()->select('COUNT(pr.id)')->from(ProductReturn::class, 'pr');
        foreach ($conditions as $condition) {
            $qb->andWhere($condition);
        }
        foreach ($parameters as $name => $value) {
            $qb->setParameter($name, $value);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** Initiated returns that no driver is assigned to collect yet (a refused pickup doesn't count). */
    private function countAwaitingPickup(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(pr.id)')
            ->from(ProductReturn::class, 'pr')
            ->leftJoin('pr.assignDeliveries', 'ad', 'WITH', 'ad.type = :collectionType AND (ad.isReturnDenied IS NULL OR ad.isReturnDenied = false)')
            ->where('pr.status = :initiated')
            ->andWhere('ad.id IS NULL')
            ->setParameter('initiated', ProductReturnStatusEnum::INITIATED->value)
            ->setParameter('collectionType', AssignDelivery::TYPE_RETURN_COLLECTION)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Share of the orders delivered in the window that have at least one return, in percent (one decimal).
     * Each order counts once however many returns it has, and its returns count whenever they were opened,
     * so the rate stays between 0 and 100. Null when nothing was delivered, since a rate would be meaningless.
     * The current window has no upper bound ($to null).
     */
    private function returnRate(DateTimeImmutable $from, ?DateTimeImmutable $to): ?float
    {
        $deliveredQuery = fn (string $select) => $this->em->createQueryBuilder()
            ->select($select)
            ->from(Order::class, 'o')
            ->where('o.deliveredAt >= :from')
            ->setParameter('from', $from);

        $delivered = $deliveredQuery('COUNT(o.id)');
        $returned = $deliveredQuery('COUNT(DISTINCT o.id)')
            ->join(ProductReturn::class, 'pr', 'WITH', 'pr.returnOrder = o');
        if (null !== $to) {
            $delivered->andWhere('o.deliveredAt < :to')->setParameter('to', $to);
            $returned->andWhere('o.deliveredAt < :to')->setParameter('to', $to);
        }

        $deliveredCount = (int) $delivered->getQuery()->getSingleScalarResult();
        if (0 === $deliveredCount) {
            return null;
        }

        return round((int) $returned->getQuery()->getSingleScalarResult() / $deliveredCount * 100, 1);
    }

    /**
     * Most common reason among the lines returned since $from, with its share of those lines (percent).
     *
     * @return array{code: string, share: int}|null
     */
    private function topReason(DateTimeImmutable $from): ?array
    {
        /** @var list<array{reason: string, lineCount: int|string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('ri.reason AS reason', 'COUNT(ri.id) AS lineCount')
            ->from(ProductReturnItem::class, 'ri')
            ->join('ri.productReturn', 'pr')
            ->where('pr.createdAt >= :from')
            ->setParameter('from', $from)
            ->groupBy('ri.reason')
            ->orderBy('lineCount', 'DESC')
            ->addOrderBy('ri.reason', 'ASC')
            ->getQuery()
            ->getArrayResult();
        if ([] === $rows) {
            return null;
        }

        $total = array_sum(array_map(static fn (array $row): int => (int) $row['lineCount'], $rows));

        return ['code' => $rows[0]['reason'], 'share' => (int) round((int) $rows[0]['lineCount'] / $total * 100)];
    }
}
