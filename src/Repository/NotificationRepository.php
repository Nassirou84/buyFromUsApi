<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Notification;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Notification>
 */
class NotificationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notification::class);
    }

    /**
     * @return list<Notification>
     */
    public function findUnreadForSubject(User $user, string $subjectType, string $subjectUid): array
    {
        /** @var list<Notification> */
        return $this->createQueryBuilder('n')
            ->andWhere('n.recipient = :user')
            ->andWhere('n.subjectType = :type')
            ->andWhere('n.subjectUid = :uid')
            ->andWhere('n.readAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('type', $subjectType)
            ->setParameter('uid', $subjectUid)
            ->getQuery()
            ->getResult();
    }
}
