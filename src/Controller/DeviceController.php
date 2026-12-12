<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\TrustedDeviceRepository;
use App\Service\DeviceApprovalService;
use App\Service\TrustedDeviceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

use function is_array;
use function is_string;

/**
 * Device binding endpoints.
 *
 * Access rule for every route: an authenticated user (JWT), checked in denyUnlessUser().
 * On top of that, routes that change trust (approve, deny, revoke) need the request to be
 * signed by one of the user's TRUSTED device keys (X-Device-* headers, see
 * DeviceSignatureVerifier); a stolen JWT alone cannot approve a device. The pending list is
 * also only served to a trusted device, since it shows payment details.
 */
#[Route('/api/devices', name: 'api_devices_')]
final class DeviceController extends AbstractController
{
    public function __construct(
        private TrustedDeviceService $trustedDeviceService,
        private DeviceApprovalService $deviceApprovalService,
    ) {
    }

    /** The user's devices. */
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $user = $this->denyUnlessUser();
        $current = $this->trustedDeviceService->findDeviceForRequest($user, $request);

        $devices = array_map(function ($device) use ($current) {
            return $this->deviceApprovalService->deviceSummary($device) + ['current' => $device === $current];
        }, $this->trustedDeviceService->listForUser($user));

        return $this->json(['success' => true, 'devices' => $devices]);
    }

    /**
     * Status of the calling device. Also records it (as pending) if the user is already signed
     * in on a browser that had no key yet. Body (optional): fingerprint, so a browser trusted
     * by fingerprint before keys existed is upgraded instead of becoming pending.
     */
    #[Route('/current', name: 'current', methods: ['POST'])]
    public function current(Request $request): JsonResponse
    {
        $user = $this->denyUnlessUser();
        $body = $this->body($request);

        return $this->json($this->deviceApprovalService->currentDeviceStatus(
            $user,
            $request,
            TrustedDeviceService::fingerprintFrom($body['fingerprint'] ?? null),
        ));
    }

    /** Blocked payments waiting for a decision. Trusted device only. */
    #[Route('/approval-requests', name: 'approval_requests', methods: ['GET'])]
    public function approvalRequests(Request $request): JsonResponse
    {
        $user = $this->denyUnlessUser();
        $device = $this->trustedDeviceService->findDeviceForRequest($user, $request);

        if (null === $device || !$device->isTrusted()) {
            return $this->json(['success' => true, 'requests' => [], 'trusted' => false]);
        }

        $requests = array_map(
            fn ($transaction) => $this->deviceApprovalService->transactionSummary($transaction),
            $this->deviceApprovalService->pendingForUser($user),
        );
        // Devices in their waiting period (email confirmation / support recovery).
        $awaitingTrust = array_map(
            fn ($awaiting) => $this->deviceApprovalService->deviceSummary($awaiting),
            $this->deviceApprovalService->devicesAwaitingTrust($user),
        );

        return $this->json(['success' => true, 'requests' => $requests, 'awaitingTrust' => $awaitingTrust, 'trusted' => true]);
    }

    #[Route('/approval-requests/{uid}/approve', name: 'approve', methods: ['POST'])]
    public function approve(Request $request, string $uid): JsonResponse
    {
        $result = $this->deviceApprovalService->decide($this->denyUnlessUser(), $request, $uid, true);

        return $this->json($result['body'], $result['status']);
    }

    #[Route('/approval-requests/{uid}/deny', name: 'deny', methods: ['POST'])]
    public function deny(Request $request, string $uid): JsonResponse
    {
        $result = $this->deviceApprovalService->decide($this->denyUnlessUser(), $request, $uid, false);

        return $this->json($result['body'], $result['status']);
    }

    /** Revokes another of the user's devices. Trusted device only. */
    #[Route('/{id}/revoke', name: 'revoke', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function revoke(Request $request, int $id, TrustedDeviceRepository $repository): JsonResponse
    {
        $user = $this->denyUnlessUser();
        $device = $repository->find($id);

        if (null === $device || $device->getUser() !== $user) {
            return $this->json(['success' => false, 'message' => 'device_not_found'], 404);
        }

        $result = $this->deviceApprovalService->revokeDevice($user, $request, $device);

        return $this->json($result['body'], $result['status']);
    }

    /**
     * "This wasn't me" link from the alert email (storefront page /user/security/block-device).
     * Body: token. Blocks the device the email was about. The one-time token is the
     * authorization: no trusted device is required, only being signed in as the account it
     * was emailed to.
     */
    #[Route('/block-by-link', name: 'block_by_link', methods: ['POST'])]
    public function blockByLink(Request $request): JsonResponse
    {
        $user = $this->denyUnlessUser();
        $body = $this->body($request);
        $token = is_string($body['token'] ?? null) ? trim($body['token']) : '';
        $result = $this->deviceApprovalService->blockByLink($user, $token);

        return $this->json($result['body'], $result['status']);
    }

    /** Trusts another pending device right away (skips its waiting period). Trusted device only. */
    #[Route('/{id}/approve', name: 'approve_device', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function approveDevice(Request $request, int $id, TrustedDeviceRepository $repository): JsonResponse
    {
        $user = $this->denyUnlessUser();
        $device = $repository->find($id);

        if (null === $device || $device->getUser() !== $user) {
            return $this->json(['success' => false, 'message' => 'device_not_found'], 404);
        }

        $result = $this->deviceApprovalService->approveDevice($user, $request, $device);

        return $this->json($result['body'], $result['status']);
    }

    /**
     * For accounts with no trusted key-bound device yet: emails a code that, once confirmed,
     * makes the calling device trusted after the waiting period (DEVICE_TRUST_WAIT_HOURS).
     * Refused as soon as a trusted device exists (it must approve instead).
     */
    #[Route('/current/verify-email/send', name: 'bootstrap_send', methods: ['POST'])]
    public function sendBootstrapCode(Request $request): JsonResponse
    {
        $result = $this->deviceApprovalService->sendBootstrapCode($this->denyUnlessUser(), $request);

        return $this->json($result['body'], $result['status']);
    }

    /** Body: code. */
    #[Route('/current/verify-email/confirm', name: 'bootstrap_confirm', methods: ['POST'])]
    public function confirmBootstrapCode(Request $request): JsonResponse
    {
        $body = $this->body($request);
        $code = is_string($body['code'] ?? null) ? trim($body['code']) : '';
        $result = $this->deviceApprovalService->confirmBootstrap($this->denyUnlessUser(), $request, $code);

        return $this->json($result['body'], $result['status']);
    }

    private function denyUnlessUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('authentication_required');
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
