<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\NewsletterSignupMessage;
use App\Service\BrevoEmailService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Adds a newly registered user to the Brevo newsletter list, when they opted in at registration
 * (the "subscribe to newsletter" toggle on the registration form).
 */
#[AsMessageHandler]
class NewsletterSignupMessageHandler
{
    public function __construct(
        private BrevoEmailService $brevoEmailService,
    ) {
    }

    public function __invoke(NewsletterSignupMessage $message): void
    {
        $this->brevoEmailService->addContact(
            $message->email,
            $message->firstName,
            $message->lastName,
        );
    }
}
