<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DeviceRecovery;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\DeviceRecoveryStatusEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DeviceRecovery>
 */
class DeviceRecoveryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeviceRecovery::class);
    }

    /**
     * @return list<DeviceRecovery>
     */
    public function findScheduledForDevice(TrustedDevice $device): array
    {
        /** @var list<DeviceRecovery> */
        return $this->findBy(['device' => $device, 'status' => DeviceRecoveryStatusEnum::SCHEDULED]);
    }

    /**
     * @return list<DeviceRecovery>
     */
    public function findForUser(User $user, int $limit = 20): array
    {
        /** @var list<DeviceRecovery> */
        return $this->findBy(['user' => $user], ['createdAt' => 'DESC'], $limit);
    }
}
