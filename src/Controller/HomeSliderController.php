<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\HomeSliderService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public: the homepage slider of the storefront (/api/home-slider/web) or of the mobile app (/api/home-slider/mobile).
 */
final class HomeSliderController extends AbstractController
{
    private const CACHE_SECONDS = 60;

    /**
     * => {"platform", "mode", "title", "intervalSeconds", "slides": [...]}; no slides while the slider is off.
     * A slide is {"type": "product", id, uid, slug, title, imageUrl, price, regularPrice, deal},
     * {"type": "deal", id, slug, title, description, imageUrl, color, endsAt, productCount} or
     * {"type": "collection", id, title, description, imageUrl, color, productCount}.
     */
    #[Route('/api/home-slider/{platform}', name: 'app_home_slider', methods: ['GET'], requirements: ['platform' => 'web|mobile'])]
    public function show(string $platform, HomeSliderService $sliderService): JsonResponse
    {
        $response = new JsonResponse($sliderService->publicView($sliderService->get($platform)));
        $response->setPublic();
        $response->setMaxAge(self::CACHE_SECONDS);

        return $response;
    }
}
