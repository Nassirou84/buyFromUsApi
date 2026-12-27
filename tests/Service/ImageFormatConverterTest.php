<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ImageFormatConverter;
use PHPUnit\Framework\TestCase;

final class ImageFormatConverterTest extends TestCase
{
    private ImageFormatConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new ImageFormatConverter();
    }

    /** A 4x3 red image in the given GD format. */
    public static function encode(string $format): string
    {
        $image = imagecreatetruecolor(4, 3);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 0, 0));
        ob_start();
        match ($format) {
            'avif' => imageavif($image),
            'webp' => imagewebp($image),
            'png' => imagepng($image),
            'jpeg' => imagejpeg($image),
            default => throw new \LogicException('Unknown format ' . $format),
        };

        return (string) ob_get_clean();
    }

    /** Random pixels, which compress badly: a heavy image of the given size. */
    public static function noise(int $width, int $height, string $format): string
    {
        mt_srand(42);
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        'png' === $format ? imagepng($image) : imagejpeg($image, null, 100);

        return (string) ob_get_clean();
    }

    public function testKeepsAnImageAlreadyUnderTheLimit(): void
    {
        $png = self::encode('png');

        self::assertSame(['data' => $png, 'mimeType' => 'image/png'], $this->converter->toOutput($png, 'image/png', 1000));
    }

    public function testRecompressesAHeavyImageAsJpegUnderTheLimit(): void
    {
        $png = self::noise(400, 300, 'png');
        $limit = (int) (\strlen($png) / 2);

        $result = $this->converter->toOutput($png, 'image/png', $limit);

        self::assertSame('image/jpeg', $result['mimeType']);
        self::assertLessThanOrEqual($limit, \strlen($result['data']));
        self::assertSame([400, 300], \array_slice((array) getimagesizefromstring($result['data']), 0, 2), 'quality alone was enough');
    }

    public function testScalesDownWhenQualityIsNotEnough(): void
    {
        $jpeg = self::noise(1000, 800, 'jpeg');

        $result = $this->converter->toOutput($jpeg, 'image/jpeg', 60_000);

        self::assertLessThanOrEqual(60_000, \strlen($result['data']));
        $size = (array) getimagesizefromstring($result['data']);
        self::assertLessThan(1000, $size[0]);
        self::assertEqualsWithDelta(1000 / 800, $size[0] / $size[1], 0.01, 'the aspect ratio is kept');
    }

    public function testSendsAvifToTheModelAsPng(): void
    {
        if (!$this->converter->supportsAvif()) {
            self::markTestSkipped('GD has no AVIF support here');
        }

        $result = $this->converter->toModelInput(self::encode('avif'), 'image/avif');

        self::assertSame('image/png', $result['mimeType']);
        self::assertSame([4, 3, \IMAGETYPE_PNG], \array_slice((array) getimagesizefromstring($result['data']), 0, 3));
    }

    public function testSendsFormatsTheModelReadsUnchanged(): void
    {
        $webp = self::encode('webp');

        self::assertSame(['data' => $webp, 'mimeType' => 'image/webp'], $this->converter->toModelInput($webp, 'image/webp'));
    }

    public function testShrinksALargePhotoBeforePolishing(): void
    {
        $result = $this->converter->toLightInput(self::noise(2000, 1000, 'png'), 'image/png');

        self::assertSame('image/jpeg', $result['mimeType']);
        self::assertSame([1280, 640], \array_slice((array) getimagesizefromstring($result['data']), 0, 2));

        $small = self::encode('png');
        self::assertSame(['data' => $small, 'mimeType' => 'image/png'], $this->converter->toLightInput($small, 'image/png'));
    }

    public function testQuickPolishReturnsALightJpegOfTheSameSize(): void
    {
        $result = $this->converter->quickPolish(self::encode('png'), 'image/png');

        self::assertSame('image/jpeg', $result['mimeType']);
        self::assertSame([4, 3], \array_slice((array) getimagesizefromstring($result['data']), 0, 2));
    }

    public function testReturnsPngAndJpegUnchanged(): void
    {
        $png = self::encode('png');
        $jpeg = self::encode('jpeg');

        self::assertSame(['data' => $png, 'mimeType' => 'image/png'], $this->converter->toOutput($png, 'image/png'));
        self::assertSame(['data' => $jpeg, 'mimeType' => 'image/jpeg'], $this->converter->toOutput($jpeg, 'image/jpeg'));
    }

    public function testReturnsOtherFormatsAsPng(): void
    {
        $result = $this->converter->toOutput(self::encode('webp'), 'image/webp');

        self::assertSame('image/png', $result['mimeType']);
        self::assertSame(\IMAGETYPE_PNG, getimagesizefromstring($result['data'])[2] ?? null);
    }

    public function testRejectsDataThatIsNotAnImage(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->converter->toOutput('not an image', 'image/webp');
    }
}
