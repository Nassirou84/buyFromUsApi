<?php

declare(strict_types=1);

namespace App\Message;

/**
 * (Re)index a product in Elasticsearch: its document is built when the message is handled, from the product as it
 * is then, so several updates in a row only need the last message to be right.
 */
final class IndexProductMessage
{
    public function __construct(
        public readonly string $uid,
    ) {
    }
}
