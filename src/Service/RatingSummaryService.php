<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Rating;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

use const DATE_ATOM;

/**
 * Figures shown above the admin ratings list. The average and the star breakdown cover the live (published)
 * ratings, which are what customers see; moderation covers the ones still waiting. The whole summary is
 * cached for five minutes.
 */
final class RatingSummaryService
{
    public const CACHE_KEY = 'admin_ratings_summary';
    public const CACHE_TTL = 300;
    /** Window for new ratings, compared with the window before it. */
    public const PERIOD_DAYS = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return array{
     *     average: array{rating: ?float, liveCount: int, recentRating: ?float, recentCount: int, periodDays: int},
     *     pending: array{count: int, oldestCreatedAt: ?string},
     *     newRatings: array{count: int, previousCount: int, withComment: int, periodDays: int},
     *     distribution: array{stars: array<string, int>, positiveShare: ?float, negativeShare: ?float},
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

    /** Drops the cached summary, so a moderation change shows at once instead of up to five minutes later. */
    public function invalidate(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    /** @return array<string, mixed> */
    private function compute(DateTimeImmutable $now): array
    {
        $periodStart = $now->modify(sprintf('-%d days', self::PERIOD_DAYS));
        $previousStart = $periodStart->modify(sprintf('-%d days', self::PERIOD_DAYS));

        $live = $this->ratings()->select('COUNT(r.id) AS count', 'AVG(r.rate) AS average')
            ->where('r.isLive = true')->getQuery()->getSingleResult();
        $recentLive = $this->ratings()->select('COUNT(r.id) AS count', 'AVG(r.rate) AS average')
            ->where('r.isLive = true')->andWhere('r.createdAt >= :since')->setParameter('since', $periodStart)
            ->getQuery()->getSingleResult();

        $oldestPending = $this->ratings()->select('MIN(r.createdAt)')->where('r.isLive = false')->getQuery()->getSingleScalarResult();

        // Live ratings per star, 5 down to 1, every star present.
        $stars = ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0];
        foreach ($this->ratings()->select('r.rate AS rate', 'COUNT(r.id) AS count')->where('r.isLive = true')
            ->groupBy('r.rate')->getQuery()->getArrayResult() as $row) {
            $key = (string) $row['rate'];
            if (isset($stars[$key])) {
                $stars[$key] = (int) $row['count'];
            }
        }
        $liveCount = (int) $live['count'];

        return [
            'average' => [
                'rating' => $this->roundedAverage($live['average']),
                'liveCount' => $liveCount,
                'recentRating' => $this->roundedAverage($recentLive['average']),
                'recentCount' => (int) $recentLive['count'],
                'periodDays' => self::PERIOD_DAYS,
            ],
            'pending' => [
                'count' => (int) $this->ratings()->select('COUNT(r.id)')->where('r.isLive = false')->getQuery()->getSingleScalarResult(),
                'oldestCreatedAt' => null === $oldestPending ? null : (new DateTimeImmutable((string) $oldestPending))->format(DATE_ATOM),
            ],
            'newRatings' => [
                'count' => $this->countCreated($periodStart, null),
                'previousCount' => $this->countCreated($previousStart, $periodStart),
                'withComment' => (int) $this->ratings()->select('COUNT(r.id)')
                    ->where('r.createdAt >= :since')->setParameter('since', $periodStart)
                    ->andWhere("r.content IS NOT NULL AND TRIM(r.content) <> ''")
                    ->getQuery()->getSingleScalarResult(),
                'periodDays' => self::PERIOD_DAYS,
            ],
            'distribution' => [
                'stars' => $stars,
                // 4 and 5 stars count as positive, 1 and 2 as negative.
                'positiveShare' => 0 === $liveCount ? null : round(($stars['5'] + $stars['4']) / $liveCount * 100, 1),
                'negativeShare' => 0 === $liveCount ? null : round(($stars['2'] + $stars['1']) / $liveCount * 100, 1),
            ],
            'generatedAt' => $now->format(DATE_ATOM),
        ];
    }

    private function ratings(): QueryBuilder
    {
        return $this->em->createQueryBuilder()->from(Rating::class, 'r');
    }

    /** Ratings left in [$from, $to), $to optional (the current window has no upper bound). */
    private function countCreated(DateTimeImmutable $from, ?DateTimeImmutable $to): int
    {
        $qb = $this->ratings()->select('COUNT(r.id)')->where('r.createdAt >= :from')->setParameter('from', $from);
        if (null !== $to) {
            $qb->andWhere('r.createdAt < :to')->setParameter('to', $to);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function roundedAverage(mixed $average): ?float
    {
        return null === $average ? null : round((float) $average, 2);
    }
}
