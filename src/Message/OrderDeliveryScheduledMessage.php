<?php

declare(strict_types=1);

namespace App\Message;

readonly class OrderDeliveryScheduledMessage
{
    /**
     * @param list<array{TITLE: ?string, VARIANT: ?string, QUANTITY: int, IMAGE: ?string}> $items
     */
    public function __construct(
        public string $orderId,
        public string $email,
        public string $fullName,
        public string $deliveryDate,
        public string $deliveryPin,
        public array $items,
    ) {
    }
}
