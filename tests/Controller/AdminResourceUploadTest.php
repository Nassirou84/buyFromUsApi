<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Service\GcsUploaderService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * POST /api/admin/resources/upload. The bucket is mocked: nothing is uploaded.
 */
final class AdminResourceUploadTest extends WebTestCase
{
    // A 1x1 transparent PNG.
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private KernelBrowser $client;
    private GcsUploaderService&MockObject $gcs;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $this->gcs = $this->createMock(GcsUploaderService::class);
        static::getContainer()->set(GcsUploaderService::class, $this->gcs);
    }

    private function loginAs(array $roles): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setEmail('admin@test.com')
            ->setFirstName('Test')
            ->setLastName('Admin')
            ->setRoles($roles)
            ->setPassword('x');
        $em->persist($user);
        $em->flush();
        $this->client->loginUser($user, 'api');
    }

    private static function upload(string $content, string $name, string $clientMime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'res');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, $clientMime, null, true);
    }

    private static function png(): UploadedFile
    {
        return self::upload((string) base64_decode(self::PNG_BASE64, true), 'Summer Sale.png', 'image/png');
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $files
     *
     * @return array<string, mixed>
     */
    private function post(array $fields, array $files = []): array
    {
        $this->client->request('POST', '/api/admin/resources/upload', $fields, $files, ['HTTP_ACCEPT' => 'application/json']);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    public function testRequiresAnAdmin(): void
    {
        $this->gcs->expects(self::never())->method('uploadResource');
        $this->post(['type' => 'image', 'purpose' => 'banner'], ['file' => self::png()]);
        self::assertResponseStatusCodeSame(401);

        $this->loginAs(['ROLE_USER']);
        $this->post(['type' => 'image', 'purpose' => 'banner'], ['file' => self::png()]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testUploadsAnImageAndReturnsItsLink(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $url = 'https://storage.googleapis.com/bucket/resources/campaign/images/summer-sale-abc.png';
        $this->gcs->expects(self::once())
            ->method('uploadResource')
            ->with(self::isInstanceOf(UploadedFile::class), 'image', 'campaign')
            ->willReturn($url);

        $body = $this->post(['type' => 'image', 'purpose' => 'campaign'], ['file' => self::png()]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($url, $body['url']);
        self::assertSame('Summer Sale.png', $body['name']);
        self::assertSame('image/png', $body['mimeType']);
        self::assertSame('campaign', $body['purpose']);
    }

    public function testUploadsADocument(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gcs->expects(self::once())->method('uploadResource')->with(self::anything(), 'document', 'customer_support')->willReturn('https://storage.googleapis.com/b/doc.txt');

        $this->post(['type' => 'document', 'purpose' => 'customer_support'], ['file' => self::upload("Return policy\n", 'policy.txt', 'text/plain')]);

        self::assertResponseStatusCodeSame(201);
    }

    /** @return iterable<string, array{array<string, string>, bool, int, string}> */
    public static function invalidRequests(): iterable
    {
        yield 'unknown type' => [['type' => 'audio', 'purpose' => 'banner'], true, 400, 'invalid_type'];
        yield 'missing type' => [['purpose' => 'banner'], true, 400, 'invalid_type'];
        yield 'unknown purpose' => [['type' => 'image', 'purpose' => 'blog'], true, 400, 'invalid_purpose'];
        yield 'no file' => [['type' => 'image', 'purpose' => 'other'], false, 400, 'no_file'];
        // The content decides, not the chosen type: a PNG is not a video.
        yield 'image sent as a video' => [['type' => 'video', 'purpose' => 'campaign'], true, 415, 'unsupported_file_type'];
        yield 'image sent as a document' => [['type' => 'document', 'purpose' => 'other'], true, 415, 'unsupported_file_type'];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('invalidRequests')]
    public function testRejectsAnInvalidRequest(array $fields, bool $withFile, int $status, string $error): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gcs->expects(self::never())->method('uploadResource');

        $body = $this->post($fields, $withFile ? ['file' => self::png()] : []);

        self::assertResponseStatusCodeSame($status);
        self::assertSame($error, $body['error']);
    }

    public function testRejectsAnHtmlFileEvenAsADocument(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gcs->expects(self::never())->method('uploadResource');

        $body = $this->post(
            ['type' => 'document', 'purpose' => 'other'],
            ['file' => self::upload('<!doctype html><html><script>alert(1)</script></html>', 'page.txt', 'text/plain')],
        );

        self::assertResponseStatusCodeSame(415);
        self::assertSame('unsupported_file_type', $body['error']);
    }
}
