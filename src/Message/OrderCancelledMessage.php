<?php

declare(strict_types=1);

namespace App\Message;

readonly class OrderCancelledMessage
{
    /**
     * @param list<array{TITLE: ?string, QUANTITY: int, IMAGE: ?string}> $items
     */
    public function __construct(
        public string $orderId,
        public string $email,
        public string $fullName,
        public string $cancelledAt,
        public ?string $refundInfo,
        public array $items,
    ) {
    }
}
