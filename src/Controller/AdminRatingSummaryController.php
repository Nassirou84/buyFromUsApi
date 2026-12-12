<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\RatingSummaryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AdminRatingSummaryController extends AbstractController
{
    /**
     * Figures for the cards above the admin ratings list: average rating, ratings waiting for moderation,
     * new ratings and the star breakdown. Computed at most once every five minutes
     * (RatingSummaryService::CACHE_TTL), so the values can be up to five minutes old.
     */
    #[Route('/api/admin/ratings/summary', name: 'app_admin_ratings_summary', methods: ['GET'], priority: 1)]
    #[IsGranted('ROLE_ADMIN')]
    public function summary(RatingSummaryService $summaryService): JsonResponse
    {
        return new JsonResponse($summaryService->getSummary());
    }
}
