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
 * Sends the security alert email built from a DeviceAlertMessage.
 *
 * The Brevo template does not exist yet: the email is fully prepared but the send call is
 * commented out below. Once the template is created in Brevo, set DEVICE_ALERT_TEMPLATE_ID
 * and uncomment the send. Template params:
 *   FIRST_NAME, EMAIL, DEVICE_NAME, DEVICE_INFO, TIMESTAMP, REASON, TRUSTED_AT,
 *   BLOCK_URL ("This wasn't me" button), SECURITY_URL, SUPPORT_EMAIL, STORE_NAME,
 *   STORE_TAGLINE, COMPANY_ADDRESS, social_instagram, social_facebook, social_twitter,
 *   social_tiktok.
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
        private string $deviceAlertTemplate = '',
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
            DeviceTrustScheduler::REASON_EMAIL => 'Appareil confirmé par un code envoyé à votre e-mail',
            DeviceTrustScheduler::REASON_SUPPORT => 'Accès rétabli par notre support après vérification de votre identité',
            default => 'Activité sur votre compte',
        };

        $trustedAt = null !== $message->trustScheduledAt
            ? (new \DateTimeImmutable($message->trustScheduledAt))->format('d/m/Y à H:i')
            : '';

        $emailData = [
            'templateId' => (int) $this->deviceAlertTemplate,
            'to' => [$user->getEmail() => $user->getFullName()],
            'params' => [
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
            ],
            'subject' => 'Alerte de sécurité : nouvel appareil sur votre compte',
        ];

        // TODO: uncomment once the Brevo template exists and DEVICE_ALERT_TEMPLATE_ID is set.
        // $this->brevoMailer->sendEmail($emailData);
        unset($emailData);
    }
}
