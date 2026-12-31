<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Exception\MetaAiException;
use App\Service\ImageFormatConverter;
use App\Service\MetaAiService;
use App\Tests\Service\ImageFormatConverterTest;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function count;
use function strlen;

use const IMAGETYPE_PNG;

/**
 * POST /api/meta-ai/generate-image. MetaAiService is mocked: these tests never make a paid call.
 */
final class MetaAiImageGenerationTest extends WebTestCase
{
    // A 1x1 transparent PNG.
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private KernelBrowser $client;
    private MetaAiService&MockObject $metaAi;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());

        $this->metaAi = $this->createMock(MetaAiService::class);
        static::getContainer()->set(MetaAiService::class, $this->metaAi);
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
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $files
     *
     * @return array<string, mixed>
     */
    private function post(array $fields, array $files = []): array
    {
        $this->client->request('POST', '/api/meta-ai/generate-image', $fields, $files, ['HTTP_ACCEPT' => 'application/json']);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function pngUpload(string $name = 'ref.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($path, base64_decode(self::PNG_BASE64, true));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    public function testAnonymousCannotGenerateImages(): void
    {
        $this->metaAi->expects(self::never())->method('generateProductImage');

        $this->post(['mode' => 'polish'], ['image' => $this->pngUpload()]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testNonAdminCannotGenerateImages(): void
    {
        $this->loginAs(['ROLE_USER']);
        $this->metaAi->expects(self::never())->method('generateProductImage');

        $this->post(['mode' => 'polish'], ['image' => $this->pngUpload()]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testPolishesTheUploadedPhotoIntoTheMainImage(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with(
                'polish',
                self::callback(static fn (Image $source): bool => 'image/png' === $source->getFormat()
                    && base64_decode(self::PNG_BASE64, true) === $source->asBinary()),
                self::callback(static fn (array $context): bool => 'Nothing Phone 4a Pro' === $context['title']
                    && 'Smartphones' === $context['subcategory']
                    && null === $context['style']),
                '1:1',
            )
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $data = $this->post(
            ['mode' => 'polish', 'title' => ' Nothing Phone 4a Pro ', 'subcategory' => 'Smartphones', 'aspectRatio' => '1:1', 'style' => 'worn'],
            ['image' => $this->pngUpload()],
        );

        self::assertResponseIsSuccessful();
        self::assertSame(['mimeType' => 'image/png', 'data' => self::PNG_BASE64], $data['image']);
    }

    public function testPolishPassesTheVariantSpecs(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with('polish', self::anything(), self::callback(static fn (array $context): bool => ['256GB', 'Black'] === $context['variantSpecs']))
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $this->post(['mode' => 'polish', 'variantSpecs' => [' 256GB ', '', 'Black']], ['image' => $this->pngUpload()]);

        self::assertResponseIsSuccessful();
    }

    public function testShowcaseDropsTheVariantSpecs(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with('showcase', self::anything(), self::callback(static fn (array $context): bool => [] === $context['variantSpecs']))
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $this->post(['mode' => 'showcase', 'style' => 'studio', 'variantSpecs' => ['256GB']], ['image' => $this->pngUpload()]);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{array<string, string>, string, bool}>
     */
    public static function editWallpaperRequests(): iterable
    {
        yield 'polish, ticked' => [['mode' => 'polish', 'editWallpaper' => '1'], 'polish', true];
        yield 'polish, not ticked' => [['mode' => 'polish'], 'polish', false];
        yield 'showcase never edits the wallpaper' => [['mode' => 'showcase', 'style' => 'studio', 'editWallpaper' => '1'], 'showcase', false];
    }

    /**
     * @param array<string, string> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('editWallpaperRequests')]
    public function testOnlyPolishPassesEditWallpaper(array $fields, string $mode, bool $editWallpaper): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with($mode, self::anything(), self::callback(static fn (array $context): bool => $editWallpaper === $context['editWallpaper']))
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $this->post([...$fields, 'title' => 'MSI Katana 15'], ['image' => $this->pngUpload()]);

        self::assertResponseIsSuccessful();
    }

    public function testGeneratesAShowcaseInTheChosenStyleWithTheSpecs(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with(
                'showcase',
                self::isInstanceOf(Image::class),
                self::callback(static fn (array $context): bool => 'specs' === $context['style']
                    && ['Screen: 6.7 in', 'Battery: 5000 mAh'] === $context['specs']
                    && 'Use a dark background' === $context['instructions']
                    && 'Samsung' === $context['brand']
                    && '<p>Big screen</p>' === $context['description']
                    && ['5G', 'Fast charging'] === $context['features']),
                null,
            )
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $this->post(
            [
                'mode' => 'showcase', 'style' => 'specs', 'specs' => ['Screen: 6.7 in', '  ', 'Battery: 5000 mAh'], 'instructions' => 'Use a dark background',
                'brand' => ' Samsung ', 'description' => '<p>Big screen</p>', 'features' => ['5G', '', 'Fast charging', ['not a string']],
            ],
            ['image' => $this->pngUpload()],
        );

        self::assertResponseIsSuccessful();
    }

    public function testShowcaseGetsTheOtherProductPhotosAsReferences(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $notAnImage = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($notAnImage, 'not an image');
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with(
                'showcase',
                self::isInstanceOf(Image::class),
                self::anything(),
                null,
                // The text file and the private-network url are skipped, not fatal.
                self::callback(static fn (array $references): bool => 2 === count($references)
                    && 'image/png' === $references[0]->getFormat()),
            )
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $this->post(
            ['mode' => 'showcase', 'style' => 'studio', 'referenceUrls' => ['http://127.0.0.1/back.png']],
            [
                'image' => $this->pngUpload(),
                'referenceImages' => [$this->pngUpload('back.png'), new UploadedFile($notAnImage, 'notes.txt', 'text/plain', null, true), $this->pngUpload('side.png')],
            ],
        );

        self::assertResponseIsSuccessful();
    }

    public function testPolishIgnoresReferences(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with('polish', self::anything(), self::anything(), null, [])
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);

        $this->post(['mode' => 'polish'], ['image' => $this->pngUpload(), 'referenceImages' => [$this->pngUpload('back.png')]]);

        self::assertResponseIsSuccessful();
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function invalidRequests(): iterable
    {
        yield 'no mode' => [[], true];
        yield 'unknown mode' => [['mode' => 'enhance'], true];
        yield 'unknown style' => [['mode' => 'showcase', 'style' => 'cartoon'], true];
        yield 'unsupported aspect ratio' => [['mode' => 'polish', 'aspectRatio' => '21:9'], true];
        yield 'instructions too long' => [['mode' => 'polish', 'instructions' => str_repeat('a', 1001)], true];
        yield 'no image' => [['mode' => 'polish'], false];
    }

    /** @param array<string, mixed> $fields */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRequests')]
    public function testRejectsInvalidRequests(array $fields, bool $withImage): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::never())->method('generateProductImage');

        $this->post($fields, $withImage ? ['image' => $this->pngUpload()] : []);

        self::assertResponseStatusCodeSame(400);
    }

    public function testRejectsAnUploadThatIsNotAnImage(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::never())->method('generateProductImage');
        $path = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($path, 'not an image');

        $this->post(['mode' => 'polish'], ['image' => new UploadedFile($path, 'notes.txt', 'text/plain', null, true)]);

        self::assertResponseStatusCodeSame(400);
    }

    /** @return iterable<string, array{string}> */
    public static function unreachableImageUrls(): iterable
    {
        yield 'local file' => ['file:///etc/passwd'];
        yield 'loopback' => ['http://127.0.0.1/image.png'];
        yield 'private network' => ['http://192.168.1.10/image.png'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableImageUrls')]
    public function testRefusesImageUrlsOutsideThePublicNetwork(string $url): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::never())->method('generateProductImage');

        $data = $this->post(['mode' => 'polish', 'imageUrl' => $url]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame($url, $data['url']);
    }

    public function testReportsWhenTheModelAnswersWithoutAnImage(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())->method('generateProductImage')->willReturn(['image' => null, 'text' => 'I cannot do that.']);

        $data = $this->post(['mode' => 'polish'], ['image' => $this->pngUpload()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('I cannot do that.', $data['message']);
    }

    public function testReportsAMetaAiFailure(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())->method('generateProductImage')->willThrowException(new MetaAiException('quota'));

        $this->post(['mode' => 'polish'], ['image' => $this->pngUpload()]);

        self::assertResponseStatusCodeSame(502);
    }

    public function testSendsAnAvifPhotoToMetaAiAsPng(): void
    {
        if (!(new ImageFormatConverter())->supportsAvif()) {
            self::markTestSkipped('GD has no AVIF support here');
        }
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->with('polish', self::callback(static fn (Image $source): bool => 'image/png' === $source->getFormat()
                && IMAGETYPE_PNG === (getimagesizefromstring($source->asBinary())[2] ?? null)))
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => self::PNG_BASE64], 'text' => null]);
        $path = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($path, ImageFormatConverterTest::encode('avif'));

        $this->post(['mode' => 'polish'], ['image' => new UploadedFile($path, 'photo.avif', 'image/avif', null, true)]);

        self::assertResponseIsSuccessful();
    }

    public function testAHeavyGeneratedImageIsCompressedUnderTheLimit(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $heavy = ImageFormatConverterTest::noise(700, 700, 'png');
        self::assertGreaterThan(ImageFormatConverter::MAX_OUTPUT_BYTES, strlen($heavy));
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->willReturn(['image' => ['mimeType' => 'image/png', 'data' => base64_encode($heavy)], 'text' => null]);

        $data = $this->post(['mode' => 'polish'], ['image' => $this->pngUpload()]);

        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $data['image']['mimeType']);
        self::assertLessThanOrEqual(ImageFormatConverter::MAX_OUTPUT_BYTES, strlen((string) base64_decode($data['image']['data'], true)));
    }

    public function testReturnsAnImageInAnotherFormatAsPng(): void
    {
        $this->loginAs(['ROLE_ADMIN']);
        $this->metaAi->expects(self::once())
            ->method('generateProductImage')
            ->willReturn(['image' => ['mimeType' => 'image/webp', 'data' => base64_encode(ImageFormatConverterTest::encode('webp'))], 'text' => null]);

        $data = $this->post(['mode' => 'polish'], ['image' => $this->pngUpload()]);

        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $data['image']['mimeType']);
        self::assertSame(IMAGETYPE_PNG, getimagesizefromstring((string) base64_decode($data['image']['data'], true))[2] ?? null);
    }
}
