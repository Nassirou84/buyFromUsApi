<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\GoodwillCreditMessage;
use App\Repository\UserRepository;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Emails the customer about a good faith store credit, rendered locally from
 * templates/email/credit_added.html.twig.
 */
#[AsMessageHandler]
class GoodwillCreditMessageHandler extends MessageHandlerParentClass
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

    public function __invoke(GoodwillCreditMessage $message): void
    {
        $user = $this->userRepository->find($message->userId);
        if (null === $user || null === $user->getEmail()) {
            return; // account gone since the credit was given
        }

        $params = [
            'FULL_NAME' => trim($user->getFullName()) ?: $user->getEmail(),
            'REASON' => sprintf(
                'Pour vous remercier de votre confiance, l\'équipe %s vous offre un crédit d\'achat. Il est déjà disponible sur votre compte.',
                $this->websiteName,
            ),
            'AMOUNT' => self::formatAmount($message->amount),
            'BALANCE' => self::formatAmount($message->balanceAfter),
            'CURRENCY' => $this->currency,
            'STORE_NAME' => $this->websiteName,
            'STORE_TAGLINE' => $this->websiteTagline,
            'COMPANY_ADDRESS' => $this->companyAddress,
            'WEBSITE_URL' => $this->frontendURL,
            'PRIVACY_URL' => $this->frontendURL . $this->privacyPolicy,
            'TERMS_URL' => $this->frontendURL . $this->generalTerms,
            'CONTACT_URL' => $this->frontendURL . $this->contactUs,
            'social_instagram' => $this->socialInstagram,
            'social_facebook' => $this->socialFacebook,
            'social_twitter' => $this->socialTwitter,
            'social_tiktok' => $this->socialTikTok,
        ];

        $this->brevoMailer->sendLocalTemplateEmail(
            $user->getEmail(),
            sprintf('Vous avez reçu un crédit d\'achat de %s %s', self::formatAmount($message->amount), $this->currency),
            'email/credit_added.html.twig',
            ['params' => $params],
        );
    }

    /** 7500 → "7 500", the French grouping used in the emails. */
    private static function formatAmount(int $amount): string
    {
        return number_format($amount, 0, ',', ' ');
    }
}
