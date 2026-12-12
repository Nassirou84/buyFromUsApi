<?php

declare(strict_types=1);

namespace App\Message;

final class ReviewRequestMessage
{
    /** @param list<array{title:string,image:?string,reviewUrl:string}> $items */
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly string $orderRef,
        public readonly array $items,
    ) {
    }
}
