<?php

declare(strict_types=1);

namespace App\Message;

class DriverDeliveryScheduledMessage
{
    public function __construct(
        public string $email,
        public string $fullName,
        public int $deliveriesCount,
        public string $scheduledFor,
    ) {
    }
}
