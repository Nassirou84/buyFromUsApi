<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RemoveProductFromIndexMessage;
use App\Service\ElasticsearchService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class RemoveProductFromIndexMessageHandler
{
    public function __construct(
        private readonly ElasticsearchService $elasticsearch,
    ) {
    }

    public function __invoke(RemoveProductFromIndexMessage $message): void
    {
        if ($this->elasticsearch->isEnabled()) {
            $this->elasticsearch->deleteDocument($message->uid);
        }
    }
}
