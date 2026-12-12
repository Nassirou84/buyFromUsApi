<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PasswordChangedMessage;
use App\Repository\UserRepository;
use App\Service\BrevoEmailService;
use DateTime;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the password-changed confirmation email built from a PasswordChangedMessage,
 * rendered locally from templates/email/password_changed.html.twig.
 */
#[AsMessageHandler]
class PasswordChangedMessageHandler extends MessageHandlerParentClass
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
            $cokiePolicy,
        );
    }

    public function __invoke(PasswordChangedMessage $message): void
    {
        $user = $this->userRepository->find($message->userId);
        if (null === $user || null === $user->getEmail()) {
            return; // account gone since the change was made
        }

        $changedAt = new DateTime();
        $params = [
            'full_name' => $user->getFullName(),
            'website_name' => $this->websiteName,
            'email' => $user->getEmail(),
            'change_date' => $changedAt->format('d/m/Y'),
            'change_time' => $changedAt->format('H:i'),
        ];

        $this->brevoMailer->sendLocalTemplateEmail(
            $user->getEmail(),
            'Confirmation de changement de mot de passe',
            'email/password_changed.html.twig',
            ['params' => $params],
        );
    }
}
