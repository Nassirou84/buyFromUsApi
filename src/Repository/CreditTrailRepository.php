<?php

namespace App\Repository;

use App\Entity\CreditTrail;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CreditTrail>
 */
class CreditTrailRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CreditTrail::class);
    }

    /** Whether the customer received a credit of this action at or after $since. */
    public function hasCreditSince(User $customer, string $action, \DateTimeInterface $since): bool
    {
        return null !== $this->createQueryBuilder('c')
            ->select('c.id')
            ->andWhere('c.customer = :customer')
            ->andWhere('c.action = :action')
            ->andWhere('c.createdAt >= :since')
            ->setParameter('customer', $customer)
            ->setParameter('action', $action)
            ->setParameter('since', $since)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

//    /**
//     * @return CreditTrail[] Returns an array of CreditTrail objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('c')
//            ->andWhere('c.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('c.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?CreditTrail
//    {
//        return $this->createQueryBuilder('c')
//            ->andWhere('c.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
