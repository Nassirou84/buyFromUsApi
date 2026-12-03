<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\DealCampaign;
use App\Repository\DealCampaignRepository;
use App\Service\DealService;
use DateTimeInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public (no login needed): the deal campaigns running now, for the storefront, and their click counter. Only live, active campaigns are
 * exposed; their products come from the search (GET /api/search/products?deal={slug}).
 */
final class DealController extends AbstractController
{
    private const CACHE_SECONDS = 60;

    /** => {"member": [{"id", "title", "slug", "description", "imageUrl", "color", "startsAt", "endsAt", "productCount"}]} */
    #[Route('/api/deals', name: 'app_deals_live', methods: ['GET'])]
    public function live(DealCampaignRepository $repository): JsonResponse
    {
        return $this->cached(['member' => array_map(self::summary(...), $repository->findLive())]);
    }

    /** 404 unless the campaign is live. */
    #[Route('/api/deals/{slug}', name: 'app_deal_show', methods: ['GET'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function show(string $slug, DealCampaignRepository $repository): JsonResponse
    {
        $campaign = $repository->findOneBy(['slug' => $slug]);
        if (!$campaign instanceof DealCampaign || !$campaign->isLiveAt()) {
            return new JsonResponse(['error' => 'deal_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->cached(self::summary($campaign));
    }

    /**
     * The storefront reports a click on a campaign (card or banner opened). Counted once per visitor per 30 min;
     * always 204 for a live campaign, counted or not. 404 unless the campaign is live.
     */
    #[Route('/api/deals/{slug}/click', name: 'app_deal_click', methods: ['POST'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function click(string $slug, Request $request, DealCampaignRepository $repository, DealService $dealService): Response
    {
        $campaign = $repository->findOneBy(['slug' => $slug]);
        if (!$campaign instanceof DealCampaign || !$campaign->isLiveAt()) {
            return new JsonResponse(['error' => 'deal_not_found'], JsonResponse::HTTP_NOT_FOUND);
        }
        $dealService->recordClick($campaign, $request->getClientIp());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** @return array<string, mixed> */
    private static function summary(DealCampaign $campaign): array
    {
        return [
            'id' => $campaign->getId(),
            'title' => $campaign->getTitle(),
            'slug' => $campaign->getSlug(),
            'description' => $campaign->getDescription(),
            'imageUrl' => $campaign->getImageUrl(),
            'color' => $campaign->getColor(),
            'startsAt' => $campaign->getStartsAt()?->format(DateTimeInterface::ATOM),
            'endsAt' => $campaign->getEndsAt()?->format(DateTimeInterface::ATOM),
            'productCount' => $campaign->getProductCount(),
        ];
    }

    /** @param array<string, mixed> $data */
    private function cached(array $data): JsonResponse
    {
        $response = new JsonResponse($data);
        $response->setPublic();
        $response->setMaxAge(self::CACHE_SECONDS);

        return $response;
    }
}
