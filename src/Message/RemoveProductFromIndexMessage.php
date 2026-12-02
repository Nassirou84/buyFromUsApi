<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Remove a deleted product's document from Elasticsearch.
 */
final class RemoveProductFromIndexMessage
{
    public function __construct(
        public readonly string $uid,
    ) {
    }
}
