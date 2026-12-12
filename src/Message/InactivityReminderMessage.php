<?php

declare(strict_types=1);

namespace App\Message;

final class InactivityReminderMessage
{
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly int $daysInactive,
        public readonly ?string $discountCode,
        public readonly ?int $discountPercent,
        public readonly ?string $discountExpiresAt,
    ) {
    }
}
