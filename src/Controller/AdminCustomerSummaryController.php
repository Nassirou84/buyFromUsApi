<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\CustomerSummaryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminCustomerSummaryController extends AbstractController
{
    /**
     * Figures for the cards above the admin customer list: customer count, new sign-ups, average basket and
     * repeat rate. Computed at most once every five minutes (CustomerSummaryService::CACHE_TTL), so the values
     * can be up to five minutes old.
     */
    #[Route('/api/admin/customers/summary', name: 'app_admin_customers_summary', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function summary(CustomerSummaryService $summaryService): JsonResponse
    {
        return new JsonResponse($summaryService->getSummary());
    }
}
