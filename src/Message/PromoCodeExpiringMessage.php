<?php

declare(strict_types=1);

namespace App\Message;

final class PromoCodeExpiringMessage
{
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly string $code,
        public readonly int $discountPercent,
        public readonly string $expiresAt,
    ) {
    }
}
