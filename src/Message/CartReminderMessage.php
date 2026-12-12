<?php

declare(strict_types=1);

namespace App\Message;

final class CartReminderMessage
{
    /** @param list<array{title:string,image:?string,price:float,quantity:int,variant:?string}> $items */
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly array $items,
        public readonly float $subtotal,
    ) {
    }
}
