<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Product;
use App\Entity\User;
use App\Entity\Wishlist;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Wishlist>
 */
class WishlistRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Wishlist::class);
    }

    /**
     * Wishlist rows added before the given cutoff whose product is still available, for the wishlist
     * reminder marketing email (app:marketing:wishlist-reminder).
     *
     * @return list<Wishlist>
     */
    public function findStaleSince(DateTimeInterface $before): array
    {
        return $this->createQueryBuilder('w')
            ->join('w.product', 'p')
            ->andWhere('w.createdAt <= :before')
            ->andWhere('p.isAvailable = true')
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * The user's most recently added wishlist row, for the personalized-recommendations marketing email
     * (app:marketing:personalized-recommendations).
     */
    public function findMostRecent(User $user): ?Wishlist
    {
        return $this->createQueryBuilder('w')
            ->andWhere('w.user = :user')
            ->setParameter('user', $user)
            ->orderBy('w.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * Users who currently have $product in their wishlist, for the deal-started marketing email
     * (app:marketing:deal-started).
     *
     * @return list<User>
     */
    public function findUsersWithProduct(Product $product): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->join('u.wishlists', 'w')
            ->andWhere('w.product = :product')
            ->setParameter('product', $product)
            ->getQuery()
            ->getResult()
        ;
    }

    //    /**
    //     * @return Wishlist[] Returns an array of Wishlist objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('w')
    //            ->andWhere('w.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('w.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?Wishlist
    //    {
    //        return $this->createQueryBuilder('w')
    //            ->andWhere('w.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
