<?php

declare(strict_types=1);

namespace App\DataProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\AssignDelivery;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use Symfony\Bundle\SecurityBundle\Security;

use const PHP_INT_MAX;

class DriverTodayAssignDeliveriesProvider implements ProviderInterface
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

        $assignDeliveries = $this->assignDeliveryRepository->findTodayForDriver($driver);

        // Once the driver has agreed an itinerary (DriverActionsController::startBatch), show
        // the deliveries in that agreed order; otherwise leave them in the repository's default
        // order (by scheduledFor).
        $hasItinary = false;
        foreach ($assignDeliveries as $assignDelivery) {
            if (null !== $assignDelivery->getItinaryId()) {
                $hasItinary = true;
                break;
            }
        }

        if (!$hasItinary) {
            return $assignDeliveries;
        }

        usort(
            $assignDeliveries,
            static fn (AssignDelivery $a, AssignDelivery $b): int => ($a->getDeliveryOrder() ?? PHP_INT_MAX) <=> ($b->getDeliveryOrder() ?? PHP_INT_MAX),
        );

        return $assignDeliveries;
    }
}
