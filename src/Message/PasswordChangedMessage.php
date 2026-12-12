<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Security confirmation email sent after a user's password is changed, whichever flow
 * triggered it (reset link, logged-in change, or admin self-service). Routed to
 * async_default; handled by PasswordChangedMessageHandler.
 */
readonly class PasswordChangedMessage
{
    public function __construct(
        public int $userId,
    ) {
    }
}
