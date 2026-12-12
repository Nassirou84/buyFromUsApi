<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\Product;
use App\Entity\Rating;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Rating>
 */
class RatingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Rating::class);
    }

    /**
     * Live ratings of a product, newest first.
     *
     * @return list<Rating>
     */
    public function findLiveByProduct(Product $product, int $limit, int $offset): array
    {
        /** @var list<Rating> $ratings */
        $ratings = $this->createQueryBuilder('r')
            ->addSelect('u')
            ->leftJoin('r.ratedBy', 'u')
            ->andWhere('r.product = :product')
            ->andWhere('r.isLive = true')
            ->setParameter('product', $product)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();

        return $ratings;
    }

    /**
     * Sum of the rates and number of live ratings of a product.
     *
     * @return array{sum: int, count: int}
     */
    public function liveTotalsByProduct(Product $product): array
    {
        /** @var array{rateSum: int|string|null, rateCount: int|string} $row */
        $row = $this->createQueryBuilder('r')
            ->select('COALESCE(SUM(r.rate), 0) AS rateSum', 'COUNT(r.id) AS rateCount')
            ->andWhere('r.product = :product')
            ->andWhere('r.isLive = true')
            ->setParameter('product', $product)
            ->getQuery()
            ->getSingleResult();

        return ['sum' => (int) $row['rateSum'], 'count' => (int) $row['rateCount']];
    }

    public function findRecentPositiveRates(
        int $minRate,
        int $limit
    ): array {
        return $this->createQueryBuilder('r')
            ->addSelect('p', 'u')
            ->andWhere('r.isLive = 1')
            ->andWhere('r.rate >= :minRate')
            // Homepage review cards quote the text: ratings with stars only are left out.
            ->andWhere('r.content IS NOT NULL')
            ->andWhere("TRIM(r.content) <> ''")
            ->setParameter('minRate', $minRate)
            ->innerJoin('r.product', 'p')
            ->leftJoin('r.ratedBy', 'u')
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countLiveByProduct(Product $product): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.product = :product')
            ->andWhere('r.isLive = true')
            ->setParameter('product', $product)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Whether the customer already rated this product for this order (review-request command: items
     * already rated are left out of the reminder).
     */
    public function isRatedByCustomer(Order $order, Product $product, User $ratedBy): bool
    {
        $result = $this->createQueryBuilder('r')
            ->select('r.id')
            ->andWhere('r.currentOrder = :order')
            ->andWhere('r.product = :product')
            ->andWhere('r.ratedBy = :ratedBy')
            ->setParameter('order', $order)
            ->setParameter('product', $product)
            ->setParameter('ratedBy', $ratedBy)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $result;
    }

    //    /**
//     * @return Rating[] Returns an array of Rating objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('r')
//            ->andWhere('r.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('r.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

    //    public function findOneBySomeField($value): ?Rating
//    {
//        return $this->createQueryBuilder('r')
//            ->andWhere('r.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}