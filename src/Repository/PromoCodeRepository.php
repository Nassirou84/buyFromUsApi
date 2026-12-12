<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PromoCode;
use App\Entity\User;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PromoCode>
 */
class PromoCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PromoCode::class);
    }

    public function findAllUsersDiscount(): ?PromoCode
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.terms = :val')
            ->andWhere('p.expiresAt IS NULL OR p.expiresAt > :now')
            ->andWhere('p.startsAt IS NULL OR p.startsAt <= :now')
            ->andWhere('p.isActive = true')
            ->andWhere('p.type = :type')
            ->setParameter('val', PromoCode::APPLY_ALL_USERS)
            ->setParameter('type', PromoCode::TYPE_PERCENTAGE)
            ->setParameter('now', new \DateTime())
            ->orderBy('p.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * Active codes whose expiresAt has passed: the account for PromoCodeService::deactivateExpired().
     *
     * @return list<PromoCode>
     */
    public function findExpiredActive(): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.isActive = true')
            ->andWhere('p.expiresAt IS NOT NULL')
            ->andWhere('p.expiresAt <= :now')
            ->setParameter('now', new \DateTime())
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Personal promo codes (bound to a user), active, unused, expiring within the given window.
     * The sibling account to findExpiredActive() — feeds app:marketing:promo-code-expiring.
     *
     * @return list<PromoCode>
     */
    public function findPersonalExpiringSoon(DateTimeInterface $now, DateTimeInterface $before): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user IS NOT NULL')
            ->andWhere('p.isActive = true')
            ->andWhere('p.expiresAt IS NOT NULL')
            ->andWhere('p.expiresAt > :now')
            ->andWhere('p.expiresAt <= :before')
            ->andWhere('SIZE(p.usages) = 0')
            ->setParameter('now', $now)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * Personal promo codes (bound to a user), unused, created since the given instant.
     * Feeds app:marketing:promo-code-offer.
     *
     * @return list<PromoCode>
     */
    public function findPersonalRecentlyCreated(DateTimeInterface $since): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user IS NOT NULL')
            ->andWhere('p.createdAt >= :since')
            ->andWhere('SIZE(p.usages) = 0')
            ->setParameter('since', $since)
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * The soonest-expiring unused personal promo code of the given user, if any.
     * Feeds app:marketing:inactivity-reminder.
     */
    public function findUnusedPersonalFor(User $user, DateTimeInterface $now): ?PromoCode
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.isActive = true')
            ->andWhere('SIZE(p.usages) = 0')
            ->andWhere('p.expiresAt IS NULL OR p.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('now', $now)
            ->orderBy('p.expiresAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    //    /**
    //     * @return PromoCode[] Returns an array of PromoCode objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('p.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?PromoCode
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}