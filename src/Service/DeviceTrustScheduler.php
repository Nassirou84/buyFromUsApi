<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\DeviceRecovery;
use App\Entity\Notification;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\DeviceRecoveryStatusEnum;
use App\Enumeration\NotificationTypeEnum;
use App\Message\DeviceAlertMessage;
use App\Repository\DeviceRecoveryRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Delayed trust for devices that could not be approved by another trusted device:
 *  - accounts that have no trusted device yet confirm a device with an emailed code;
 *  - customers who lost every trusted device are recovered by support.
 * An email inbox could be an attacker, so a device confirmed by email only becomes TRUSTED
 * after a waiting period (DEVICE_TRUST_WAIT_HOURS, 48 by default). Meanwhile the customer is
 * alerted in-app, by push and by email, and any trusted device can block it (or allow it sooner).
 * A support recovery is trusted at once (trustNow()): the admin has already verified the
 * customer's identity. The customer still gets the "This wasn't me" email.
 *
 * Promotion is lazy: promoteIfDue() runs whenever the device is looked up, so no cron is
 * needed.
 */
class DeviceTrustScheduler
{
    public const REASON_EMAIL = 'email_verification';
    public const REASON_SUPPORT = 'support_recovery';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private NotificationService $notificationService,
        private DeviceRecoveryRepository $deviceRecoveryRepository,
        private MessageBusInterface $messageBus,
        private int $waitHours = 48,
    ) {
    }

    public function waitHours(): int
    {
        return max(1, $this->waitHours);
    }

    /**
     * Starts the waiting period for a pending device and alerts the customer. Does nothing if
     * the device is already trusted or already scheduled.
     */
    public function schedule(TrustedDevice $device, string $reason): void
    {
        if ($device->isTrusted() || $device->hasTrustScheduled()) {
            return;
        }

        $at = new DateTimeImmutable(\sprintf('+%d hours', $this->waitHours()));
        $device->scheduleTrust($at, $reason);
        $this->alert($device, $reason, $at);
        $token = $this->issueBlockToken($device, $at);
        $this->entityManager->flush();
        $this->dispatchAlertEmail($device, $token, $reason, $at);
    }

    /**
     * An existing account signed in on a device it never used: email the "This wasn't me"
     * alert. Call after the device is flushed.
     */
    public function alertNewDevice(TrustedDevice $device): void
    {
        $token = $this->issueBlockToken($device, null);
        $this->entityManager->flush();
        $this->dispatchAlertEmail($device, $token, DeviceAlertMessage::REASON_NEW_DEVICE, null);
    }

    /**
     * A device just became trusted (waiting period elapsed, confirmed by an emailed code, or
     * approved by another trusted device): let the customer know, with the same "This wasn't
     * me" block link in case it was not them.
     */
    public function alertDeviceTrusted(TrustedDevice $device): void
    {
        $token = $this->issueBlockToken($device, null);
        $this->entityManager->flush();
        $this->dispatchAlertEmail($device, $token, DeviceAlertMessage::REASON_DEVICE_TRUSTED, null);
    }

    /**
     * Stores the hash of a fresh single-use block token on the device (replacing any older
     * link) and returns the plain token. Valid 24 hours, or until the end of the waiting
     * period if that is later.
     */
    private function issueBlockToken(TrustedDevice $device, ?DateTimeImmutable $trustAt): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = new DateTimeImmutable('+24 hours');
        if (null !== $trustAt && $trustAt > $expires) {
            $expires = $trustAt;
        }
        $device->setBlockToken(hash('sha256', $token), $expires);

        return $token;
    }

    private function dispatchAlertEmail(TrustedDevice $device, string $token, string $reason, ?DateTimeImmutable $trustAt): void
    {
        $user = $device->getUser();
        if (null === $user || null === $user->getId() || null === $device->getId()) {
            return;
        }

        $this->messageBus->dispatch(new DeviceAlertMessage(
            $user->getId(),
            $device->getId(),
            $token,
            $reason,
            $trustAt?->format(DATE_ATOM),
        ));
    }

    /**
     * Makes the device trusted once its waiting period is over. Returns true if it changed.
     */
    public function promoteIfDue(TrustedDevice $device): bool
    {
        // A support recovery scheduled before recoveries became instant is trusted right away too.
        $supportRecovery = $device->hasTrustScheduled() && self::REASON_SUPPORT === $device->getTrustScheduledReason();
        if (!$device->isTrustDue() && !$supportRecovery) {
            return false;
        }

        $this->trustNow($device);

        return true;
    }

    /**
     * Makes the device trusted now (support recovery): closes its recoveries as completed,
     * notifies the customer in-app and by push, and emails the "This wasn't me" block link.
     */
    public function trustNow(TrustedDevice $device): void
    {
        $device->markTrusted();
        foreach ($this->deviceRecoveryRepository->findScheduledForDevice($device) as $recovery) {
            $recovery->close(DeviceRecoveryStatusEnum::COMPLETED);
        }

        $user = $device->getUser();
        if (null !== $user) {
            $this->notificationService->create(
                recipient: $user,
                type: NotificationTypeEnum::DEVICE_APPROVED,
                title: 'Nouvel appareil de confiance',
                body: \sprintf('%s est maintenant un appareil de confiance et peut effectuer des paiements.', self::label($device)),
                data: ['deviceId' => $device->getId()],
                channels: [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH],
                subjectType: 'trusted_device',
                subjectUid: (string) $device->getId(),
                flush: false,
            );
        }

        $this->entityManager->flush();
        $this->alertDeviceTrusted($device);
    }

    /**
     * Called when the device is blocked or approved by a trusted device, or by support.
     */
    public function closeRecoveries(TrustedDevice $device, DeviceRecoveryStatusEnum $status): void
    {
        foreach ($this->deviceRecoveryRepository->findScheduledForDevice($device) as $recovery) {
            $recovery->close($status);
        }
    }

    private function alert(TrustedDevice $device, string $reason, DateTimeImmutable $at): void
    {
        $user = $device->getUser();
        if (null === $user) {
            return;
        }

        $when = $at->format('d/m/Y à H:i');
        $why = self::REASON_SUPPORT === $reason
            ? 'à la suite d\'une vérification d\'identité par notre support'
            : 'après confirmation par un code envoyé à votre adresse e-mail';

        $this->notificationService->create(
            recipient: $user,
            type: NotificationTypeEnum::DEVICE_APPROVAL_REQUEST,
            title: 'Un nouvel appareil pourra bientôt payer',
            body: \sprintf(
                '%s pourra effectuer des paiements le %s, %s. Si ce n\'est pas vous, bloquez-le depuis l\'un de vos appareils de confiance ou contactez le support.',
                self::label($device),
                $when,
                $why,
            ),
            data: [
                'deviceId' => $device->getId(),
                'trustScheduledAt' => $at->format(DATE_ATOM),
                'reason' => $reason,
            ],
            channels: [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH],
            priority: Notification::PRIORITY_HIGH,
            actionUrl: '/user/security',
            actionRequired: true,
            subjectType: 'trusted_device',
            subjectUid: (string) $device->getId(),
            expiresAt: $at,
            flush: false,
        );

        // The email (with the "This wasn't me" link) is sent by DeviceAlertMessageHandler.
    }

    public static function label(TrustedDevice $device): string
    {
        return $device->getName()
            ?? trim(($device->getPlatform() ?? '') . ' ' . ($device->getDeviceType() ? '(' . $device->getDeviceType() . ')' : ''))
            ?: 'Un appareil inconnu';
    }

    /**
     * @return list<DeviceRecovery>
     */
    public function recoveriesFor(User $user): array
    {
        return $this->deviceRecoveryRepository->findForUser($user);
    }
}
