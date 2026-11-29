<?php

declare(strict_types=1);

namespace App\Controller;

use App\EventListener\RouteRateLimitListener;
use App\Service\BasketService;
use App\Service\GuestBasketService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('api/guest', name: 'app_guest_action')]
final class GuestActionController extends AbstractController
{
    #[Route('/basket', name: 'app_guest_action_create_or_retrieve', methods: ['GET', 'OPTIONS'])]
    public function createOrRetrieve(
        Request $request,
        GuestBasketService $guestBasketService,
        BasketService $basketService,
        RateLimiterFactoryInterface $guestBasketCreateLimiter,
    ): Response {
        if ($request->isMethod('OPTIONS')) {
            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        }

        $basket = $guestBasketService->findBasket($request->cookies->get(GuestBasketService::COOKIE_NAME));
        if (null === $basket) {
            // Only creating a basket row is throttled here (a browser keeps its cookie
            // after the first one); every call is also capped by RouteRateLimitListener.
            $limit = $guestBasketCreateLimiter->create('ip_' . RouteRateLimitListener::clientIp($request))->consume();
            if (!$limit->isAccepted()) {
                return RouteRateLimitListener::tooManyRequests($limit->getRetryAfter());
            }
            $basket = $guestBasketService->createBasket();
        }

        $cookie = $guestBasketService->createCookie($basket->getUid());

        $response = new JsonResponse($basketService->normalizeWithTotal($basket));

        $response->headers->setCookie($cookie);
        return $response;
    }
}
