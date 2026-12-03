<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Exception\ElasticsearchException;
use App\Service\ElasticsearchService;
use App\Service\ProductSearchDocumentBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Elasticsearch REST calls; the HTTP client is mocked, no server is needed.
 */
final class ElasticsearchServiceTest extends TestCase
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /**
     * @param list<MockResponse> $responses
     */
    private function service(array $responses, string $apiKey = ''): ElasticsearchService
    {
        $this->requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? new JsonMockResponse([], ['http_code' => 500]);
        });

        return new ElasticsearchService($client, 'http://es.test:9200/', 'products', $apiKey);
    }

    private static function ok(array $body = ['result' => 'created'], int $status = 200): JsonMockResponse
    {
        return new JsonMockResponse($body, ['http_code' => $status]);
    }

    public function testCreatesTheMissingIndexThenIndexesTheDocumentByUid(): void
    {
        $service = $this->service([new MockResponse('', ['http_code' => 404]), self::ok(['acknowledged' => true]), self::ok([], 201), self::ok([], 200)], 'aWQ6a2V5');

        $service->indexDocument('P/1', ['uid' => 'P/1', 'title' => 'Écran']);
        $service->indexDocument('P-2', ['uid' => 'P-2']);

        self::assertSame(
            [['HEAD', 'http://es.test:9200/products'], ['PUT', 'http://es.test:9200/products'], ['PUT', 'http://es.test:9200/products/_doc/P%2F1?refresh=wait_for'], ['PUT', 'http://es.test:9200/products/_doc/P-2?refresh=wait_for']],
            array_map(static fn (array $r): array => [$r['method'], $r['url']], $this->requests),
            'the index is checked once per process',
        );
        $created = json_decode((string) $this->requests[1]['options']['body'], true);
        self::assertSame(ProductSearchDocumentBuilder::MAPPINGS['properties']['title'], $created['mappings']['properties']['title']);
        self::assertSame('french_folded', $created['mappings']['properties']['description']['analyzer']);
        self::assertSame('{"uid":"P/1","title":"Écran"}', $this->requests[2]['options']['body']);
        self::assertContains('Authorization: ApiKey aWQ6a2V5', $this->requests[2]['options']['headers']);
    }

    public function testDeletingADocumentThatIsNotThereIsFine(): void
    {
        $service = $this->service([new JsonMockResponse(['result' => 'not_found'], ['http_code' => 404])]);

        $service->deleteDocument('P-1');

        self::assertSame('DELETE', $this->requests[0]['method']);
        self::assertSame('http://es.test:9200/products/_doc/P-1?refresh=wait_for', $this->requests[0]['url']);
    }

    public function testAnErrorAnswerThrowsWithTheReason(): void
    {
        // Index there, mapping up to date, then the document is refused.
        $service = $this->service([self::ok([]), self::ok(['acknowledged' => true]), new JsonMockResponse(['error' => ['type' => 'strict_dynamic_mapping_exception', 'reason' => 'mapping set to strict']], ['http_code' => 400])]);

        $this->expectException(ElasticsearchException::class);
        $this->expectExceptionMessage('mapping set to strict');
        $service->indexDocument('P-1', ['unknown' => true]);
    }

    public function testAnExistingIndexGetsTheFieldsAddedSinceItWasCreated(): void
    {
        $service = $this->service([self::ok([]), self::ok(['acknowledged' => true]), self::ok([], 201)]);

        $service->indexDocument('P-1', ['uid' => 'P-1', 'onDeal' => true]);

        self::assertSame(
            [['HEAD', 'http://es.test:9200/products'], ['PUT', 'http://es.test:9200/products/_mapping'], ['PUT', 'http://es.test:9200/products/_doc/P-1?refresh=wait_for']],
            array_map(static fn (array $r): array => [$r['method'], $r['url']], $this->requests),
        );
        $mapping = json_decode((string) $this->requests[1]['options']['body'], true);
        self::assertSame(['type' => 'boolean'], $mapping['properties']['onDeal'], 'e.g. the deal fields, without --recreate');
        self::assertSame('strict', $mapping['dynamic']);
    }

    public function testAMappingTheIndexCannotTakeAsksForARecreate(): void
    {
        $service = $this->service([self::ok([]), new JsonMockResponse(['error' => ['type' => 'illegal_argument_exception', 'reason' => 'mapper [title] cannot be changed']], ['http_code' => 400])]);

        $this->expectException(ElasticsearchException::class);
        $this->expectExceptionMessageMatches('/reindex --recreate.*cannot be changed/');
        $service->ensureIndex();
    }

    public function testAnUnreachableServerThrows(): void
    {
        $service = $this->service([new MockResponse('', ['error' => 'Connection refused'])]);

        $this->expectException(ElasticsearchException::class);
        $this->expectExceptionMessage('could not be reached');
        $service->deleteDocument('P-1');
    }

    public function testBulkIndexSendsNdjsonAndCountsFailures(): void
    {
        // Index there, mapping up to date, then the bulk request.
        $service = $this->service([self::ok([]), self::ok(['acknowledged' => true]), self::ok(['errors' => true, 'items' => [
            ['index' => ['_id' => 'P-1', 'status' => 201]],
            ['index' => ['_id' => 'P-2', 'status' => 400, 'error' => ['type' => 'mapper_parsing_exception']]],
        ]])]);

        $failed = $service->bulkIndex(['P-1' => ['uid' => 'P-1'], 'P-2' => ['uid' => 'P-2']]);

        self::assertSame(1, $failed);
        self::assertSame('http://es.test:9200/_bulk?refresh=wait_for', $this->requests[2]['url']);
        self::assertSame(
            "{\"index\":{\"_index\":\"products\",\"_id\":\"P-1\"}}\n{\"uid\":\"P-1\"}\n{\"index\":{\"_index\":\"products\",\"_id\":\"P-2\"}}\n{\"uid\":\"P-2\"}\n",
            $this->requests[2]['options']['body'],
        );
        self::assertContains('Content-Type: application/x-ndjson', $this->requests[2]['options']['headers']);
    }

    public function testRecreateDropsAndCreatesTheIndex(): void
    {
        $service = $this->service([self::ok(['acknowledged' => true]), self::ok(['acknowledged' => true])]);

        $service->recreateIndex();

        self::assertSame([['DELETE', 'http://es.test:9200/products'], ['PUT', 'http://es.test:9200/products']], array_map(static fn (array $r): array => [$r['method'], $r['url']], $this->requests));
    }

    public function testDisabledWithoutUrl(): void
    {
        $service = new ElasticsearchService(new MockHttpClient(), '', 'products');

        self::assertFalse($service->isEnabled());
        $this->expectException(ElasticsearchException::class);
        $service->deleteDocument('P-1');
    }
}
