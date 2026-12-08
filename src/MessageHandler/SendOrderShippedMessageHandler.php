<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OrderShippedMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class SendOrderShippedMessageHandler extends MessageHandlerParentClass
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
        private string $orderShippedTemplateId,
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

    public function __invoke(OrderShippedMessage $message)
    {
        $emailData = [
            'templateId' => (int) $this->orderShippedTemplateId,
            'to' => [$message->email => $message->fullName],
            'params' => [
                'FULL_NAME' => $message->fullName,
                'STORE_NAME' => $this->websiteName,
                'ORDER_REF' => strtoupper($message->orderId),
                'SHIPPED_AT' => $message->shippedAt,
                'ESTIMATED_DELIVERY' => $message->estimatedDelivery,
                'ITEMS' => $message->items,
                'TRACKING_URL' => $this->frontendURL . '/tracking/?order=' . $message->orderId . '&email=' . $message->email,
                'HELP_URL' => $this->frontendURL . $this->supportUrl,
                'ACCOUNT_ORDER_URL' => $this->frontendURL . '/user/orders/',
                'STORE_TAGLINE' => $this->websiteTagline,
                'COMPANY_ADDRESS' => $this->companyAddress,
                'PRIVACY_URL' => $this->frontendURL . $this->privacyPolicy,
                'TERMS_URL' => $this->frontendURL . $this->generalTerms,
                'CONTACT_URL' => $this->frontendURL . $this->contactUs,
                'social_instagram' => $this->socialInstagram,
                'social_facebook' => $this->socialFacebook,
                'social_twitter' => $this->socialTwitter,
                'social_tiktok' => $this->socialTikTok,
            ],
            'subject' => 'Votre commande a été expédiée',
        ];

        return $this->brevoMailer->sendEmail($emailData);
    }
}
