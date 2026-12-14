<?php

declare(strict_types=1);

namespace App\Message;

readonly class NewsletterSignupMessage
{
    public function __construct(
        public string $email,
        public ?string $firstName = null,
        public ?string $lastName = null,
    ) {
    }
}
