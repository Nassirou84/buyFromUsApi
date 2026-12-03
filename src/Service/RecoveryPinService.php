<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Notification;
use App\Entity\User;
use App\Enumeration\NotificationTypeEnum;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Account recovery PIN: a secret the customer gives support when they have lost every
 * trusted device. It lives neither in their inbox nor on their SIM, so it still holds when
 * the email is hijacked or the phone number swapped.
 *
 *  - Optional. Suggested (in-app / push notification) once the customer saves a card,
 *    i.e. once the account has something worth protecting.
 *  - Set, changed or removed only from a TRUSTED device (signed request), so someone who
 *    merely got into the account cannot plant their own PIN.
 *  - Stored with password_hash(); support only ever learns "match" / "no match".
 *  - At most MAX_FAILED_CHECKS wrong answers per LOCK_SECONDS, then locked; the customer is
 *    alerted on every check, right or wrong.
 */
class RecoveryPinService
{
    public const PIN_LENGTH = 6;
    private const MAX_FAILED_CHECKS = 3;
    private const LOCK_SECONDS = 86400;

    /** Too easy to guess or to find out. */
    private const WEAK_PINS = ['000000', '111111', '222222', '333333', '444444', '555555', '666666', '777777', '888888', '999999', '123456', '654321', '012345', '123123', '121212', '112233'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TrustedDeviceService $trustedDeviceService,
        private NotificationService $notificationService,
        private RateLimiterService $rateLimiter,
        private NotificationRepository $notificationRepository,
    ) {
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function setPin(User $user, Request $request, string $pin): array
    {
        $denied = $this->requireTrustedDevice($user, $request);
        if (null !== $denied) {
            return $denied;
        }

        $error = self::validate($pin);
        if (null !== $error) {
            return ['status' => 422, 'body' => ['success' => false, 'message' => $error]];
        }

        $user->setRecoveryPinHash(password_hash($pin, PASSWORD_DEFAULT));
        $this->entityManager->flush();

        return ['status' => 200, 'body' => ['success' => true, 'message' => 'recovery_pin_saved', 'recoveryPinSet' => true]];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function removePin(User $user, Request $request): array
    {
        $denied = $this->requireTrustedDevice($user, $request);
        if (null !== $denied) {
            return $denied;
        }

        $user->setRecoveryPinHash(null);
        $this->entityManager->flush();

        return ['status' => 200, 'body' => ['success' => true, 'message' => 'recovery_pin_removed', 'recoveryPinSet' => false]];
    }

    /**
     * Support checks the PIN the customer gives on the phone. Wrong answers are limited per
     * customer (whoever the agent is) and every check is reported to the customer.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifyForSupport(User $customer, string $pin): array
    {
        $hash = $customer->getRecoveryPinHash();
        if (null === $hash) {
            return ['status' => 409, 'body' => ['success' => false, 'message' => 'no_recovery_pin']];
        }

        $lockKey = 'recovery_pin_failures_' . $customer->getId();
        if ($this->rateLimiter->tooManyAttempts($lockKey, self::MAX_FAILED_CHECKS)) {
            return ['status' => 429, 'body' => ['success' => false, 'message' => 'recovery_pin_locked']];
        }

        $match = 1 === preg_match('/^\d{' . self::PIN_LENGTH . '}$/', $pin) && password_verify($pin, $hash);
        if (!$match) {
            $this->rateLimiter->hit($lockKey, self::LOCK_SECONDS);
        }

        $this->notificationService->create(
            recipient: $customer,
            type: NotificationTypeEnum::RECOVERY_PIN_CHECKED,
            title: $match ? 'Votre code de récupération a été vérifié' : 'Code de récupération incorrect',
            body: $match
                ? 'Notre support a vérifié votre code de récupération pour récupérer l\'accès à votre compte. Si vous n\'avez pas contacté le support, bloquez tout nouvel appareil depuis vos appareils de confiance.'
                : 'Quelqu\'un a donné un mauvais code de récupération à notre support. Si ce n\'était pas vous, votre compte est peut-être ciblé : changez vos mots de passe.',
            data: ['match' => $match],
            channels: [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH, Notification::CHANNEL_EMAIL],
            priority: Notification::PRIORITY_HIGH,
            actionUrl: '/user/security',
        );

        return ['status' => 200, 'body' => ['success' => true, 'match' => $match]];
    }

    /**
     * Called when a card is saved: suggests setting a PIN if the customer has none. Only
     * once (an unread suggestion is not repeated).
     */
    public function suggestIfMissing(User $user): void
    {
        if ($user->isRecoveryPinSet()) {
            return;
        }

        if ([] !== $this->notificationRepository->findUnreadForSubject($user, 'recovery_pin', (string) $user->getId())) {
            return;
        }

        $this->notificationService->create(
            recipient: $user,
            type: NotificationTypeEnum::RECOVERY_PIN_SUGGESTED,
            title: 'Protégez votre compte avec un code de récupération',
            body: 'Choisissez un code à 6 chiffres. Si vous perdez un jour vos appareils, notre support vous le demandera pour vous rendre l\'accès, même si votre e-mail ou votre numéro est compromis.',
            channels: [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH],
            actionUrl: '/user/security#recovery-pin',
            subjectType: 'recovery_pin',
            subjectUid: (string) $user->getId(),
        );
    }

    public static function validate(string $pin): ?string
    {
        if (1 !== preg_match('/^\d{' . self::PIN_LENGTH . '}$/', $pin)) {
            return 'recovery_pin_invalid';
        }

        return \in_array($pin, self::WEAK_PINS, true) ? 'recovery_pin_too_weak' : null;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function requireTrustedDevice(User $user, Request $request): ?array
    {
        $device = $this->trustedDeviceService->findDeviceForRequest($user, $request);
        if (null === $device || !$device->isTrusted()) {
            return ['status' => 403, 'body' => ['success' => false, 'message' => 'approver_device_not_trusted']];
        }

        return null;
    }
}
