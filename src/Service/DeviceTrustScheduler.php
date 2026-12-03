<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\DeviceRecovery;
use App\Entity\EmailQueue;
use App\Entity\Notification;
use App\Entity\TrustedDevice;
use App\Entity\User;
use App\Enumeration\DeviceRecoveryStatusEnum;
use App\Enumeration\NotificationTypeEnum;
use App\Repository\DeviceRecoveryRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Delayed trust for devices that could not be approved by another trusted device:
 *  - accounts that have no trusted device yet confirm a device with an emailed code;
 *  - customers who lost every trusted device are recovered by support.
 * In both cases an email inbox (or a convincing caller) could be an attacker, so the device
 * only becomes TRUSTED after a waiting period (DEVICE_TRUST_WAIT_HOURS, 48 by default).
 * Meanwhile the customer is alerted in-app, by push and by email, and any trusted device
 * can block it (or allow it sooner).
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
        private EmailQueueService $emailQueueService,
        private DeviceRecoveryRepository $deviceRecoveryRepository,
        private int $waitHours = 48,
        private string $alertTemplateId = '',
        private string $frontendUrl = '',
        private string $websiteName = '',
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
        $this->entityManager->flush();
    }

    /**
     * Makes the device trusted once its waiting period is over. Returns true if it changed.
     */
    public function promoteIfDue(TrustedDevice $device): bool
    {
        if (!$device->isTrustDue()) {
            return false;
        }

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

        return true;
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
            channels: [Notification::CHANNEL_IN_APP, Notification::CHANNEL_PUSH, Notification::CHANNEL_EMAIL],
            priority: Notification::PRIORITY_HIGH,
            actionUrl: '/user/security',
            actionRequired: true,
            subjectType: 'trusted_device',
            subjectUid: (string) $device->getId(),
            expiresAt: $at,
            flush: false,
        );

        // Email: needs a Brevo template (DEVICE_ALERT_TEMPLATE_ID). Without one, the alert is
        // in-app / push only. A failure here must never block the flow.
        $email = $user->getEmail();
        if ('' === trim($this->alertTemplateId) || null === $email) {
            return;
        }

        try {
            $this->emailQueueService->addToQueue([
                'to' => $email,
                'name' => $user->getFullName(),
                'subject' => 'Alerte de sécurité : nouvel appareil sur votre compte',
                'templateId' => $this->alertTemplateId,
                'priority' => EmailQueue::PRIORITY_HIGH,
                'params' => [
                    'full_name' => $user->getFullName(),
                    'device_name' => self::label($device),
                    'trusted_at' => $when,
                    'reason' => $why,
                    'security_url' => rtrim($this->frontendUrl, '/') . '/user/security',
                    'website_name' => $this->websiteName,
                ],
            ]);
        } catch (Throwable) {
            // The in-app/push alert above is still created.
        }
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
