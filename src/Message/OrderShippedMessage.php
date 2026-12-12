<?php

declare(strict_types=1);

namespace App\Message;

readonly class OrderShippedMessage
{
    /**
     * @param list<array{TITLE: ?string, VARIANT: ?string, QUANTITY: int, IMAGE: ?string}> $items
     */
    public function __construct(
        public string $orderId,
        public string $email,
        public string $fullName,
        public string $shippedAt,
        public string $estimatedDelivery,
        public array $items,
    ) {
    }
}
