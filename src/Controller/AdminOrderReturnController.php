<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\OrderRepository;
use App\Service\ProductReturnNotifier;
use App\Service\ProductReturnService;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const DATE_ATOM;

/**
 * An admin opens a return on a customer's behalf (phone, walk-in), with the same rules and the same
 * customer email as the storefront return form. The admin is recorded on the return.
 */
#[Route('/api/admin/orders/{uid}')]
#[IsGranted('ROLE_ADMIN')]
final class AdminOrderReturnController extends AbstractController
{
    /** Whether a return can be opened on the order (delivered, within the window) and what's left to return. */
    #[Route('/return-eligibility', name: 'app_admin_order_return_eligibility', methods: ['GET'])]
    public function eligibility(string $uid, OrderRepository $orderRepository, ProductReturnService $productReturnService): JsonResponse
    {
        $order = $orderRepository->findOneBy(['uid' => $uid]);
        if (!$order) {
            return new JsonResponse(['error' => 'order_not_found'], Response::HTTP_NOT_FOUND);
        }

        $eligibility = $productReturnService->getReturnEligibility($order);
        $eligibility['deliveredAt'] = $eligibility['deliveredAt']?->format(DATE_ATOM);
        $eligibility['returnWindowEndsAt'] = $eligibility['returnWindowEndsAt']?->format(DATE_ATOM);

        return new JsonResponse($eligibility);
    }

    /**
     * Same body as POST /api/product-returns/initiate, without the order number (it's in the URL):
     * {"email", "resolution": "credit"|"refund", "message"?, "items": [{"itemId", "quantity", "reason"}]}.
     */
    #[Route('/returns', name: 'app_admin_order_create_return', methods: ['POST'])]
    public function create(
        string $uid,
        Request $request,
        ProductReturnService $productReturnService,
        ProductReturnNotifier $productReturnNotifier,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $requestData = json_decode($request->getContent(), true);
        if (!is_array($requestData)) {
            return new JsonResponse(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }
        $requestData['orderNumber'] = $uid;

        try {
            $return = $productReturnService->initiateReturn($requestData, $user);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->getMessage() === 'order_not_found' ? Response::HTTP_NOT_FOUND : Response::HTTP_BAD_REQUEST);
        }

        $items = $productReturnNotifier->notifyInitiated($return);

        return new JsonResponse([
            'success' => true,
            'returnUid' => $return->getUid(),
            'status' => $return->getStatus(),
            'email' => $return->getEmail(),
            'refundType' => $return->getRefundtype(),
            'additionalDetails' => $return->getAdditionalDetails(),
            'items' => $items,
            'createdBy' => $user->getFullName(),
        ], Response::HTTP_CREATED);
    }
}
