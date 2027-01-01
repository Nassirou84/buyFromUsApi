<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\ProductReturnItemRepository;
use App\Repository\ProductReturnRepository;
use App\Repository\UserRepository;
use App\Service\ProductReturnNotifier;
use App\Service\ProductReturnService;
use DateTime;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;

use function in_array;
use function is_array;
use function is_string;

#[Route('api/product-returns')]
final class ProductReturnController extends AbstractController
{
    #[Route('/initiate', name: 'app_product_return', methods: ['POST'])]
    public function initiate(
        Request $request,
        ProductReturnService $productReturnService,
        #[Target('product_return')]
        RateLimiterFactoryInterface $rateLimiter,
        ProductReturnNotifier $productReturnNotifier,
    ): JsonResponse {
        $requestData = json_decode($request->getContent(), true);

        if (!$requestData) {
            return new JsonResponse([
                'error' => 'invalid_json',
            ], 400);
        }

        $limiter = $rateLimiter->create($request->getClientIp());
        if (!$limiter->consume(1)->isAccepted()) {
            return new JsonResponse([
                'error' => 'rate_limit_exceeded',
            ], 429);
        }

        try {
            $return = $productReturnService->initiateReturn($requestData);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse([
                'error' => $e->getMessage(),
            ], 400);
        }

        $items = $productReturnNotifier->notifyInitiated($return);

        return new JsonResponse([
            'success' => true,
            'message' => 'Product return initiated successfully.',
            'returnUid' => $return->getUid(),
            'status' => $return->getStatus(),
            'email' => $return->getEmail(),
            'refundType' => $return->getRefundtype(),
            'additionalDetails' => $return->getAdditionalDetails(),
            'items' => $items,
        ]);
    }

    /**
     * Returns the whole return (items + their products) normalized for display.
     *
     * Public access: the return `uid` is the unguessable token that identifies it, mirroring
     * the public, rate-limited initiate endpoint used by customers without an account.
     */
    #[Route('/uid/{uid}', name: 'app_product_return_by_uid', methods: ['GET'])]
    public function getByUid(
        string $uid,
        ProductReturnRepository $productReturnRepository,
        SerializerInterface $serializer,
    ): JsonResponse {
        $return = $productReturnRepository->findOneBy(['uid' => $uid]);

        $user = $this->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_DRIVER', $user->getRoles(), true) && !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (!$return) {
            return new JsonResponse(['error' => 'return_not_found'], Response::HTTP_NOT_FOUND);
        }

        // Refund (gateway) details and the completing admin are for admins only, not drivers.
        $groups = in_array('ROLE_ADMIN', $user->getRoles(), true)
            ? ['product_return:read', 'product_return:read:admin']
            : ['product_return:read'];
        $data = $serializer->serialize($return, 'json', ['groups' => $groups]);

        return new JsonResponse($data, Response::HTTP_OK, [], true);
    }

    #[Route('/uid/{uid}/item/{itemId}/condition', name: 'app_product_return_update_item_status', methods: ['PATCH'])]
    public function updateReturnItemStatus(
        string $uid,
        int $itemId,
        Request $request,
        ProductReturnRepository $productReturnRepository,
        ProductReturnItemRepository $productReturnItemRepository,
        ProductReturnService $productReturnService,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $return = $productReturnRepository->findOneBy(['uid' => $uid]);
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (!$return) {
            return new JsonResponse(['error' => 'return_not_found'], Response::HTTP_NOT_FOUND);
        }

        $item = $productReturnItemRepository->findOneBy(['id' => $itemId, 'productReturn' => $return]);
        if (!$item) {
            return new JsonResponse(['error' => 'item_not_found'], Response::HTTP_NOT_FOUND);
        }

        $condition = $data['condition'] ?? null;
        if (null === $condition) {
            return new JsonResponse(['error' => 'condition_required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $item = $productReturnService->updateReturnItemStatus($item, ['condition' => $condition, 'controls' => $data['controls'] ?? []], $user);
        } catch (LogicException $e) {
            // return_items_not_verified: the items must be checked before inspection starts.
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['success' => true, 'item' => $item]);
    }

    #[Route('/uid/{uid}/add-note', name: 'app_product_return_add_note', methods: ['POST'])]
    public function addReturnNote(
        string $uid,
        Request $request,
        ProductReturnRepository $productReturnRepository,
        ProductReturnService $productReturnService,
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $return = $productReturnRepository->findOneBy(['uid' => $uid]);
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        if (!$return) {
            return new JsonResponse(['error' => 'return_not_found'], Response::HTTP_NOT_FOUND);
        }

        $note = $data['note'] ?? null;
        if (null === $note) {
            return new JsonResponse(['error' => 'note_required'], Response::HTTP_BAD_REQUEST);
        }

        $productReturnService->addReturnNote($return, $note);

        return new JsonResponse(['success' => true]);
    }

    #[Route('/item/{itemId}/approve', name: 'app_product_return_approve_item', methods: ['POST'])]
    public function approveReturnItem(
        int $itemId,
        ProductReturnItemRepository $productReturnItemRepository,
        ProductReturnService $productReturnService,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $item = $productReturnItemRepository->find($itemId);
        if (!$item) {
            return new JsonResponse(['error' => 'item_not_found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $productReturnService->approveReturnItem($item, $user);
        } catch (LogicException $e) {
            // return_items_not_verified
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['success' => true]);
    }

    #[Route('/item/{itemId}/reject', name: 'app_product_return_reject_item', methods: ['POST'])]
    public function rejectReturnItem(
        int $itemId,
        ProductReturnItemRepository $productReturnItemRepository,
        ProductReturnService $productReturnService,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $item = $productReturnItemRepository->find($itemId);
        if (!$item) {
            return new JsonResponse(['error' => 'item_not_found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $productReturnService->rejectReturnItem($item, $user);
        } catch (LogicException $e) {
            // return_items_not_verified
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['success' => true]);
    }

    #[Route('/item/{itemId}/send-back', name: 'app_product_return_send_back_item', methods: ['POST'])]
    public function sendBackReturnItem(
        int $itemId,
        Request $request,
        ProductReturnItemRepository $productReturnItemRepository,
        ProductReturnService $productReturnService,
        UserRepository $userRepository,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $item = $productReturnItemRepository->find($itemId);
        if (!$item) {
            return new JsonResponse(['error' => 'item_not_found'], Response::HTTP_NOT_FOUND);
        }

        $requestData = json_decode($request->getContent(), true);
        $driverId = is_array($requestData) ? ($requestData['driver_id'] ?? null) : null;
        $driver = $driverId ? $userRepository->find($driverId) : null;
        if (!$driver) {
            return new JsonResponse(['error' => 'driver_not_found'], Response::HTTP_NOT_FOUND);
        }
        if (!in_array(User::ROLE_DRIVER, $driver->getRoles(), true)) {
            return new JsonResponse(['error' => 'user_is_not_driver'], Response::HTTP_BAD_REQUEST);
        }

        $redeliveryDate = $requestData['redelivery_date'] ?? null;
        if (!is_string($redeliveryDate) || '' === trim($redeliveryDate)) {
            return new JsonResponse(['error' => 'redelivery_date_is_required'], Response::HTTP_BAD_REQUEST);
        }
        $scheduledRedeliveryAt = DateTime::createFromFormat('Y-m-d', $redeliveryDate);
        if (!$scheduledRedeliveryAt) {
            return new JsonResponse(['error' => 'invalid_redelivery_date'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $productReturnService->sendBackReturnItem($item, $driver, $scheduledRedeliveryAt);
        } catch (LogicException $e) {
            // item_not_collected / item_not_rejected / item_already_sent_back
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * The customer brought the parcel to the facility: the admin enters each item's serial number
     * (or confirms an item without one) and the return is marked collected when all of them match.
     * Body: {"items": [{"id": <return item id>, "serialNumber": "..."} | {"id": ..., "received": true}]}
     */
    #[Route('/{uid}/collect-at-facility', name: 'app_product_return_collect_at_facility', methods: ['POST'])]
    public function collectAtFacility(
        string $uid,
        Request $request,
        ProductReturnRepository $productReturnRepository,
        ProductReturnService $productReturnService,
        SerializerInterface $serializer,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $return = $productReturnRepository->findOneBy(['uid' => $uid]);
        if (!$return) {
            return new JsonResponse(['error' => 'return_not_found'], Response::HTTP_NOT_FOUND);
        }

        $requestData = json_decode($request->getContent(), true);
        try {
            $productReturn = $productReturnService->collectAtFacility($return, is_array($requestData) ? ($requestData['items'] ?? null) : null, $user);
        } catch (InvalidArgumentException $e) {
            // return_items_check_required / serial_number_mismatch / item_not_received: fix and retry.
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (LogicException $e) {
            // return_cannot_be_marked_collected
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        $data = $serializer->serialize($productReturn, 'json', ['groups' => ['product_return:read', 'product_return:read:admin']]);

        return new JsonResponse([
            'success' => true,
            'productReturn' => json_decode($data, true),
        ]);
    }

    /**
     * A driver brought the parcel back: before inspection starts, the admin scans or types each
     * item's serial number (or confirms an item without one). Same body and checks as
     * collect-at-facility; the return stays collected and the check is recorded.
     */
    #[Route('/{uid}/verify-items', name: 'app_product_return_verify_items', methods: ['POST'])]
    public function verifyCollectedItems(
        string $uid,
        Request $request,
        ProductReturnRepository $productReturnRepository,
        ProductReturnService $productReturnService,
        SerializerInterface $serializer,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $return = $productReturnRepository->findOneBy(['uid' => $uid]);
        if (!$return) {
            return new JsonResponse(['error' => 'return_not_found'], Response::HTTP_NOT_FOUND);
        }

        $requestData = json_decode($request->getContent(), true);
        try {
            $productReturn = $productReturnService->verifyCollectedItems($return, is_array($requestData) ? ($requestData['items'] ?? null) : null, $user);
        } catch (InvalidArgumentException $e) {
            // return_items_check_required / serial_number_mismatch / item_not_received: fix and retry.
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (LogicException $e) {
            // return_not_collected / return_items_already_verified
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        $data = $serializer->serialize($productReturn, 'json', ['groups' => ['product_return:read', 'product_return:read:admin']]);

        return new JsonResponse([
            'success' => true,
            'productReturn' => json_decode($data, true),
        ]);
    }

    #[Route('/{uid}/complete', name: 'app_product_return_complete_return', methods: ['POST'])]
    public function refundAndCloseReturn(
        string $uid,
        ProductReturnRepository $productReturnRepository,
        ProductReturnService $productReturnService,
        SerializerInterface $serializer,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        if (!in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return new JsonResponse(['error' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }

        $return = $productReturnRepository->findOneBy(['uid' => $uid]);
        if (!$return) {
            return new JsonResponse(['error' => 'return_not_found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $productReturn = $productReturnService->completeReturn($return, $user);
        } catch (LogicException $e) {
            // Not allowed in the current state; nothing was refunded.
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (RuntimeException $e) {
            // refund_rejected / refund_outcome_unknown: the attempt is recorded on the Refund.
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        $data = $serializer->serialize($productReturn, 'json', ['groups' => ['product_return:read', 'product_return:read:admin']]);

        return new JsonResponse([
            'success' => true,
            'productReturn' => json_decode($data, true),
        ]);
    }
}
