<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\DeliveryFleetSummaryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

use function array_intersect;
use function count;

final class AdminDeliveryFleetSummaryController extends AbstractController
{
    /**
     * Figures for the delivery fleet page: drivers on the road, open runs, the dispatch queue and delivery
     * performance. Same access as the dispatch endpoints (super admin or operator). Computed at most once every
     * five minutes (DeliveryFleetSummaryService::CACHE_TTL), so the values can be up to five minutes old.
     */
    #[Route('/api/admin/delivery-fleet/summary', name: 'app_admin_delivery_fleet_summary', methods: ['GET'])]
    public function summary(DeliveryFleetSummaryService $summaryService): JsonResponse
    {
        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'user_not_authenticated'], 401);
        }
        if (0 === count(array_intersect([User::ROLE_SUPER_ADMIN, User::ROLE_OPERATOR], $user->getRoles()))) {
            return new JsonResponse(['error' => 'access_denied'], JsonResponse::HTTP_FORBIDDEN);
        }

        return new JsonResponse($summaryService->getSummary());
    }
}
