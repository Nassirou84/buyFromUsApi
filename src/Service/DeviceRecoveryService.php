<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\DeviceRecovery;
use App\Entity\User;
use App\Enumeration\DeviceRecoveryStatusEnum;
use App\Repository\DeviceRecoveryRepository;
use App\Repository\PaymentMethodRepository;
use App\Repository\TrustedDeviceRepository;
use Doctrine\ORM\EntityManagerInterface;

use function is_string;

/**
 * Support-assisted recovery for a customer who lost access to all their trusted devices.
 *
 * The customer signs in on their new device (it is recorded as pending), then contacts
 * support. The agent runs identity checks; at least MIN_CHECKS of the strong ones must pass:
 *  - cardLast4: the last four digits of a card saved on the account, compared by the API
 *    (the agent never sees the stored digits);
 *  - phone: the agent reached the customer on the phone number on file;
 *  - idDocument: the agent checked an identity document;
 *  - recoveryPin: the account recovery PIN the customer set from a trusted device (checked
 *    by the API, attempts limited, customer alerted; see RecoveryPinService).
 * "Last order" is recorded but does not count: anyone reading a hijacked inbox knows it.
 * The device then becomes trusted after the waiting period, and the customer's devices and
 * email are alerted so the real owner can block it before then.
 */
class DeviceRecoveryService
{
    public const MIN_CHECKS = 2;
    private const STRONG_CHECKS = ['cardLast4', 'phone', 'idDocument', 'recoveryPin'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TrustedDeviceRepository $trustedDeviceRepository,
        private DeviceRecoveryRepository $deviceRecoveryRepository,
        private PaymentMethodRepository $paymentMethodRepository,
        private DeviceTrustScheduler $trustScheduler,
        private DeviceApprovalService $deviceApprovalService,
        private RateLimiterService $rateLimiter,
        private RecoveryPinService $recoveryPinService,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(User $customer): array
    {
        return [
            'success' => true,
            'waitHours' => $this->trustScheduler->waitHours(),
            'minChecks' => self::MIN_CHECKS,
            'hasSavedCard' => [] !== $this->savedCardLast4s($customer),
            'hasRecoveryPin' => $customer->isRecoveryPinSet(),
            'hasTrustedDevice' => $this->trustedDeviceRepository->hasTrustedKeyBoundDevice($customer),
            'devices' => array_map(
                fn ($device) => $this->deviceApprovalService->deviceSummary($device),
                $this->trustedDeviceRepository->findForUser($customer),
            ),
            'recoveries' => array_map(
                fn (DeviceRecovery $recovery) => $this->recoverySummary($recovery),
                $this->deviceRecoveryRepository->findForUser($customer),
            ),
        ];
    }

    /**
     * Live check of the digits the customer gives on the phone. Rate-limited per agent and
     * customer, so the endpoint cannot be used to guess the digits.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function checkCard(User $agent, User $customer, string $last4): array
    {
        $limited = $this->hitCardLimit($agent, $customer);
        if (null !== $limited) {
            return $limited;
        }

        if (!self::isLast4($last4)) {
            return ['status' => 422, 'body' => ['success' => false, 'message' => 'invalid_card_last4']];
        }

        return ['status' => 200, 'body' => ['success' => true, 'match' => $this->cardMatches($customer, $last4)]];
    }

    /**
     * Live check of the recovery PIN the customer gives on the phone (attempts limited per
     * customer, customer alerted).
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function checkPin(User $customer, string $pin): array
    {
        return $this->recoveryPinService->verifyForSupport($customer, $pin);
    }

    /**
     * @param array<string, mixed> $data deviceId, cardLast4?, recoveryPin?, phoneVerified, idVerified, lastOrderVerified, note
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function recover(User $agent, User $customer, array $data): array
    {
        $device = $this->trustedDeviceRepository->find((int) ($data['deviceId'] ?? 0));
        if (null === $device || $device->getUser() !== $customer) {
            return ['status' => 404, 'body' => ['success' => false, 'message' => 'device_not_found']];
        }

        if ($device->isTrusted()) {
            return ['status' => 409, 'body' => ['success' => false, 'message' => 'device_already_trusted']];
        }

        // A device still waiting (confirmed by email) can be recovered: it is trusted now instead.

        // Only a device holding a key can be bound: the customer must have signed in on it.
        if (!$device->isKeyBound()) {
            return ['status' => 422, 'body' => ['success' => false, 'message' => 'device_not_key_bound']];
        }

        $cardLast4 = is_string($data['cardLast4'] ?? null) ? trim($data['cardLast4']) : '';
        if ('' !== $cardLast4) {
            $limited = $this->hitCardLimit($agent, $customer);
            if (null !== $limited) {
                return $limited;
            }
        }

        // The PIN is checked again here (the live check is only a preview); a wrong one counts
        // towards the lockout like any other attempt.
        $pin = is_string($data['recoveryPin'] ?? null) ? trim($data['recoveryPin']) : '';
        $pinOk = false;
        if ('' !== $pin) {
            $pinResult = $this->recoveryPinService->verifyForSupport($customer, $pin);
            if (429 === $pinResult['status']) {
                return $pinResult;
            }
            $pinOk = true === ($pinResult['body']['match'] ?? false);
        }

        $checks = [
            'recoveryPin' => $pinOk,
            'cardLast4' => '' !== $cardLast4 && self::isLast4($cardLast4) && $this->cardMatches($customer, $cardLast4),
            'phone' => filter_var($data['phoneVerified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'idDocument' => filter_var($data['idVerified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'lastOrder' => filter_var($data['lastOrderVerified'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
        $passed = \count(array_filter(array_intersect_key($checks, array_flip(self::STRONG_CHECKS))));

        if ($passed < self::MIN_CHECKS) {
            return ['status' => 422, 'body' => [
                'success' => false,
                'message' => 'not_enough_checks',
                'checks' => $checks,
                'required' => self::MIN_CHECKS,
            ]];
        }

        $note = is_string($data['note'] ?? null) ? mb_substr(trim($data['note']), 0, 2000) : null;
        $recovery = (new DeviceRecovery(
            'DR-' . bin2hex(random_bytes(10)),
            new \DateTimeImmutable(),
        ))
            ->setUser($customer)
            ->setDevice($device)
            ->setPerformedBy($agent)
            ->setChecks($checks)
            ->setNote('' === $note ? null : $note);
        $this->entityManager->persist($recovery);

        // The admin verified the customer's identity: the device can pay right away.
        $device->markLoginVerified();
        // Not flushed yet, so trustNow() can't find it among the scheduled recoveries: close it here.
        $recovery->close(DeviceRecoveryStatusEnum::COMPLETED);
        $this->trustScheduler->trustNow($device);

        return ['status' => 201, 'body' => [
            'success' => true,
            'message' => 'device_recovery_trusted',
            'recovery' => $this->recoverySummary($recovery),
        ]];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function cancel(User $customer, string $uid): array
    {
        $recovery = $this->deviceRecoveryRepository->findOneBy(['uid' => $uid, 'user' => $customer]);
        if (null === $recovery) {
            return ['status' => 404, 'body' => ['success' => false, 'message' => 'recovery_not_found']];
        }

        if (DeviceRecoveryStatusEnum::SCHEDULED !== $recovery->getStatus()) {
            return ['status' => 409, 'body' => ['success' => false, 'message' => 'recovery_already_closed']];
        }

        $recovery->close(DeviceRecoveryStatusEnum::CANCELLED);
        // The device stays pending: it keeps signing in but cannot pay.
        $recovery->getDevice()?->clearTrustSchedule();
        $this->entityManager->flush();

        return ['status' => 200, 'body' => ['success' => true, 'recovery' => $this->recoverySummary($recovery)]];
    }

    /**
     * @return array<string, mixed>
     */
    public function recoverySummary(DeviceRecovery $recovery): array
    {
        return [
            'uid' => $recovery->getUid(),
            'status' => $recovery->getStatus()->value,
            'deviceId' => $recovery->getDevice()?->getId(),
            'deviceName' => null !== $recovery->getDevice() ? DeviceTrustScheduler::label($recovery->getDevice()) : null,
            'checks' => $recovery->getChecks(),
            'note' => $recovery->getNote(),
            'performedBy' => $recovery->getPerformedBy()?->getFullName(),
            'scheduledFor' => $recovery->getScheduledFor()->format(DATE_ATOM),
            'createdAt' => $recovery->getCreatedAt()->format(DATE_ATOM),
            'closedAt' => $recovery->getClosedAt()?->format(DATE_ATOM),
        ];
    }

    private function cardMatches(User $customer, string $last4): bool
    {
        foreach ($this->savedCardLast4s($customer) as $saved) {
            if (hash_equals($saved, $last4)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function savedCardLast4s(User $customer): array
    {
        $digits = [];
        foreach ($this->paymentMethodRepository->findBy(['customer' => $customer]) as $method) {
            $last4 = $method->getCardLast4();
            if (null !== $last4 && self::isLast4($last4)) {
                $digits[] = $last4;
            }
        }

        return $digits;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function hitCardLimit(User $agent, User $customer): ?array
    {
        $key = 'device_recovery_card_' . $agent->getId() . '_' . $customer->getId();
        if ($this->rateLimiter->tooManyAttempts($key, 5)) {
            return ['status' => 429, 'body' => ['success' => false, 'message' => 'too_many_requests']];
        }
        $this->rateLimiter->hit($key, 900);

        return null;
    }

    private static function isLast4(string $value): bool
    {
        return 1 === preg_match('/^\d{4}$/', $value);
    }
}
