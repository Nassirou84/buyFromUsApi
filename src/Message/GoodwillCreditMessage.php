<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Tells a customer they received a good faith store credit from the team. Routed to
 * async_default; handled by GoodwillCreditMessageHandler (templates/email/credit_added.html.twig).
 */
readonly class GoodwillCreditMessage
{
    public function __construct(
        public int $userId,
        /** Credit given, in whole currency units. */
        public int $amount,
        /** Customer balance right after the credit. */
        public int $balanceAfter,
    ) {
    }
}
