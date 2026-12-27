<?php

namespace App\Repository;

use App\Entity\AssignDelivery;
use App\Entity\User;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AssignDelivery>
 */
class AssignDeliveryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AssignDelivery::class);
    }

    /** @return AssignDelivery[] */
    public function findUpcomingForDriver(User $driver): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.driver = :driver')
            ->andWhere('a.scheduledFor >= :tomorrow')
            ->andWhere('a.isCompleted = false')
            ->setParameter('driver', $driver)
            ->setParameter('tomorrow', new DateTime('tomorrow'))
            ->orderBy('a.scheduledFor', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return AssignDelivery[] */
    public function findTodayForDriver(User $driver): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.driver = :driver')
            ->andWhere('a.scheduledFor >= :start')
            ->andWhere('a.scheduledFor < :end')
            ->setParameter('driver', $driver)
            ->setParameter('start', new DateTime('today'))
            ->setParameter('end', new DateTime('tomorrow'))
            ->orderBy('a.scheduledFor', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Whether the driver has a delivery started but not completed yet, other than $excludedIds.
     *
     * @param list<int> $excludedIds
     */
    public function hasDeliveryInProgressForDriver(User $driver, array $excludedIds = []): bool
    {
        $queryBuilder = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.driver = :driver')
            ->andWhere('a.isStarted = true')
            ->andWhere('a.isCompleted = false OR a.isCompleted IS NULL')
            ->setParameter('driver', $driver);

        if ([] !== $excludedIds) {
            $queryBuilder->andWhere('a.id NOT IN (:excludedIds)')->setParameter('excludedIds', $excludedIds);
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult() > 0;
    }

    // Past completions only: today's are already covered by findTodayForDriver().
    public function createCompletedForDriverQueryBuilder(User $driver): QueryBuilder
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.driver = :driver')
            ->andWhere('a.isCompleted = true')
            ->andWhere('a.completedAt < :todayStart')
            ->setParameter('driver', $driver)
            ->setParameter('todayStart', new DateTime('today'))
            ->orderBy('a.completedAt', 'DESC');
    }

//    /**
//     * @return AssignDelivery[] Returns an array of AssignDelivery objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('a')
//            ->andWhere('a.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('a.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?AssignDelivery
//    {
//        return $this->createQueryBuilder('a')
//            ->andWhere('a.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
