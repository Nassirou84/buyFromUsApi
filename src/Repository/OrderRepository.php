<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Order>
 */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function countActiveOrders(User $user)
    {
        // Get orders total where status is not "delivered" nor "cancelled"
        return $this->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->andWhere('o.customer = :user')
            ->andWhere('o.status != :status1')
            ->andWhere('o.status != :status2')
            ->setParameter('user', $user)
            ->setParameter('status1', OrderStatusEnum::DELIVERED->value)
            ->setParameter('status2', OrderStatusEnum::CANCELLED->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getTotalSpents(User $user)
    {
        return $this->createQueryBuilder('o')
            ->select('SUM(o.orderPrice)')
            ->andWhere('o.customer = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Orders that are out for delivery but not yet assigned to a driver.
     *
     * @return Order[]
     */
    public function findAwaitingDelivery(int $limit, int $offset): array
    {
        return $this->awaitingDeliveryQueryBuilder()
            ->andWhere('o.status = :status')
            ->setParameter('status', OrderStatusEnum::OUT_FOR_DELIVERY->value)
            ->orderBy('o.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
    }

    /** Orders ready to go out that no driver has been assigned; only the priority ones with $priorityOnly. */
    public function countAwaitingDelivery(bool $priorityOnly = false): int
    {
        $queryBuilder = $this->awaitingDeliveryQueryBuilder()
            ->andWhere('o.status = :status')
            ->setParameter('status', OrderStatusEnum::OUT_FOR_DELIVERY->value)
            ->select('COUNT(o.id)');
        if ($priorityOnly) {
            $queryBuilder->andWhere('o.isPriority = true');
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    private function awaitingDeliveryQueryBuilder(): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->leftJoin('o.assignDelivery', 'ad')
            ->andWhere('o.status = :status')
            ->andWhere('ad.id IS NULL')
            ->setParameter('status', OrderStatusEnum::OUT_FOR_DELIVERY->value);
    }

    /**
     * Orders delivered at or before the given date (e.g. "now() - 5 days" for the review-request command),
     * optionally bounded to those delivered after $after too, so a years-old order that never got rated
     * doesn't keep matching forever.
     *
     * @return list<Order>
     */
    public function findDeliveredBefore(DateTimeInterface $before, ?DateTimeInterface $after = null): array
    {
        $qb = $this->createQueryBuilder('o')
            ->andWhere('o.deliveredAt IS NOT NULL')
            ->andWhere('o.deliveredAt <= :before')
            ->setParameter('before', $before);

        if (null !== $after) {
            $qb->andWhere('o.deliveredAt > :after')->setParameter('after', $after);
        }

        /** @var list<Order> $orders */
        $orders = $qb->getQuery()->getResult();

        return $orders;
    }

    /**
     * The item of the user's most recently placed order, for the personalized-recommendations marketing
     * email (app:marketing:personalized-recommendations). Queries from OrderItem directly so the newest
     * order's item comes back without fetching the whole order.
     */
    public function findMostRecentItem(User $user): ?OrderItem
    {
        /** @var ?OrderItem $item */
        $item = $this->getEntityManager()->createQueryBuilder()
            ->select('oi')
            ->from(OrderItem::class, 'oi')
            ->join('oi.currentOrder', 'o')
            ->andWhere('o.customer = :user')
            ->setParameter('user', $user)
            ->orderBy('o.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $item;
    }

    //    /**
    //     * @return Order[] Returns an array of Order objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('o')
    //            ->andWhere('o.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('o.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?Order
    //    {
    //        return $this->createQueryBuilder('o')
    //            ->andWhere('o.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
