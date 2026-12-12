<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\DeviceAlertMessage;
use App\Repository\TrustedDeviceRepository;
use App\Repository\UserRepository;
use App\Service\BrevoEmailService;
use App\Service\DeviceTrustScheduler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the security alert email built from a DeviceAlertMessage, rendered locally from
 * templates/email/device_alert.html.twig.
 */
#[AsMessageHandler]
class DeviceAlertMessageHandler extends MessageHandlerParentClass
{
    public function __construct(
        BrevoEmailService $brevoMailer,
        string $frontendURL,
        string $websiteName,
        string $websiteTagline,
        string $companyAddress,
        string $supportEmail,
        string $socialInstagram,
        string $socialFacebook,
        string $socialTwitter,
        string $socialTikTok,
        string $currency,
        string $supportUrl,
        string $faqs,
        string $privacyPolicy,
        string $generalTerms,
        string $contactUs,
        string $aboutUs,
        string $cokiePolicy,
        private UserRepository $userRepository,
        private TrustedDeviceRepository $trustedDeviceRepository,
    ) {
        parent::__construct(
            $brevoMailer,
            $frontendURL,
            $websiteName,
            $websiteTagline,
            $companyAddress,
            $supportEmail,
            $socialInstagram,
            $socialFacebook,
            $socialTwitter,
            $socialTikTok,
            $currency,
            $supportUrl,
            $faqs,
            $privacyPolicy,
            $generalTerms,
            $contactUs,
            $aboutUs,
            $cokiePolicy
        );
    }

    public function __invoke(DeviceAlertMessage $message): void
    {
        $user = $this->userRepository->find($message->userId);
        $device = $this->trustedDeviceRepository->find($message->deviceId);
        if (null === $user || null === $device || $device->getUser() !== $user || null === $user->getEmail()) {
            return; // account or device gone since the alert was queued
        }

        $reason = match ($message->reason) {
            DeviceAlertMessage::REASON_NEW_DEVICE => 'Connexion depuis un nouvel appareil',
            DeviceAlertMessage::REASON_DEVICE_TRUSTED => 'Appareil marqué comme appareil de confiance',
            DeviceTrustScheduler::REASON_EMAIL => 'Appareil confirmé par un code envoyé à votre e-mail',
            DeviceTrustScheduler::REASON_SUPPORT => 'Accès rétabli par notre support après vérification de votre identité',
            default => 'Activité sur votre compte',
        };

        $subject = DeviceAlertMessage::REASON_DEVICE_TRUSTED === $message->reason
            ? 'Un appareil de confiance a été ajouté à votre compte'
            : 'Alerte de sécurité : nouvel appareil sur votre compte';

        $trustedAt = null !== $message->trustScheduledAt
            ? (new \DateTimeImmutable($message->trustScheduledAt))->format('d/m/Y à H:i')
            : '';

        $params = [
            'FIRST_NAME' => $user->getFullName(),
            'EMAIL' => $user->getEmail(),
            'DEVICE_NAME' => DeviceTrustScheduler::label($device),
            'DEVICE_INFO' => $device->getUserAgent() ?? 'Inconnu',
            'TIMESTAMP' => (new \DateTime())->format('d-m-Y H:i:s'),
            'REASON' => $reason,
            'TRUSTED_AT' => $trustedAt,
            // Opens the storefront page that blocks the device; it only works when opened
            // on one of the user's trusted devices.
            'BLOCK_URL' => rtrim($this->frontendURL, '/') . '/user/security/block-device?token=' . rawurlencode($message->blockToken),
            'SECURITY_URL' => rtrim($this->frontendURL, '/') . '/user/security',
            'SUPPORT_EMAIL' => $this->supportEmail,
            'STORE_NAME' => $this->websiteName,
            'STORE_TAGLINE' => $this->websiteTagline,
            'COMPANY_ADDRESS' => $this->companyAddress,
            'social_instagram' => $this->socialInstagram ?? '',
            'social_facebook' => $this->socialFacebook ?? '',
            'social_twitter' => $this->socialTwitter ?? '',
            'social_tiktok' => $this->socialTikTok ?? '',
        ];

        $this->brevoMailer->sendLocalTemplateEmail(
            $user->getEmail(),
            $subject,
            'email/device_alert.html.twig',
            ['params' => $params],
        );
    }
}
