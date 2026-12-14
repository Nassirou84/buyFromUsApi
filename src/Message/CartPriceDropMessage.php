<?php

declare(strict_types=1);

namespace App\Message;

final class CartPriceDropMessage
{
    /** @param list<array{title:string,image:?string,oldPrice:float,newPrice:float,discountPercent:int,variant:?string}> $items */
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly array $items,
        public readonly int $maxDiscountPercent,
    ) {
    }
}
