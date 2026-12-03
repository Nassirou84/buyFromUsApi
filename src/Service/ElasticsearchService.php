<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\ElasticsearchException;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function in_array;
use function is_array;
use function is_string;
use function sprintf;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Product search index in Elasticsearch, through its REST API. One document per product, identified by the product
 * uid; the mapping and the document come from ProductSearchDocumentBuilder.
 *
 * Disabled while ELASTICSEARCH_URL is empty: nothing is queued nor sent (e.g. a deployment without Elasticsearch).
 */
class ElasticsearchService
{
    private const TIMEOUT_SECONDS = 10;

    /** Cache tag of everything read from the index (search results, predictions): cleared on every write. */
    public const CACHE_TAG = 'product_search';

    private bool $indexChecked = false;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $url,
        private readonly string $index,
        private readonly string $apiKey = '',
        private readonly ?TagAwareCacheInterface $productSearchCache = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return '' !== trim($this->url);
    }

    public function getIndex(): string
    {
        return $this->index;
    }

    /**
     * Creates the index with its settings and mapping when it does not exist yet, else adds the fields the current
     * mapping has and the index lacks (once per process). The index is "dynamic: strict": without this, a document
     * carrying a field added since the index was created (e.g. the deal fields) would be rejected until someone runs
     * app:elasticsearch:reindex --recreate. Existing documents get the new fields when re-indexed.
     *
     * @throws ElasticsearchException when the index cannot take the current mapping (a field changed type or
     *                                analyzer): app:elasticsearch:reindex --recreate is then needed
     */
    public function ensureIndex(): void
    {
        if ($this->indexChecked) {
            return;
        }
        if (404 === $this->request('HEAD', '/' . $this->index, null, [200, 404])['status']) {
            $this->createIndex();
        } else {
            try {
                $this->request('PUT', '/' . $this->index . '/_mapping', ProductSearchDocumentBuilder::MAPPINGS, [200]);
            } catch (ElasticsearchException $e) {
                throw new ElasticsearchException(sprintf('The "%s" index cannot take the current mapping, run app:elasticsearch:reindex --recreate. %s', $this->index, $e->getMessage()), $e->getCode(), $e);
            }
        }
        $this->indexChecked = true;
    }

    /**
     * Drops the index (all its documents) and creates it again with the current mapping.
     *
     * @throws ElasticsearchException
     */
    public function recreateIndex(): void
    {
        $this->request('DELETE', '/' . $this->index, null, [200, 404]);
        $this->createIndex();
        $this->indexChecked = true;
        $this->clearSearchCache();
    }

    /**
     * Creates or replaces the document of a product.
     *
     * @param array<string, mixed> $document
     *
     * @throws ElasticsearchException
     */
    public function indexDocument(string $uid, array $document): void
    {
        $this->ensureIndex();
        // wait_for: the change is searchable when this returns, so the cache cleared below is not refilled with the old answer.
        $this->request('PUT', sprintf('/%s/_doc/%s?refresh=wait_for', $this->index, rawurlencode($uid)), $document, [200, 201]);
        $this->clearSearchCache();
    }

    /**
     * @throws ElasticsearchException
     */
    public function deleteDocument(string $uid): void
    {
        // A product that was never indexed answers 404: nothing to delete.
        $this->request('DELETE', sprintf('/%s/_doc/%s?refresh=wait_for', $this->index, rawurlencode($uid)), null, [200, 404]);
        $this->clearSearchCache();
    }

    /**
     * Indexes many products in one request.
     *
     * @param array<string, array<string, mixed>> $documents documents by product uid
     *
     * @return int how many documents failed
     *
     * @throws ElasticsearchException
     */
    public function bulkIndex(array $documents): int
    {
        if ([] === $documents) {
            return 0;
        }
        $this->ensureIndex();

        $lines = '';
        foreach ($documents as $uid => $document) {
            $lines .= json_encode(['index' => ['_index' => $this->index, '_id' => (string) $uid]], JSON_THROW_ON_ERROR) . "\n";
            $lines .= json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }

        $result = $this->request('POST', '/_bulk?refresh=wait_for', $lines, [200], 'application/x-ndjson');
        $this->clearSearchCache();
        if (true !== ($result['body']['errors'] ?? false)) {
            return 0;
        }

        $failed = 0;
        foreach ($result['body']['items'] ?? [] as $item) {
            if (isset($item['index']['error'])) {
                ++$failed;
            }
        }

        return $failed;
    }

    /**
     * Runs a search request body against the product index and returns the raw answer.
     *
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     *
     * @throws ElasticsearchException
     */
    public function search(array $body): array
    {
        return $this->request('POST', '/' . $this->index . '/_search', $body, [200])['body'];
    }

    /**
     * Drops every cached search result and prediction (see CACHE_TAG). A cache failure must not fail the write.
     */
    public function clearSearchCache(): void
    {
        try {
            $this->productSearchCache?->invalidateTags([self::CACHE_TAG]);
        } catch (\Throwable) {
            // Entries still expire with the pool's lifetime.
        }
    }

    private function createIndex(): void
    {
        $this->request('PUT', '/' . $this->index, [
            'settings' => ProductSearchDocumentBuilder::SETTINGS,
            'mappings' => ProductSearchDocumentBuilder::MAPPINGS,
        ], [200]);
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param list<int>                        $expected status codes that are not an error
     *
     * @return array{status: int, body: array<mixed>}
     *
     * @throws ElasticsearchException
     */
    private function request(string $method, string $path, array|string|null $body, array $expected, string $contentType = 'application/json'): array
    {
        if (!$this->isEnabled()) {
            throw new ElasticsearchException('Elasticsearch is not configured (ELASTICSEARCH_URL is empty)');
        }

        $headers = ['Content-Type' => $contentType, 'Accept' => 'application/json'];
        if ('' !== trim($this->apiKey)) {
            $headers['Authorization'] = 'ApiKey ' . trim($this->apiKey);
        }
        $options = ['headers' => $headers, 'timeout' => self::TIMEOUT_SECONDS];
        if (is_array($body)) {
            $options['body'] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (is_string($body)) {
            $options['body'] = $body;
        }

        try {
            $response = $this->httpClient->request($method, rtrim($this->url, '/') . $path, $options);
            $status = $response->getStatusCode();
            $content = 'HEAD' === $method ? [] : $response->toArray(false);
        } catch (HttpClientException $e) {
            throw new ElasticsearchException(sprintf('Elasticsearch could not be reached (%s %s): %s', $method, $path, $e->getMessage()), 0, $e);
        }

        if (!in_array($status, $expected, true)) {
            $reason = $content['error']['reason'] ?? $content['error']['type'] ?? null;
            throw new ElasticsearchException(sprintf('Elasticsearch answered %d to %s %s%s', $status, $method, $path, is_string($reason) ? ': ' . $reason : ''), $status);
        }

        return ['status' => $status, 'body' => $content];
    }
}
