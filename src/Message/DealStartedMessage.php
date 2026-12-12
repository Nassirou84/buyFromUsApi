<?php

declare(strict_types=1);

namespace App\Message;

final class DealStartedMessage
{
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly string $productTitle,
        public readonly ?string $productImage,
        public readonly float $oldPrice,
        public readonly float $newPrice,
        public readonly int $discountPercent,
        public readonly ?string $dealEndsAt,
        public readonly string $dealUrl,
        public readonly string $sourceLabel,
    ) {
    }
}
