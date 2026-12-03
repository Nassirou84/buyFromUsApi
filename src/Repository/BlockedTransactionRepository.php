<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BlockedTransaction;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\BlockedTransactionStatusEnum;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BlockedTransaction>
 */
class BlockedTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BlockedTransaction::class);
    }

    /**
     * Pending, not yet expired requests waiting for a trusted device, newest first.
     *
     * @return list<BlockedTransaction>
     */
    public function findPendingForUser(User $user): array
    {
        /** @var list<BlockedTransaction> */
        return $this->createQueryBuilder('b')
            ->andWhere('b.user = :user')
            ->andWhere('b.status = :status')
            ->andWhere('b.expiresAt > :now')
            ->setParameter('user', $user)
            ->setParameter('status', BlockedTransactionStatusEnum::PENDING)
            ->setParameter('now', new DateTimeImmutable())
            ->orderBy('b.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * All still-pending requests raised by one device (expired ones included, so a decision
     * closes them all).
     *
     * @return list<BlockedTransaction>
     */
    public function findPendingForDevice(TrustedDevice $device): array
    {
        /** @var list<BlockedTransaction> */
        return $this->createQueryBuilder('b')
            ->andWhere('b.device = :device')
            ->andWhere('b.status = :status')
            ->setParameter('device', $device)
            ->setParameter('status', BlockedTransactionStatusEnum::PENDING)
            ->getQuery()
            ->getResult();
    }

    /**
     * A recent pending request for the same device and basket, so retrying a blocked payment
     * does not pile up identical requests (and notifications).
     */
    public function findRecentPendingDuplicate(TrustedDevice $device, ?string $basketUid, DateTimeImmutable $since): ?BlockedTransaction
    {
        $qb = $this->createQueryBuilder('b')
            ->andWhere('b.device = :device')
            ->andWhere('b.status = :status')
            ->andWhere('b.createdAt >= :since')
            ->andWhere('b.expiresAt > :now')
            ->setParameter('device', $device)
            ->setParameter('status', BlockedTransactionStatusEnum::PENDING)
            ->setParameter('since', $since)
            ->setParameter('now', new DateTimeImmutable())
            ->orderBy('b.createdAt', 'DESC')
            ->setMaxResults(1);

        if (null === $basketUid) {
            $qb->andWhere('b.basketUid IS NULL');
        } else {
            $qb->andWhere('b.basketUid = :basket')->setParameter('basket', $basketUid);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }
}
