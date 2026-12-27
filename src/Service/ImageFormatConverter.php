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
    /** Generated images stay under 180 KB so the catalog pages load fast. */
    public const MAX_OUTPUT_BYTES = 180_000;
    /** JPEG qualities tried in turn, then the image is scaled down step by step. */
    private const JPEG_QUALITIES = [85, 75, 65, 55];
    private const DOWNSCALE_FACTOR = 0.85;
    private const MIN_WIDTH = 320;
    /** The longest side of a photo sent to be polished: smaller uploads faster, and text stays readable. */
    public const POLISH_INPUT_MAX_SIDE = 1280;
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

    /**
     * A photo made light before it is sent to be polished: no side longer than POLISH_INPUT_MAX_SIDE, as JPEG. One
     * already that small and light is left as it is.
     *
     * @return array{data: string, mimeType: string}
     *
     * @throws \InvalidArgumentException when the image cannot be decoded
     */
    public function toLightInput(string $data, string $mimeType): array
    {
        $size = @getimagesizefromstring($data);
        if (\strlen($data) <= self::MAX_OUTPUT_BYTES && (false === $size || max($size[0], $size[1]) <= self::POLISH_INPUT_MAX_SIDE)) {
            return $this->toModelInput($data, $mimeType);
        }
        $image = $this->decode($data, $mimeType);
        $longest = max(imagesx($image), imagesy($image));
        if ($longest > self::POLISH_INPUT_MAX_SIDE) {
            $scaled = imagescale($image, (int) round(imagesx($image) * self::POLISH_INPUT_MAX_SIDE / $longest));
            $image = $scaled instanceof \GdImage ? $scaled : $image;
        }

        // JPEG has no transparency: flatten on white rather than letting GD turn it black.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        ob_start();
        try {
            imagejpeg($flat, null, 85);

            return ['data' => (string) ob_get_contents(), 'mimeType' => 'image/jpeg'];
        } finally {
            ob_end_clean();
        }
    }

    /**
     * A basic clean-up without AI, done here in a fraction of a second: turned upright, shadows lifted a little,
     * slightly more contrast and sharpness. It draws nothing new, so text on the photo stays as it is.
     *
     * @return array{data: string, mimeType: string} a JPEG under MAX_OUTPUT_BYTES
     *
     * @throws \InvalidArgumentException when the image cannot be decoded
     */
    public function quickPolish(string $data, string $mimeType): array
    {
        $image = $this->upright($this->decode($data, $mimeType), $data, $mimeType);

        // On white: this also turns palette images into true colour, which the filters need.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        imagegammacorrect($flat, 1.0, 1.12);
        imagefilter($flat, \IMG_FILTER_CONTRAST, -6);
        imageconvolution($flat, [[0, -1, 0], [-1, 12, -1], [0, -1, 0]], 8, 0);

        return ['data' => $this->compressToJpeg($flat, self::MAX_OUTPUT_BYTES), 'mimeType' => 'image/jpeg'];
    }

    // Phones store a rotation beside the pixels, which GD ignores and re-encoding would lose.
    private function upright(\GdImage $image, string $data, string $mimeType): \GdImage
    {
        if ('image/jpeg' !== $mimeType || !\function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($data));
        $angle = match (\is_array($exif) ? ($exif['Orientation'] ?? 1) : 1) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        $rotated = 0 === $angle ? false : imagerotate($image, $angle, 0);

        return $rotated instanceof \GdImage ? $rotated : $image;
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
                // Cannot happen with real photos at 180 KB; the smallest attempt is the best we have.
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
