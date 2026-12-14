<?php

declare(strict_types=1);

namespace App\Message;

final class PromoCodeOfferMessage
{
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly string $code,
        public readonly int $discountPercent,
        public readonly ?string $expiresAt,
        public readonly ?float $minOrderAmount,
        public readonly string $currency,
    ) {
    }
}
