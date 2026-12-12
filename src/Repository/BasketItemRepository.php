<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BasketItem;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BasketItem>
 */
class BasketItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BasketItem::class);
    }

    /**
     * Basket lines whose price lock has passed, across every basket (not just one that's being reopened),
     * with their product eager-loaded so BasketItem::refreshExpiredPriceLock() doesn't trigger an N+1.
     *
     * @return BasketItem[]
     */
    public function findWithExpiredPriceLock(): array
    {
        return $this->createQueryBuilder('bi')
            ->innerJoin('bi.product', 'p')
            ->addSelect('p')
            ->andWhere('bi.priceLockedUntil IS NOT NULL')
            ->andWhere('bi.priceLockedUntil <= :now')
            ->setParameter('now', new DateTime())
            ->getQuery()
            ->getResult()
        ;
    }

    //    /**
    //     * @return BasketItem[] Returns an array of BasketItem objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('b')
    //            ->andWhere('b.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('b.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?BasketItem
    //    {
    //        return $this->createQueryBuilder('b')
    //            ->andWhere('b.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
