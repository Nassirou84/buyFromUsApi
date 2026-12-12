<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ResetEmailMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use App\MessageHandler\MessageHandlerParentClass;

#[AsMessageHandler]
class SendResetEmailMessageHandler extends MessageHandlerParentClass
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
        private string $resetPasswordPagePath,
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

    public function __invoke(ResetEmailMessage $message)
    {
        $params = [
            'EXPIRY_MINUTES' => $message->expiryMinutes,
            'EMAIL' => $message->email,
            'RESET_URL' => $this->frontendURL . $this->resetPasswordPagePath . $message->resetToken,
            'FIRST_NAME' => $message->fullName,
            'STORE_NAME' => $this->websiteName,
            'STORE_TAGLINE' => $this->websiteTagline,
            'COMPANY_ADDRESS' => $this->companyAddress,
            'SUPPORT_EMAIL' => $this->supportEmail,
            'BRAND_NAME' => $this->websiteName,
            'social_instagram' => $this->socialInstagram ?? '',
            'social_facebook' => $this->socialFacebook ?? '',
            'social_twitter' => $this->socialTwitter ?? '',
            'social_tiktok' => $this->socialTikTok ?? '',
        ];

        $this->brevoMailer->sendLocalTemplateEmail(
            $message->email,
            'Réinitialisation de votre mot de passe',
            'email/reset_token_email.html.twig',
            ['params' => $params],
        );
    }
}