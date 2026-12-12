<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\HomeSlider;
use App\Entity\User;
use App\Service\HomeSliderService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function array_map;
use function is_array;

/**
 * Admin only: the homepage sliders of the storefront (web) and the mobile app (mobile), each set up on its own.
 */
#[Route('api/admin/home-sliders')]
#[IsGranted('ROLE_ADMIN')]
final class AdminHomeSliderController extends AbstractController
{
    public function __construct(private readonly HomeSliderService $sliderService)
    {
    }

    /** => {"sliders": [{platform: "web", ...}, {platform: "mobile", ...}]} */
    #[Route('', name: 'app_admin_home_sliders', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse([
            'sliders' => array_map(
                fn (string $platform): array => $this->sliderService->adminView($this->sliderService->get($platform)),
                HomeSlider::PLATFORMS,
            ),
        ]);
    }

    /**
     * {"mode": "products"|"deals"|"collections", "isActive": bool, "title": ?string, "intervalSeconds": 3-15,
     *  "itemIds": [ids in slide order]} => the saved slider; 400/422 {"error": ...}.
     */
    #[Route('/{platform}', name: 'app_admin_home_slider_save', methods: ['PUT'], requirements: ['platform' => 'web|mobile'])]
    public function save(string $platform, Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return new JsonResponse(['error' => 'invalid_body'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $slider = $this->sliderService->get($platform);
        $user = $this->getUser();
        $refused = $this->sliderService->save($slider, $body, $user instanceof User ? $user : null);
        if (null !== $refused) {
            return new JsonResponse($refused, JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse($this->sliderService->adminView($slider));
    }
}
