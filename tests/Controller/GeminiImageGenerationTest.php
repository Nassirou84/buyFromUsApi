<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Service\GeminiService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\AI\Platform\Exception\RuntimeException as PlatformRuntimeException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * POST /api/gemini/generate-image. Gemini itself is mocked: these tests never make a paid call.
 */
final class GeminiImageGenerationTest extends WebTestCase
{
    // A 1x1 transparent PNG.
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private KernelBrowser $client;
    private GeminiService&MockObject $gemini;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $this->gemini = $this->createMock(GeminiService::class);
        static::getContainer()->set(GeminiService::class, $this->gemini);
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

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, mixed>  $files
     *
     * @return array<string, mixed>
     */
    private function post(array $fields, array $files = []): array
    {
        $this->client->request('POST', '/api/gemini/generate-image', $fields, $files, ['HTTP_ACCEPT' => 'application/json']);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function pngUpload(string $name = 'ref.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($path, base64_decode(self::PNG_BASE64));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    public function testAnonymousCannotGenerateImages(): void
    {
        $this->gemini->expects(self::never())->method('generateImage');

        $this->post(['prompt' => 'A phone on a desk']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testNonAdminCannotGenerateImages(): void
    {
        $this->loginAs(['ROLE_USER']);
        $this->gemini->expects(self::never())->method('generateImage');

        $this->post(['prompt' => 'A phone on a desk']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testGeneratesAnImageFromAPromptAndReferenceImages(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::once())
            ->method('generateImage')
            ->with(
                'The case on a marble table',
                self::callback(static fn (array $refs): bool => 1 === \count($refs)
                    && $refs[0] instanceof Image
                    && 'image/png' === $refs[0]->getFormat()
                    && base64_decode(self::PNG_BASE64) === $refs[0]->asBinary()),
                '4:3',
            )
            ->willReturn(['images' => [['mimeType' => 'image/png', 'data' => self::PNG_BASE64]], 'text' => 'Here it is']);

        $data = $this->post(
            ['prompt' => '  The case on a marble table ', 'aspectRatio' => '4:3'],
            ['images' => [$this->pngUpload()]],
        );

        self::assertResponseIsSuccessful();
        self::assertSame([['mimeType' => 'image/png', 'data' => self::PNG_BASE64]], $data['images']);
        self::assertSame('Here it is', $data['text']);
    }

    public function testRequiresAPrompt(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::never())->method('generateImage');

        $this->post(['prompt' => '   ']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testRejectsAnUnsupportedAspectRatio(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::never())->method('generateImage');

        $this->post(['prompt' => 'x', 'aspectRatio' => '21:9']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testLimitsTheNumberOfReferenceImages(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::never())->method('generateImage');

        $this->post(
            ['prompt' => 'x', 'imageUrls' => ['https://example.com/a.png', 'https://example.com/b.png']],
            ['images' => [$this->pngUpload(), $this->pngUpload(), $this->pngUpload()]],
        );

        self::assertResponseStatusCodeSame(400);
    }

    public function testRejectsReferencesThatAreNotImages(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::never())->method('generateImage');
        $path = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($path, 'not an image');

        $this->post(['prompt' => 'x'], ['images' => [new UploadedFile($path, 'notes.txt', 'text/plain', null, true)]]);

        self::assertResponseStatusCodeSame(400);
    }

    /** @return iterable<string, array{string}> */
    public static function unreachableReferenceUrls(): iterable
    {
        yield 'local file' => ['file:///etc/passwd'];
        yield 'loopback' => ['http://127.0.0.1/image.png'];
        yield 'private network' => ['http://192.168.1.10/image.png'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableReferenceUrls')]
    public function testRefusesReferenceUrlsOutsideThePublicNetwork(string $url): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::never())->method('generateImage');

        $data = $this->post(['prompt' => 'x', 'imageUrls' => [$url]]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame($url, $data['url']);
    }

    public function testReportsWhenTheModelAnswersWithoutAnImage(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::once())->method('generateImage')->willReturn(['images' => [], 'text' => 'I cannot draw that.']);

        $data = $this->post(['prompt' => 'x']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('I cannot draw that.', $data['message']);
    }

    public function testReportsAGeminiFailure(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->gemini->expects(self::once())->method('generateImage')->willThrowException(new PlatformRuntimeException('quota'));

        $this->post(['prompt' => 'x']);

        self::assertResponseStatusCodeSame(502);
    }
}
