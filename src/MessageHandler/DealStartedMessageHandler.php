<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\DealStartedMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class DealStartedMessageHandler extends MessageHandlerParentClass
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

    public function __invoke(DealStartedMessage $message): void
    {
        $params = [
            'FULL_NAME' => $message->fullName,
            'STORE_NAME' => $this->websiteName,
            'SOURCE_LABEL' => 'cart' === $message->sourceLabel ? 'de votre panier' : 'de votre liste de souhaits',
            'DEAL_ENDS_AT' => $message->dealEndsAt,
            'PRODUCT_IMAGE' => $message->productImage,
            'PRODUCT_TITLE' => $message->productTitle,
            'OLD_PRICE' => $message->oldPrice,
            'NEW_PRICE' => $message->newPrice,
            'DISCOUNT_PERCENT' => $message->discountPercent,
            'DEAL_URL' => $message->dealUrl,
            'CURRENCY' => $this->currency,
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
            'Une offre vient de démarrer',
            'email/deal_started.html.twig',
            ['params' => $params],
        );
    }
}
