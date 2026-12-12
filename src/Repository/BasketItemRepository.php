<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BasketItem;
use App\Entity\Product;
use App\Entity\User;
use DateTime;
use DateTimeInterface;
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

    /**
     * Basket lines old enough to count as abandoned, on a basket with a real owner, for which that owner has not
     * since placed an order (no Order of theirs was created after the line was added). Feeds the cart reminder
     * marketing email (app:marketing:cart-reminder); the "has a real owner, not converted since" filter is the
     * base pattern for the price-drop query too.
     *
     * @return list<BasketItem>
     */
    public function findAbandonedSince(DateTimeInterface $before): array
    {
        $qb = $this->createQueryBuilder('bi')->join('bi.basket', 'b');

        return $qb
            ->andWhere('bi.createdAt <= :before')
            ->andWhere('b.user IS NOT NULL')
            ->andWhere($qb->expr()->not($qb->expr()->exists(
                'SELECT 1 FROM App\Entity\Order o WHERE o.customer = b.user AND o.createdAt > bi.createdAt',
            )))
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Basket lines on an owned basket whose product has since dropped below the price the line was added at,
     * excluding lines already flagged for this particular drop (priceDropNotifiedAt bumped past createdAt;
     * `<=` rather than strict `=` to stay robust to the microsecond gap between the two `new DateTime()` calls
     * in BasketItem::__construct()). Feeds the cart price-drop marketing email (app:marketing:cart-price-drop).
     * Variant-free pricing only: ignores per-variant price overrides.
     *
     * @return list<BasketItem>
     */
    public function findWithUnnotifiedPriceDrop(): array
    {
        return $this->createQueryBuilder('bi')
            ->join('bi.basket', 'b')
            ->join('bi.product', 'p')
            ->andWhere('b.user IS NOT NULL')
            ->andWhere('p.latestPrice IS NOT NULL AND p.latestPrice < bi.priceAtAdd')
            ->andWhere('bi.priceDropNotifiedAt <= bi.createdAt')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Users (with a real account, not a guest basket) who currently have $product in their basket, for the
     * deal-started marketing email (app:marketing:deal-started).
     *
     * @return list<User>
     */
    public function findUsersWithProductInBasket(Product $product): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->join('u.basket', 'b')
            ->join('b.basketItems', 'bi')
            ->andWhere('bi.product = :product')
            ->setParameter('product', $product)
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
