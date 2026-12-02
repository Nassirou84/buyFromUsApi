<?php

declare(strict_types=1);

namespace App\Controller;

use App\EventListener\RouteRateLimitListener;
use App\Repository\BasketItemRepository;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use App\Repository\ProductRepository;
use App\Repository\WishlistRepository;
use App\Service\BasketService;
use App\Service\GuestBasketService;
use App\Service\WishlistService;
use App\Service\RelatedProductService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

use function is_int;

#[Route('api/basket')]
final class BasketController extends AbstractController
{
    #[Route('/add', name: 'app_add_to_basket', methods: ['POST'])]
    public function addToBasket(
        Request $request,
        BasketService $basketService,
        ProductRepository $productRepository,
        GuestBasketService $guestBasketService,
        RateLimiterFactoryInterface $guestBasketCreateLimiter,
        RelatedProductService $relatedProductService,
    ): JsonResponse {
        $user = $this->getUser();
        $params = json_decode($request->getContent(), true);
        $productId = $params['productId'] ?? null;
        if (!$productId) {
            return $this->json(['success' => false, 'error' => 'ID du produit manquant.'], 400);
        }
        $product = $productRepository->find($productId);
        if (!$product) {
            return $this->json(['success' => false, 'error' => 'Produit non trouvé.'], 404);
        }
        $variant = $params['variant'] ?? null;
        if ('' === $variant || [] === $variant) {
            $variant = null;
        }
        if (null !== $variant) {
            // Store the product's own variant object, never the client-supplied one.
            $variant = is_array($variant) ? $product->findVariant($variant) : null;
            if (null === $variant) {
                return $this->json(['success' => false, 'error' => 'Variante invalide.'], 400);
            }
        }
        // Products the admin marked as sold by size need one of their sizeOptions; any other product ignores it.
        $size = null;
        if ($product->requiresSize()) {
            if (null === ($params['size'] ?? null) || '' === $params['size']) {
                return $this->json(['success' => false, 'error' => 'Veuillez choisir une taille.', 'code' => 'size_required'], 400);
            }
            $size = $product->resolveSize($params['size']);
            if (null === $size) {
                return $this->json(['success' => false, 'error' => 'Taille invalide.', 'code' => 'size_invalid'], 400);
            }
        }
        $quantity = $params['quantity'] ?? 1;
        // Set by the storefront when the product is added from the "often bought together" modal
        $isFromRelated = true === ($params['isFromRelated'] ?? false);
        if (!$user instanceof \App\Entity\User) {
            // First add from a browser with no basket yet (or a stale cookie): create
            // the basket here and hand its cookie back, or the item would be lost.
            $basket = $guestBasketService->findBasket($request->cookies->get(GuestBasketService::COOKIE_NAME));
            $isNewBasket = null === $basket;
            if ($isNewBasket) {
                $limit = $guestBasketCreateLimiter->create('ip_' . RouteRateLimitListener::clientIp($request))->consume();
                if (!$limit->isAccepted()) {
                    return RouteRateLimitListener::tooManyRequests($limit->getRetryAfter());
                }
                $basket = $guestBasketService->createBasket();
            }

            $basketItem = $guestBasketService->addToBasket($product, $basket->getUid(), $quantity, $variant, $isFromRelated, $size);
            $response = $this->json([
                'success' => true,
                'message' => 'Ajouté au panier',
                'basketItem' => $basketItem,
                'relatedItems' => $relatedProductService->getRelatedProducts($product),
            ], 200, [], ['groups' => ['basket:read']]);
            if ($isNewBasket) {
                $response->headers->setCookie($guestBasketService->createCookie($basket->getUid()));
            }

            return $response;
        }

        $basketItem = $basketService->addToBasket($user, $product, $quantity, $variant, $isFromRelated, $size);

        $relatedItems = $relatedProductService->getRelatedProducts($product);

        return $this->json([
            'success' => true,
            'message' => 'Ajouté au panier',
            'basketItem' => $basketItem,
            'relatedItems' => $relatedItems,
        ], 200, [], ['groups' => ['basket:read']]);
    }

    #[Route('/merge-guest-basket', name: 'app_merge_guest_basket', methods: ['POST'])]
    public function mergeGuestBasket(
        GuestBasketService $guestBasketService,
        Request $request,
        NormalizerInterface $objectNormalizer,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            return $this->json(['success' => false, 'error' => 'Utilisateur non authentifié.'], 401);
        }
        $guestBasketUid = $request->cookies->get('guest_basket_uid')
            ?? null;

        if (!$guestBasketUid) {
            return $this->json(['success' => false, 'error' => 'Panier invité introuvable.'], 404);
        }

        $basket = $guestBasketService->mergeGuestBasketIntoUserBasket($guestBasketUid, $user);

        $normalizedBasket = $objectNormalizer->normalize($basket, null, [
            'groups' => ['basket:read']
        ]);

        $response = new JsonResponse(
            [
                'success' => true,
                'message' => 'Panier invité fusionné avec succès',
                'basket' => $normalizedBasket
            ]
        );
        return $response;
    }

    #[Route('/remove/{basketItemId}', name: 'app_remove_from_basket', methods: ['POST'])]
    public function removeFromBasket(
        int $basketItemId,
        BasketService $basketService,
        BasketItemRepository $basketItemRepository,
        GuestBasketService $guestBasketService,
        Request $request,
    ): JsonResponse {
        $user = $this->getUser();
        $basketItem = $basketItemRepository->find($basketItemId);
        if (!$basketItem) {
            return $this->json(['success' => false, 'error' => 'Élément du panier non trouvé.'], 404);
        }

        if (!$user instanceof \App\Entity\User) {
            $guestBasketUid = $request->cookies->get('guest_basket_uid')
                ?? null;
            $guestBasketService->removeFromBasket($guestBasketUid, $basketItem);
            return $this->json(['success' => true, 'message' => 'Élément retiré du panier'], 200);
        }

        $basketService->removeFromBasket($user, $basketItem);
        return $this->json(['success' => true, 'message' => 'Élément retiré du panier'], 200);
    }

    #[Route('/update-quantity/{basketItemId}', name: 'app_update_basket_item_quantity', methods: ['POST'])]
    public function updateBasketItemQuantity(
        int $basketItemId,
        BasketItemRepository $basketItemRepository,
        Request $request,
        BasketService $basketService,
        GuestBasketService $guestBasketService,
    ): JsonResponse {
        $user = $this->getUser();
        $params = json_decode($request->getContent(), true);
        $newQuantity = $params['quantity'] ?? null;

        if (null === $newQuantity || !is_int($newQuantity) || $newQuantity < 1) {
            return $this->json(['success' => false, 'error' => 'Quantité invalide.'], 400);
        }
        $basketItem = $basketItemRepository->find($basketItemId);
        if (!$basketItem) {
            return $this->json(['success' => false, 'error' => 'Élément du panier non trouvé.'], 404);

        }

        if (!$user instanceof \App\Entity\User) {
            $guestBasketUid = $request->cookies->get('guest_basket_uid')
                ?? null;
            $basketItem = $guestBasketService->updateBasketItemQuantity($guestBasketUid, $basketItem, $newQuantity);
            return $this->json(['success' => true, 'message' => 'Quantité mise à jour', 'newQuantity' => $basketItem->getQuantity()], 200);
        }

        $basketItem = $basketService->updateBasketItemQuantity($user, $basketItem, $newQuantity);

        return $this->json(['success' => true, 'message' => 'Quantité mise à jour', 'newQuantity' => $basketItem->getQuantity()], 200);
    }

    /**
     * Access: the owner of the basket holding the item (logged-in user's basket, or the guest basket from the cookie).
     */
    #[Route('/update-size/{basketItemId}', name: 'app_update_basket_item_size', methods: ['POST'])]
    public function updateBasketItemSize(
        int $basketItemId,
        BasketItemRepository $basketItemRepository,
        Request $request,
        BasketService $basketService,
        GuestBasketService $guestBasketService,
    ): JsonResponse {
        $user = $this->getUser();
        $basket = $user instanceof \App\Entity\User
            ? $user->getBasket()
            : $guestBasketService->findBasket($request->cookies->get(GuestBasketService::COOKIE_NAME));

        $basketItem = $basketItemRepository->find($basketItemId);
        if (null === $basket || null === $basketItem || $basketItem->getBasket() !== $basket) {
            return $this->json(['success' => false, 'error' => 'Élément du panier non trouvé.'], 404);
        }

        $product = $basketItem->getProduct();
        if (null === $product || !$product->requiresSize()) {
            return $this->json(['success' => false, 'error' => 'Ce produit ne se vend pas par taille.', 'code' => 'size_not_supported'], 400);
        }
        $params = json_decode($request->getContent(), true);
        $size = $product->resolveSize(is_array($params) ? ($params['size'] ?? null) : null);
        if (null === $size) {
            return $this->json(['success' => false, 'error' => 'Taille invalide.', 'code' => 'size_invalid'], 400);
        }

        $basketItem = $basketService->changeBasketItemSize($basket, $basketItem, $size);

        return $this->json(['success' => true, 'message' => 'Taille mise à jour', 'basketItem' => $basketItem], 200, [], ['groups' => ['basket:read']]);
    }

    #[Route('/clear', name: 'app_clear_basket', methods: ['POST'])]
    public function clearBasket(
        BasketService $basketService,
        GuestBasketService $guestBasketService,
        Request $request,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            $guestBasketUid = $request->cookies->get('guest_basket_uid')
                ?? null;
            $guestBasketService->clearBasket($guestBasketUid);
            return $this->json(['success' => true, 'message' => 'Panier vidé avec succès'], 200);
        }

        $basketService->clearBasket($user);

        return $this->json(['success' => true, 'message' => 'Panier vidé avec succès'], 200);

    }

    #[Route('/move-to-basket/{wishlistId}', name: 'app_move_wishlist_to_basket', methods: ['POST'])]
    public function moveWishlistToBasket(
        int $wishlistId,
        WishlistService $wishlistService,
        WishlistRepository $wishlistRepository,
        GuestBasketService $guestBasketService,
        Request $request,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            $guestBasketUid = $request->cookies->get('guest_basket_uid')
                ?? null;
            $guestBasketService->moveWishlistToBasket($guestBasketUid, $wishlistRepository->find($wishlistId));
            return $this->json(['success' => true, 'message' => 'Élément déplacé vers le panier'], 200);
        }

        $wishlist = $wishlistRepository->find($wishlistId);
        if (!$wishlist) {
            return $this->json(['success' => false, 'error' => 'Élément de la liste de souhaits non trouvé.'], 404);
        }

        try {
            $wishlistService->moveWishlistToBasket($wishlist);

            return $this->json(['success' => true, 'message' => 'Élément déplacé vers le panier'], 200);
        } catch (\Exception $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], 400);
        }
    }
}