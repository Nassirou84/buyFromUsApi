<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PromoCodeOfferMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class PromoCodeOfferMessageHandler extends MessageHandlerParentClass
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
            $cokiePolicy,
        );
    }

    public function __invoke(PromoCodeOfferMessage $message): void
    {
        $params = [
            'FULL_NAME' => $message->fullName,
            'CODE' => $message->code,
            'DISCOUNT_PERCENT' => $message->discountPercent,
            'EXPIRES_AT' => $message->expiresAt,
            'MIN_ORDER_AMOUNT' => $message->minOrderAmount,
            'CURRENCY' => $message->currency,
            'SHOP_URL' => $this->frontendURL,
            'STORE_NAME' => $this->websiteName,
            'STORE_TAGLINE' => $this->websiteTagline,
            'COMPANY_ADDRESS' => $this->companyAddress,
            'PRIVACY_URL' => $this->frontendURL . $this->privacyPolicy,
            'TERMS_URL' => $this->frontendURL . $this->generalTerms,
            'CONTACT_URL' => $this->frontendURL . $this->contactUs,
            'social_instagram' => $this->socialInstagram,
            'social_facebook' => $this->socialFacebook,
            'social_twitter' => $this->socialTwitter,
            'social_tiktok' => $this->socialTikTok,
        ];

        $this->brevoMailer->sendLocalTemplateEmail(
            $message->email,
            'Un code promo juste pour vous',
            'email/promo_code_offer.html.twig',
            ['params' => $params],
        );
    }
}
