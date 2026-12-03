<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\TrustedDeviceStatusEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TrustedDevice>
 */
class TrustedDeviceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrustedDevice::class);
    }

    public function findOneByUserAndKeyId(User $user, string $keyId): ?TrustedDevice
    {
        return $this->findOneBy(['user' => $user, 'keyId' => $keyId]);
    }

    /**
     * Any row holding this key, whatever the account: used to read the stored public key
     * when verifying a signature before we know which user the request is for (login).
     */
    public function findAnyByKeyId(string $keyId): ?TrustedDevice
    {
        return $this->findOneBy(['keyId' => $keyId]);
    }

    /**
     * Legacy fingerprint-only trusted row for this browser, which a key can be attached to.
     */
    public function findLegacyTrusted(User $user, string $hashedVisitorId): ?TrustedDevice
    {
        return $this->createQueryBuilder('d')
            ->andWhere('d.user = :user')
            ->andWhere('d.visitorId = :visitor')
            ->andWhere('d.keyId IS NULL')
            ->andWhere('d.status = :trusted')
            ->setParameter('user', $user)
            ->setParameter('visitor', $hashedVisitorId)
            ->setParameter('trusted', TrustedDeviceStatusEnum::TRUSTED)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Whether the user has at least one trusted device that holds a key, i.e. one that can
     * approve or deny other devices.
     */
    public function hasTrustedKeyBoundDevice(User $user): bool
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.user = :user')
            ->andWhere('d.keyId IS NOT NULL')
            ->andWhere('d.status = :trusted')
            ->setParameter('user', $user)
            ->setParameter('trusted', TrustedDeviceStatusEnum::TRUSTED)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * Whether the device key is revoked for the account with this email (the JWT `username`):
     * a revoked device's access token stops working at once, not when it expires.
     */
    public function isRevokedForEmail(string $keyId, string $email): bool
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->join('d.user', 'u')
            ->andWhere('d.keyId = :key')
            ->andWhere('u.email = :email')
            ->andWhere('d.status = :revoked')
            ->setParameter('key', $keyId)
            ->setParameter('email', $email)
            ->setParameter('revoked', TrustedDeviceStatusEnum::REVOKED)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function findOneByBlockToken(User $user, string $tokenHash): ?TrustedDevice
    {
        return $this->findOneBy(['user' => $user, 'blockTokenHash' => $tokenHash]);
    }

    /**
     * @return list<TrustedDevice>
     */
    public function findForUser(User $user): array
    {
        /** @var list<TrustedDevice> */
        return $this->createQueryBuilder('d')
            ->andWhere('d.user = :user')
            ->setParameter('user', $user)
            ->orderBy('d.lastSeenAt', 'DESC')
            ->addOrderBy('d.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
