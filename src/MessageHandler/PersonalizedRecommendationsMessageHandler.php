<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PersonalizedRecommendationsMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class PersonalizedRecommendationsMessageHandler extends MessageHandlerParentClass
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

    public function __invoke(PersonalizedRecommendationsMessage $message): void
    {
        $params = [
            'FULL_NAME' => $message->fullName,
            'STORE_NAME' => $this->websiteName,
            'ITEMS' => array_map(static fn (array $item): array => [
                'TITLE' => $item['title'],
                'IMAGE' => $item['image'],
                'PRICE' => $item['price'],
                'VARIANT' => $item['variant'],
            ], $message->items),
            'CURRENCY' => $this->currency,
            'RECOMMENDATIONS_URL' => $this->frontendURL . '/products',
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
            'Une sélection pensée pour vous',
            'email/personalized_recommendations.html.twig',
            ['params' => $params],
        );
    }
}
