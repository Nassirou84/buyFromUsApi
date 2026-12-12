<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\ProductReturnSummaryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminProductReturnSummaryController extends AbstractController
{
    /**
     * Figures for the cards above the admin returns queue: open returns, returns waiting for inspection,
     * money given back today and the 30-day return rate. Computed at most once every five minutes
     * (ProductReturnSummaryService::CACHE_TTL), so the values can be up to five minutes old.
     */
    #[Route('/api/admin/product-returns/summary', name: 'app_admin_product_returns_summary', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function summary(ProductReturnSummaryService $summaryService): JsonResponse
    {
        return new JsonResponse($summaryService->getSummary());
    }
}
