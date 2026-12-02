<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Keeps AI image generation within the formats each side handles: the image model does not read AVIF, and the
 * catalog only stores PNG or JPEG, so AVIF sources become PNG before they are sent and any other output
 * format becomes PNG before it is returned. Every returned image is also kept under MAX_OUTPUT_BYTES.
 */
class ImageFormatConverter
{
    public const OUTPUT_MIME_TYPES = ['image/png', 'image/jpeg'];
    /** Generated images stay under 1 MB so the catalog pages load fast. */
    public const MAX_OUTPUT_BYTES = 1_000_000;
    /** JPEG qualities tried in turn, then the image is scaled down step by step. */
    private const JPEG_QUALITIES = [85, 75, 65, 55];
    private const DOWNSCALE_FACTOR = 0.85;
    private const MIN_WIDTH = 320;
    /** What the image model reads as is. */
    private const MODEL_INPUT_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function supportsAvif(): bool
    {
        return \function_exists('imagecreatefromavif') && (gd_info()['AVIF Support'] ?? false);
    }

    /**
     * @return array{data: string, mimeType: string} the image in a format the image model reads
     *
     * @throws \InvalidArgumentException when the image cannot be decoded
     */
    public function toModelInput(string $data, string $mimeType): array
    {
        if (\in_array($mimeType, self::MODEL_INPUT_MIME_TYPES, true)) {
            return ['data' => $data, 'mimeType' => $mimeType];
        }

        return ['data' => $this->toPng($data, $mimeType), 'mimeType' => 'image/png'];
    }

    /**
     * @return array{data: string, mimeType: string} the image as PNG or JPEG, under $maxBytes: a heavier image is
     *                                               re-encoded as JPEG, then scaled down until it fits
     *
     * @throws \InvalidArgumentException when the image cannot be decoded
     */
    public function toOutput(string $data, string $mimeType, int $maxBytes = self::MAX_OUTPUT_BYTES): array
    {
        if (\in_array($mimeType, self::OUTPUT_MIME_TYPES, true)) {
            $output = ['data' => $data, 'mimeType' => $mimeType];
        } else {
            $output = ['data' => $this->toPng($data, $mimeType), 'mimeType' => 'image/png'];
        }

        if (\strlen($output['data']) <= $maxBytes) {
            return $output;
        }

        return ['data' => $this->compressToJpeg($this->decode($data, $mimeType), $maxBytes), 'mimeType' => 'image/jpeg'];
    }

    // The generated images are opaque (Meta always returns an opaque background), so JPEG loses nothing visible.
    private function compressToJpeg(\GdImage $image, int $maxBytes): string
    {
        $jpeg = '';
        while (true) {
            // JPEG has no transparency: flatten on white rather than letting GD turn it black.
            $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

            foreach (self::JPEG_QUALITIES as $quality) {
                ob_start();
                try {
                    imagejpeg($flat, null, $quality);
                    $jpeg = (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
                if (\strlen($jpeg) <= $maxBytes) {
                    return $jpeg;
                }
            }

            $width = (int) floor(imagesx($image) * self::DOWNSCALE_FACTOR);
            if ($width < self::MIN_WIDTH) {
                // Cannot happen with real photos at 1 MB; the smallest attempt is the best we have.
                return $jpeg;
            }
            $scaled = imagescale($image, $width);
            if (!$scaled instanceof \GdImage) {
                return $jpeg;
            }
            $image = $scaled;
        }
    }

    // PNG keeps transparency, which product cut-outs may have.
    private function toPng(string $data, string $mimeType): string
    {
        $image = $this->decode($data, $mimeType);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        try {
            imagepng($image);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function decode(string $data, string $mimeType): \GdImage
    {
        if ('image/avif' === $mimeType) {
            if (!$this->supportsAvif()) {
                throw new \InvalidArgumentException('AVIF images are not supported on this server');
            }
            // imagecreatefromstring() does not detect AVIF, so go through a file.
            $path = tempnam(sys_get_temp_dir(), 'avif');
            try {
                file_put_contents($path, $data);
                $image = @imagecreatefromavif($path);
            } finally {
                @unlink($path);
            }
        } else {
            $image = @imagecreatefromstring($data);
        }

        if (!$image instanceof \GdImage) {
            throw new \InvalidArgumentException(sprintf('Could not decode the %s image', $mimeType));
        }

        return $image;
    }
}
