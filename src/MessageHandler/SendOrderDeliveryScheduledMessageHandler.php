<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OrderDeliveryScheduledMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class SendOrderDeliveryScheduledMessageHandler extends MessageHandlerParentClass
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
        private string $orderDeliveryScheduledTemplateId,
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

    public function __invoke(OrderDeliveryScheduledMessage $message)
    {
        $emailData = [
            'templateId' => (int) $this->orderDeliveryScheduledTemplateId,
            'to' => [$message->email => $message->fullName],
            'params' => [
                'FULL_NAME' => $message->fullName,
                'STORE_NAME' => $this->websiteName,
                'ORDER_REF' => strtoupper($message->orderId),
                'DELIVERY_DATE' => $message->deliveryDate,
                'DELIVERY_PIN' => $message->deliveryPin,
                'ITEMS' => $message->items,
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
            'subject' => 'Votre commande arrive bientôt',
        ];

        return $this->brevoMailer->sendEmail($emailData);
    }
}
