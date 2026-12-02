<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\IndexProductMessage;
use App\Repository\ProductRepository;
use App\Service\ElasticsearchService;
use App\Service\ProductSearchDocumentBuilder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the product's current document to Elasticsearch. An Elasticsearch failure throws, so Messenger retries the
 * message and finally moves it to the failed transport.
 */
#[AsMessageHandler]
final class IndexProductMessageHandler
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ElasticsearchService $elasticsearch,
        private readonly ProductSearchDocumentBuilder $documentBuilder,
    ) {
    }

    public function __invoke(IndexProductMessage $message): void
    {
        if (!$this->elasticsearch->isEnabled()) {
            return;
        }

        $product = $this->productRepository->findOneBy(['uid' => $message->uid]);
        if (null === $product) {
            // Deleted since the message was sent: make sure no stale document is left.
            $this->elasticsearch->deleteDocument($message->uid);

            return;
        }

        $this->elasticsearch->indexDocument($message->uid, $this->documentBuilder->build($product));
    }
}
