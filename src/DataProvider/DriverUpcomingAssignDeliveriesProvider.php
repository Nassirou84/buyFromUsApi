<?php

declare(strict_types=1);

namespace App\DataProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use Symfony\Bundle\SecurityBundle\Security;

class DriverUpcomingAssignDeliveriesProvider implements ProviderInterface
{
    public function __construct(
        private AssignDeliveryRepository $assignDeliveryRepository,
        private Security $security,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $driver = $this->security->getUser();
        if (!$driver instanceof User) {
            return [];
        }

        return $this->assignDeliveryRepository->findUpcomingForDriver($driver);
    }
}
