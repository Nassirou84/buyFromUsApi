<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Basket;
use App\Entity\BlockedTransaction;
use App\Entity\Notification;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\BlockedTransactionStatusEnum;
use App\Enumeration\DeviceRecoveryStatusEnum;
use App\Enumeration\NotificationTypeEnum;
use App\Enumeration\TrustedDeviceStatusEnum;
use App\Message\TwoFactorCodeMessage;
use App\Repository\BlockedTransactionRepository;
use App\Repository\TrustedDeviceRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

use function is_array;
use function is_string;

/**
 * Payments are only allowed from a trusted device. A payment from any other device of the
 * account is blocked and saved as a BlockedTransaction, which the user's trusted devices
 * are shown (storefront pop-up; mobile app through a pending push Notification). A trusted
 * device then approves it (the requesting device becomes trusted and can pay) or denies it
 * (the requesting device is revoked). The requesting device can never approve itself: the
 * approve/deny calls must be signed by a different, trusted device key.
 *
 * Accounts that do not have any trusted key-bound device yet (created before device keys
 * existed) cannot get an approval from anywhere, so they confirm their first device with a
 * code sent to their email instead (sendBootstrapCode / confirmBootstrap).
 *
 * All results are plain arrays ['status' => int, 'body' => array] so controllers stay thin.
 */
class DeviceApprovalService
{
    public const SUBJECT_TYPE = 'blocked_transaction';

    private const REQUEST_TTL = '+24 hours';
    private const DUPLICATE_WINDOW = '-15 minutes';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TrustedDeviceService $trustedDeviceService,
        private BlockedTransactionRepository $blockedTransactionRepository,
        private NotificationService $notificationService,
        private AuthCodeService $authCodeService,
        private RateLimiterService $rateLimiter,
        private MessageBusInterface $messageBus,
        private DeviceTrustScheduler $trustScheduler,
        private TrustedDeviceRepository $trustedDeviceRepository,
        private bool $enforced = true,
        private string $currency = '',
    ) {
    }

    /**
     * Decides whether this user may pay from the device that signed the request.
     *
     * Returns null when the payment may go ahead (guest checkout, or a trusted device), or a
     * blocking result. Nothing is created for the order when blocked.
     *
     * @param array<string, mixed> $checkout shippingAddress, paymentMethod, savedPaymentMethodId
     *
     * @return array{status: int, body: array<string, mixed>}|null
     */
    public function checkPayment(?User $user, Request $request, Basket $basket, array $checkout): ?array
    {
        // Guest checkouts have no account and therefore no devices to bind.
        if (null === $user) {
            return null;
        }

        $proof = $this->trustedDeviceService->readProof($request);

        if (!$proof->present) {
            return $this->enforced ? $this->block('device_proof_required') : null;
        }

        if (!$proof->valid) {
            return $this->block((string) $proof->error);
        }

        $device = $this->trustedDeviceService->resolveDevice($user, $request);
        if (null === $device) {
            return $this->block('device_proof_required');
        }

        if ($device->isTrusted()) {
            return null;
        }

        if (TrustedDeviceStatusEnum::REVOKED === $device->getStatus()) {
            return $this->block('device_revoked', ['device' => $this->deviceSummary($device)]);
        }

        $canApproveElsewhere = $this->trustedDeviceService->hasTrustedKeyBoundDevice($user);

        // Waiting period running (email confirmation or support recovery): no payment until
        // it ends, unless a trusted device approves this one sooner.
        if ($device->hasTrustScheduled()) {
            $extra = [
                'trustScheduledAt' => $device->getTrustScheduledAt()?->format(DATE_ATOM),
                'canVerifyByEmail' => false,
                'device' => $this->deviceSummary($device),
            ];
            if ($canApproveElsewhere) {
                $transaction = $this->recordBlockedTransaction($user, $device, $request, $basket, $checkout, true);
                $extra['blockedTransactionUid'] = $transaction->getUid();
            }

            return $this->block('device_trust_pending', $extra);
        }

        $transaction = $this->recordBlockedTransaction($user, $device, $request, $basket, $checkout, $canApproveElsewhere);

        return $this->block($canApproveElsewhere ? 'device_not_trusted' : 'device_bootstrap_required', [
            'blockedTransactionUid' => $transaction->getUid(),
            'expiresAt' => $transaction->getExpiresAt()->format(DATE_ATOM),
            // No trusted device can approve this one: it is confirmed by email instead.
            'canVerifyByEmail' => !$canApproveElsewhere,
            'device' => $this->deviceSummary($device),
        ]);
    }

    /**
     * @return list<BlockedTransaction>
     */
    public function pendingForUser(User $user): array
    {
        return $this->blockedTransactionRepository->findPendingForUser($user);
    }

    /**
     * Approves or denies a blocked payment from a trusted device.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function decide(User $user, Request $request, string $uid, bool $approve): array
    {
        $approver = $this->requireTrustedDevice($user, $request);
        if (is_array($approver)) {
            return $approver;
        }

        $transaction = $this->blockedTransactionRepository->findOneBy(['uid' => $uid, 'user' => $user]);
        if (null === $transaction) {
            return ['status' => 404, 'body' => ['success' => false, 'message' => 'blocked_transaction_not_found']];
        }

        if (!$transaction->isPending()) {
            return ['status' => 409, 'body' => [
                'success' => false,
                'message' => 'blocked_transaction_already_decided',
                'status' => $transaction->getStatus()->value,
            ]];
        }

        $requester = $transaction->getDevice();
        if (null === $requester || $requester === $approver) {
            return ['status' => 403, 'body' => ['success' => false, 'message' => 'cannot_approve_own_device']];
        }

        if ($transaction->isExpired()) {
            $transaction->decide(BlockedTransactionStatusEnum::EXPIRED, null);
            $this->notificationService->resolveSubject($user, self::SUBJECT_TYPE, $transaction->getUid(), false);
            $this->entityManager->flush();

            return ['status' => 410, 'body' => ['success' => false, 'message' => 'blocked_transaction_expired']];
        }

        $this->closeDeviceRequests($requester, $approve ? BlockedTransactionStatusEnum::APPROVED : BlockedTransactionStatusEnum::DENIED, $approver);
        $this->trustScheduler->closeRecoveries($requester, $approve ? DeviceRecoveryStatusEnum::COMPLETED : DeviceRecoveryStatusEnum::CANCELLED);
        if ($approve) {
            $requester->markTrusted();
        } else {
            $requester->markRevoked();
            $this->trustedDeviceService->revokeSessions($requester);
        }

        $this->notificationService->create(
            recipient: $user,
            type: $approve ? NotificationTypeEnum::DEVICE_APPROVED : NotificationTypeEnum::DEVICE_DENIED,
            title: $approve ? 'Appareil approuvé' : 'Appareil refusé',
            body: $approve
                ? \sprintf('%s peut maintenant effectuer des paiements.', $this->deviceLabel($requester))
                : \sprintf('%s a été bloqué. Ses paiements resteront refusés.', $this->deviceLabel($requester)),
            data: ['deviceId' => $requester->getId(), 'blockedTransactionUid' => $transaction->getUid()],
            channels: [Notification::CHANNEL_IN_APP],
            priority: Notification::PRIORITY_LOW,
            subjectType: 'trusted_device',
            subjectUid: (string) $requester->getId(),
            flush: false,
        );

        $this->entityManager->flush();

        return ['status' => 200, 'body' => [
            'success' => true,
            'message' => $approve ? 'device_approved' : 'device_denied',
            'device' => $this->deviceSummary($requester),
        ]];
    }

    /**
     * Revokes another device of the user, from a trusted device.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function revokeDevice(User $user, Request $request, TrustedDevice $target): array
    {
        $approver = $this->requireTrustedDevice($user, $request);
        if (is_array($approver)) {
            return $approver;
        }

        if ($target->getUser() !== $user) {
            return ['status' => 404, 'body' => ['success' => false, 'message' => 'device_not_found']];
        }

        if ($target === $approver) {
            return ['status' => 400, 'body' => ['success' => false, 'message' => 'cannot_revoke_current_device']];
        }

        $this->closeDeviceRequests($target, BlockedTransactionStatusEnum::DENIED, $approver);
        // Blocking a device during its waiting period also cancels a support recovery.
        $this->trustScheduler->closeRecoveries($target, DeviceRecoveryStatusEnum::CANCELLED);
        $target->markRevoked();
        $this->trustedDeviceService->revokeSessions($target);
        $this->entityManager->flush();

        return ['status' => 200, 'body' => ['success' => true, 'message' => 'device_revoked']];
    }

    /**
     * "This wasn't me" link from the security alert email. Only works from one of the user's
     * trusted devices (signed request), so a hijacked inbox alone cannot use it to block the
     * owner's devices, and the link cannot approve anything. Blocks the device the email was
     * about, ends its sessions, cancels its waiting period / recovery and blocked payments.
     * Single use: the token is cleared.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function blockByLink(User $user, Request $request, string $token): array
    {
        $approver = $this->requireTrustedDevice($user, $request);
        if (is_array($approver)) {
            return $approver;
        }

        $target = '' === $token ? null : $this->trustedDeviceRepository->findOneByBlockToken($user, hash('sha256', $token));
        if (null === $target || !$target->isBlockTokenValid()) {
            return ['status' => 404, 'body' => ['success' => false, 'message' => 'block_link_invalid']];
        }

        if ($target === $approver) {
            $target->setBlockToken(null, null);
            $this->entityManager->flush();

            return ['status' => 400, 'body' => ['success' => false, 'message' => 'cannot_revoke_current_device']];
        }

        $this->closeDeviceRequests($target, BlockedTransactionStatusEnum::DENIED, $approver);
        $this->trustScheduler->closeRecoveries($target, DeviceRecoveryStatusEnum::CANCELLED);
        $target->markRevoked(); // also clears the link token
        $this->trustedDeviceService->revokeSessions($target);
        $this->entityManager->flush();

        return ['status' => 200, 'body' => [
            'success' => true,
            'message' => 'device_revoked',
            'device' => $this->deviceSummary($target),
        ]];
    }

    /**
     * Trusts another (pending) device of the user right away, from a trusted device, e.g. to
     * skip the waiting period of a device the user recognises.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function approveDevice(User $user, Request $request, TrustedDevice $target): array
    {
        $approver = $this->requireTrustedDevice($user, $request);
        if (is_array($approver)) {
            return $approver;
        }

        if ($target->getUser() !== $user) {
            return ['status' => 404, 'body' => ['success' => false, 'message' => 'device_not_found']];
        }

        if ($target->isTrusted()) {
            return ['status' => 409, 'body' => ['success' => false, 'message' => 'device_already_trusted']];
        }

        $this->closeDeviceRequests($target, BlockedTransactionStatusEnum::APPROVED, $approver);
        $this->trustScheduler->closeRecoveries($target, DeviceRecoveryStatusEnum::COMPLETED);
        $target->markTrusted();
        $this->entityManager->flush();

        return ['status' => 200, 'body' => ['success' => true, 'message' => 'device_approved', 'device' => $this->deviceSummary($target)]];
    }

    /**
     * The user's devices whose waiting period is running, shown on trusted devices so the
     * owner can block one they do not recognise.
     *
     * @return list<TrustedDevice>
     */
    public function devicesAwaitingTrust(User $user): array
    {
        return array_values(array_filter(
            $this->trustedDeviceService->listForUser($user),
            static fn (TrustedDevice $device) => $device->hasTrustScheduled(),
        ));
    }

    /**
     * First-device confirmation by email, only for accounts with no trusted key-bound device.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function sendBootstrapCode(User $user, Request $request): array
    {
        $device = $this->bootstrapCandidate($user, $request);
        if (is_array($device)) {
            return $device;
        }

        $rateKey = 'device_bootstrap_send_' . $user->getId();
        if ($this->rateLimiter->tooManyAttempts($rateKey, 3)) {
            return ['status' => 429, 'body' => ['success' => false, 'message' => 'too_many_requests']];
        }
        $this->rateLimiter->hit($rateKey, 600);

        $this->authCodeService->removeAuthCode((int) $user->getId());
        $code = $this->authCodeService->generateAndStoreAuthCode((int) $user->getId());
        $this->messageBus->dispatch(new TwoFactorCodeMessage(
            (string) $user->getEmail(),
            $code,
            $user->getFullName(),
            15,
            $device->getUserAgent(),
        ));

        return ['status' => 200, 'body' => ['success' => true, 'message' => 'device_verification_code_sent']];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function confirmBootstrap(User $user, Request $request, string $code): array
    {
        $device = $this->bootstrapCandidate($user, $request);
        if (is_array($device)) {
            return $device;
        }

        $rateKey = 'device_bootstrap_verify_' . $user->getId();
        if ($this->rateLimiter->tooManyAttempts($rateKey, 10)) {
            return ['status' => 429, 'body' => ['success' => false, 'message' => 'too_many_requests']];
        }

        if ('' === $code || !$this->authCodeService->isAuthCodeValid((int) $user->getId(), $code)) {
            $this->rateLimiter->hit($rateKey, 900);

            return ['status' => 403, 'body' => ['success' => false, 'message' => 'invalid_or_expired_code']];
        }

        $this->authCodeService->removeAuthCode((int) $user->getId());

        // An emailed code does not make a device trusted on the spot (the inbox could be
        // hijacked): it starts the waiting period, and the customer is alerted.
        $device->markLoginVerified();
        $this->trustScheduler->schedule($device, DeviceTrustScheduler::REASON_EMAIL);

        return ['status' => 200, 'body' => [
            'success' => true,
            'message' => 'device_trust_scheduled',
            'trustScheduledAt' => $device->getTrustScheduledAt()?->format(DATE_ATOM),
            'device' => $this->deviceSummary($device),
        ]];
    }

    /**
     * Status of the calling device, for clients to decide what to show.
     *
     * @param array<string, mixed> $fingerprint
     *
     * @return array<string, mixed>
     */
    public function currentDeviceStatus(User $user, Request $request, array $fingerprint = []): array
    {
        $proof = $this->trustedDeviceService->readProof($request);
        $device = $proof->valid ? $this->trustedDeviceService->resolveDevice($user, $request, $fingerprint) : null;
        $hasTrusted = $this->trustedDeviceService->hasTrustedKeyBoundDevice($user);

        return [
            'success' => true,
            'proof' => $proof->valid ? 'valid' : ($proof->present ? (string) $proof->error : 'absent'),
            'device' => null !== $device ? $this->deviceSummary($device) : null,
            'trusted' => null !== $device && $device->isTrusted(),
            'hasTrustedDevice' => $hasTrusted,
            'canVerifyByEmail' => null !== $device && !$device->isTrusted() && !$hasTrusted
                && TrustedDeviceStatusEnum::REVOKED !== $device->getStatus() && !$device->hasTrustScheduled(),
            'trustScheduledAt' => $device?->getTrustScheduledAt()?->format(DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function deviceSummary(TrustedDevice $device): array
    {
        return [
            'id' => $device->getId(),
            'name' => $this->deviceLabel($device),
            'status' => $device->getStatus()->value,
            'deviceType' => $device->getDeviceType(),
            'platform' => $device->getPlatform(),
            'userAgent' => $device->getUserAgent(),
            'language' => $device->getLanguage(),
            'timeZone' => $device->getTimeZone(),
            'keyBound' => $device->isKeyBound(),
            'loginVerified' => null !== $device->getLoginVerifiedAt(),
            'trustScheduledAt' => $device->getTrustScheduledAt()?->format(DATE_ATOM),
            'trustScheduledReason' => $device->getTrustScheduledReason(),
            'lastSeenAt' => $device->getLastSeenAt()?->format(DATE_ATOM),
            'trustedAt' => $device->getTrustedAt()?->format(DATE_ATOM),
            'createdAt' => $device->getCreatedAt()?->format(DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function transactionSummary(BlockedTransaction $transaction): array
    {
        return [
            'uid' => $transaction->getUid(),
            'status' => $transaction->getStatus()->value,
            'reason' => $transaction->getReason(),
            'amount' => $transaction->getAmount(),
            'currency' => $transaction->getCurrency(),
            'paymentMethod' => $transaction->getPaymentMethod(),
            'items' => $transaction->getItems(),
            'shippingAddress' => $transaction->getShippingAddress(),
            'ipAddress' => $transaction->getIpAddress(),
            'userAgent' => $transaction->getUserAgent(),
            'createdAt' => $transaction->getCreatedAt()->format(DATE_ATOM),
            'expiresAt' => $transaction->getExpiresAt()->format(DATE_ATOM),
            'device' => null !== $transaction->getDevice() ? $this->deviceSummary($transaction->getDevice()) : null,
        ];
    }

    /**
     * @param array<string, mixed> $checkout
     */
    private function recordBlockedTransaction(
        User $user,
        TrustedDevice $device,
        Request $request,
        Basket $basket,
        array $checkout,
        bool $notify,
    ): BlockedTransaction {
        $existing = $this->blockedTransactionRepository->findRecentPendingDuplicate(
            $device,
            $basket->getUid(),
            new DateTimeImmutable(self::DUPLICATE_WINDOW),
        );
        if (null !== $existing) {
            return $existing;
        }

        $items = [];
        foreach ($basket->getBasketItems() as $item) {
            $product = $item->getProduct();
            $items[] = [
                'productUid' => $product?->getUid(),
                'title' => $product?->getTitle(),
                'quantity' => (int) $item->getQuantity(),
                'unitPrice' => (float) $item->getPriceAtAdd(),
            ];
        }

        $paymentMethod = null !== ($checkout['savedPaymentMethodId'] ?? null)
            ? 'saved_card'
            : (is_string($checkout['paymentMethod'] ?? null) ? $checkout['paymentMethod'] : null);

        $shipping = is_array($checkout['shippingAddress'] ?? null) ? $checkout['shippingAddress'] : null;

        $transaction = (new BlockedTransaction('BT-' . bin2hex(random_bytes(10)), new DateTimeImmutable(self::REQUEST_TTL)))
            ->setUser($user)
            ->setDevice($device)
            ->setReason($notify ? 'device_not_trusted' : 'device_bootstrap_required')
            ->setBasketUid($basket->getUid())
            ->setAmount($basket->getTotalAmount())
            ->setCurrency('' !== $this->currency ? $this->currency : null)
            ->setPaymentMethod($paymentMethod)
            ->setItems($items)
            ->setShippingAddress($shipping)
            ->setIpAddress($request->getClientIp())
            ->setUserAgent($request->headers->get('User-Agent'));

        $this->entityManager->persist($transaction);

        if ($notify) {
            $this->notificationService->create(
                recipient: $user,
                type: NotificationTypeEnum::DEVICE_APPROVAL_REQUEST,
                title: 'Paiement bloqué depuis un nouvel appareil',
                body: \sprintf(
                    'Un paiement de %s %s a été tenté depuis %s. Confirmez-vous que c\'est bien vous ?',
                    number_format($transaction->getAmount(), 0, ',', ' '),
                    (string) $transaction->getCurrency(),
                    $this->deviceLabel($device),
                ),
                data: $this->transactionSummary($transaction),
                channels: [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH],
                priority: Notification::PRIORITY_HIGH,
                actionUrl: '/user/security?approval=' . $transaction->getUid(),
                actionRequired: true,
                subjectType: self::SUBJECT_TYPE,
                subjectUid: $transaction->getUid(),
                expiresAt: $transaction->getExpiresAt(),
                flush: false,
            );
        }

        $this->entityManager->flush();

        return $transaction;
    }

    private function closeDeviceRequests(TrustedDevice $device, BlockedTransactionStatusEnum $status, ?TrustedDevice $by): void
    {
        $user = $device->getUser();
        foreach ($this->blockedTransactionRepository->findPendingForDevice($device) as $pending) {
            $pending->decide($status, $by);
            if (null !== $user) {
                $this->notificationService->resolveSubject($user, self::SUBJECT_TYPE, $pending->getUid(), false);
            }
        }
    }

    /**
     * @return TrustedDevice|array{status: int, body: array<string, mixed>}
     */
    private function requireTrustedDevice(User $user, Request $request): TrustedDevice|array
    {
        $proof = $this->trustedDeviceService->readProof($request);
        if (!$proof->valid) {
            return ['status' => 403, 'body' => [
                'success' => false,
                'message' => $proof->present ? (string) $proof->error : 'device_proof_required',
            ]];
        }

        $device = $this->trustedDeviceService->findDeviceForRequest($user, $request);
        if (null === $device || !$device->isTrusted()) {
            return ['status' => 403, 'body' => ['success' => false, 'message' => 'approver_device_not_trusted']];
        }

        return $device;
    }

    /**
     * @return TrustedDevice|array{status: int, body: array<string, mixed>}
     */
    private function bootstrapCandidate(User $user, Request $request): TrustedDevice|array
    {
        $proof = $this->trustedDeviceService->readProof($request);
        if (!$proof->valid) {
            return ['status' => 403, 'body' => [
                'success' => false,
                'message' => $proof->present ? (string) $proof->error : 'device_proof_required',
            ]];
        }

        if ($this->trustedDeviceService->hasTrustedKeyBoundDevice($user)) {
            // A trusted device exists: it is the one that must approve.
            return ['status' => 403, 'body' => ['success' => false, 'message' => 'approval_from_trusted_device_required']];
        }

        $device = $this->trustedDeviceService->resolveDevice($user, $request);
        if (null === $device) {
            return ['status' => 403, 'body' => ['success' => false, 'message' => 'device_proof_required']];
        }

        if ($device->isTrusted()) {
            return ['status' => 409, 'body' => ['success' => false, 'message' => 'device_already_trusted']];
        }

        if (TrustedDeviceStatusEnum::REVOKED === $device->getStatus()) {
            return ['status' => 403, 'body' => ['success' => false, 'message' => 'device_revoked']];
        }

        if ($device->hasTrustScheduled()) {
            return ['status' => 409, 'body' => [
                'success' => false,
                'message' => 'device_trust_pending',
                'trustScheduledAt' => $device->getTrustScheduledAt()?->format(DATE_ATOM),
            ]];
        }

        return $device;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function block(string $message, array $extra = []): array
    {
        return ['status' => 403, 'body' => ['success' => false, 'message' => $message, 'deviceBlocked' => true] + $extra];
    }

    private function deviceLabel(TrustedDevice $device): string
    {
        return DeviceTrustScheduler::label($device);
    }
}
