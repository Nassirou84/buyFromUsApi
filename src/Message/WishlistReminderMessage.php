<?php

declare(strict_types=1);

namespace App\Message;

final class WishlistReminderMessage
{
    /** @param list<array{title:string,image:?string,price:float,variant:?string}> $items */
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly array $items,
    ) {
    }
}
