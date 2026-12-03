<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\DeviceRecoveryService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

use function is_array;
use function is_string;

/**
 * Support recovery of a customer's devices (manager app, customer page).
 *
 * Access rule: ROLE_ADMIN on every route (checked by denyAccessUnlessGranted). The admin's
 * own session is device-bound like every other session.
 */
#[Route('/api/admin/customers/{customerId}/devices', name: 'api_admin_device_recovery_', requirements: ['customerId' => '\d+'])]
final class AdminDeviceRecoveryController extends AbstractController
{
    public function __construct(
        private DeviceRecoveryService $deviceRecoveryService,
        private UserRepository $userRepository,
    ) {
    }

    /** The customer's devices, their status and past recoveries. */
    #[Route('', name: 'overview', methods: ['GET'])]
    public function overview(int $customerId): JsonResponse
    {
        $this->denyAccessUnlessGranted(User::ROLE_ADMIN);
        $customer = $this->customer($customerId);
        if (null === $customer) {
            return $this->json(['success' => false, 'message' => 'customer_not_found'], 404);
        }

        return $this->json($this->deviceRecoveryService->overview($customer));
    }

    /** Body: last4. Tells whether it matches one of the customer's saved cards. */
    #[Route('/check-card', name: 'check_card', methods: ['POST'])]
    public function checkCard(Request $request, int $customerId): JsonResponse
    {
        $this->denyAccessUnlessGranted(User::ROLE_ADMIN);
        $customer = $this->customer($customerId);
        if (null === $customer) {
            return $this->json(['success' => false, 'message' => 'customer_not_found'], 404);
        }

        $body = $this->body($request);
        $result = $this->deviceRecoveryService->checkCard(
            $this->agent(),
            $customer,
            is_string($body['last4'] ?? null) ? trim($body['last4']) : '',
        );

        return $this->json($result['body'], $result['status']);
    }

    /** Body: pin. Tells whether it matches the customer's recovery PIN (3 wrong answers per day). */
    #[Route('/check-pin', name: 'check_pin', methods: ['POST'])]
    public function checkPin(Request $request, int $customerId): JsonResponse
    {
        $this->denyAccessUnlessGranted(User::ROLE_ADMIN);
        $customer = $this->customer($customerId);
        if (null === $customer) {
            return $this->json(['success' => false, 'message' => 'customer_not_found'], 404);
        }

        $body = $this->body($request);
        $result = $this->deviceRecoveryService->checkPin($customer, is_string($body['pin'] ?? null) ? trim($body['pin']) : '');

        return $this->json($result['body'], $result['status']);
    }

    /** Body: deviceId, cardLast4?, recoveryPin?, phoneVerified, idVerified, lastOrderVerified, note. */
    #[Route('/recovery', name: 'recover', methods: ['POST'])]
    public function recover(Request $request, int $customerId): JsonResponse
    {
        $this->denyAccessUnlessGranted(User::ROLE_ADMIN);
        $customer = $this->customer($customerId);
        if (null === $customer) {
            return $this->json(['success' => false, 'message' => 'customer_not_found'], 404);
        }

        $result = $this->deviceRecoveryService->recover($this->agent(), $customer, $this->body($request));

        return $this->json($result['body'], $result['status']);
    }

    #[Route('/recoveries/{uid}/cancel', name: 'cancel', methods: ['POST'])]
    public function cancel(int $customerId, string $uid): JsonResponse
    {
        $this->denyAccessUnlessGranted(User::ROLE_ADMIN);
        $customer = $this->customer($customerId);
        if (null === $customer) {
            return $this->json(['success' => false, 'message' => 'customer_not_found'], 404);
        }

        $result = $this->deviceRecoveryService->cancel($customer, $uid);

        return $this->json($result['body'], $result['status']);
    }

    private function customer(int $id): ?User
    {
        return $this->userRepository->find($id);
    }

    private function agent(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $data = json_decode((string) $request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
