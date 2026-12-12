<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Repository\UserRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

use const DATE_ATOM;

/**
 * Figures shown above the admin customer list. Customers are users without a staff role, as in the list
 * (UserRepository::excludeStaff). An order counts when it was paid and not cancelled. The whole summary is
 * cached for five minutes.
 */
final class CustomerSummaryService
{
    public const CACHE_KEY = 'admin_customers_summary';
    public const CACHE_TTL = 300;
    /** Window for "ordered recently" and the average basket. */
    public const ACTIVE_PERIOD_DAYS = 90;
    /** Window for new sign-ups, compared with the window before it. */
    public const NEW_PERIOD_DAYS = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return array{
     *     customers: array{count: int, orderedRecently: int, periodDays: int},
     *     newCustomers: array{count: int, previousCount: int, periodDays: int},
     *     averageBasket: array{amount: ?int, orders: int, currency: string, periodDays: int},
     *     repeatRate: array{rate: ?float, repeatCustomers: int, orderingCustomers: int},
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
        $activeSince = $now->modify(sprintf('-%d days', self::ACTIVE_PERIOD_DAYS));
        $newSince = $now->modify(sprintf('-%d days', self::NEW_PERIOD_DAYS));
        $previousNewSince = $newSince->modify(sprintf('-%d days', self::NEW_PERIOD_DAYS));

        $basket = $this->paidOrders()
            ->select('COUNT(o.id) AS orders', 'AVG(o.orderPrice) AS average')
            ->andWhere('o.createdAt >= :since')
            ->setParameter('since', $activeSince)
            ->getQuery()
            ->getSingleResult();

        // Paid orders per customer who ever ordered: one small row per ordering customer.
        $ordersPerCustomer = array_map('intval', $this->paidOrders()
            ->select('COUNT(o.id) AS orders')
            ->groupBy('u.id')
            ->getQuery()
            ->getSingleColumnResult());
        $ordering = count($ordersPerCustomer);
        $repeat = count(array_filter($ordersPerCustomer, static fn (int $orders): bool => $orders >= 2));

        return [
            'customers' => [
                'count' => $this->countCustomers(null, null),
                'orderedRecently' => (int) $this->paidOrders()
                    ->select('COUNT(DISTINCT u.id)')
                    ->andWhere('o.createdAt >= :since')
                    ->setParameter('since', $activeSince)
                    ->getQuery()
                    ->getSingleScalarResult(),
                'periodDays' => self::ACTIVE_PERIOD_DAYS,
            ],
            'newCustomers' => [
                'count' => $this->countCustomers($newSince, null),
                'previousCount' => $this->countCustomers($previousNewSince, $newSince),
                'periodDays' => self::NEW_PERIOD_DAYS,
            ],
            'averageBasket' => [
                'amount' => null === $basket['average'] ? null : (int) round((float) $basket['average']),
                'orders' => (int) $basket['orders'],
                'currency' => 'XOF',
                'periodDays' => self::ACTIVE_PERIOD_DAYS,
            ],
            'repeatRate' => [
                'rate' => 0 === $ordering ? null : round($repeat / $ordering * 100, 1),
                'repeatCustomers' => $repeat,
                'orderingCustomers' => $ordering,
            ],
            'generatedAt' => $now->format(DATE_ATOM),
        ];
    }

    /** Customer accounts created in [$from, $to), either bound optional. */
    private function countCustomers(?DateTimeImmutable $from, ?DateTimeImmutable $to): int
    {
        $qb = UserRepository::excludeStaff(
            $this->em->createQueryBuilder()->select('COUNT(u.id)')->from(User::class, 'u'),
            'u',
        );
        if (null !== $from) {
            $qb->andWhere('u.createdAt >= :from')->setParameter('from', $from);
        }
        if (null !== $to) {
            $qb->andWhere('u.createdAt < :to')->setParameter('to', $to);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** Paid, not cancelled orders of customer accounts (guest checkouts have no account and are left out). */
    private function paidOrders(): QueryBuilder
    {
        return UserRepository::excludeStaff(
            $this->em->createQueryBuilder()
                ->from(Order::class, 'o')
                ->join('o.customer', 'u')
                ->where('o.isPaidSuccessfully = true')
                ->andWhere('o.status NOT IN (:excluded)')
                ->setParameter('excluded', [OrderStatusEnum::PENDING->value, OrderStatusEnum::CANCELLED->value]),
            'u',
        );
    }
}
