<?php

declare(strict_types=1);

namespace App\Service;

use Google\Cloud\Core\Exception\NotFoundException;
use Google\Cloud\Storage\StorageClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\SluggerInterface;

use function sprintf;
use function strlen;

use const PATHINFO_FILENAME;

class GcsUploaderService
{
    private $storageBucket;

    public function __construct(
        string $keyFilePath,
        string $bucketName,
        private readonly SluggerInterface $sluggerInterface,
    ) {
        $storage = new StorageClient([
            'keyFilePath' => $keyFilePath,
        ]);
        $this->storageBucket = $storage->bucket($bucketName);
    }

    public function upload(UploadedFile $file): string
    {
        $originalFilename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeFilename = $this->sluggerInterface->slug($originalFilename);
        $fileName = sprintf('%s-%s.%s', $safeFilename, uniqid(), $file->guessExtension() ?? 'png');

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Uploads an order-processing image under "images/orders/{orderUid}/" and returns its public URL.
     */
    public function uploadOrderProcessingImage(UploadedFile $file, string $orderUid): string
    {
        $originalFilename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeFilename = $this->sluggerInterface->slug($originalFilename);
        $safeOrderUid = $this->sluggerInterface->slug($orderUid);
        $fileName = sprintf(
            'images/orders/%s/%s-%s.%s',
            $safeOrderUid,
            $safeFilename,
            uniqid(),
            $file->guessExtension() ?? 'png',
        );

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Uploads the photo a driver took when dropping a returned item off at the facility, under
     * "images/returns/{returnUid}/drop-off/", and returns its public URL.
     */
    public function uploadReturnDropOffImage(UploadedFile $file, string $returnUid): string
    {
        $fileName = sprintf(
            'images/returns/%s/drop-off/%s.%s',
            $this->sluggerInterface->slug($returnUid),
            uniqid(),
            $file->guessExtension() ?? 'jpg',
        );

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Uploads a product image under "images/products/{slug}/" and returns its public URL.
     */
    public function uploadProductImage(UploadedFile $file, string $slug): string
    {
        $originalFilename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeFilename = $this->sluggerInterface->slug($originalFilename);
        $safeSlug = $this->sluggerInterface->slug($slug);
        $fileName = sprintf(
            'images/products/%s/%s-%s.%s',
            $safeSlug,
            $safeFilename,
            uniqid(),
            $file->guessExtension() ?? 'png',
        );

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Uploads a shopping-request image under "request/{uid}/" and returns its public URL.
     */
    public function uploadShoppingRequestImage(UploadedFile $file, string $uid): string
    {
        $originalFilename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeFilename = $this->sluggerInterface->slug($originalFilename);
        $safeUid = $this->sluggerInterface->slug($uid);
        $fileName = sprintf(
            'images/request/%s/%s-%s.%s',
            $safeUid,
            $safeFilename,
            uniqid(),
            $file->guessExtension() ?? 'png',
        );

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Uploads a rating image under "images/ratings/{uid}/" and returns its public URL.
     */
    public function uploadRatingImage(UploadedFile $file, string $uid): string
    {
        $originalFilename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeFilename = $this->sluggerInterface->slug($originalFilename);
        $safeUid = $this->sluggerInterface->slug($uid);
        $fileName = sprintf(
            'images/ratings/%s/%s-%s.%s',
            $safeUid,
            $safeFilename,
            uniqid(),
            $file->guessExtension() ?? 'png',
        );

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Uploads a resource from the admin resource uploader under "resources/{purpose}/{type}s/" and returns its
     * public URL. The caller has already checked the type, purpose, size and MIME type.
     */
    public function uploadResource(UploadedFile $file, string $type, string $purpose): string
    {
        $originalFilename = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeFilename = (string) $this->sluggerInterface->slug($originalFilename)->lower();
        $fileName = sprintf(
            'resources/%s/%ss/%s-%s.%s',
            $this->sluggerInterface->slug($purpose)->lower(),
            $this->sluggerInterface->slug($type)->lower(),
            '' !== $safeFilename ? $safeFilename : 'file',
            uniqid(),
            $file->guessExtension() ?? $file->getClientOriginalExtension(),
        );

        $this->storageBucket->upload(
            fopen($file->getPathname(), 'r'),
            [
                'name' => $fileName,
                'metadata' => [
                    'contentType' => $file->getMimeType(),
                ],
            ],
        );

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }

    /**
     * Deletes the object behind a public bucket URL. URLs that do not belong to this
     * bucket (e.g. external images) are left alone. Returns whether an object was deleted.
     */
    public function deleteByUrl(string $url): bool
    {
        $prefix = sprintf('https://storage.googleapis.com/%s/', $this->storageBucket->name());
        if (!str_starts_with($url, $prefix)) {
            return false;
        }

        $objectName = urldecode(strtok(substr($url, strlen($prefix)), '?#'));
        if ('' === $objectName) {
            return false;
        }

        try {
            $this->storageBucket->object($objectName)->delete();
        } catch (NotFoundException) {
            return false;
        }

        return true;
    }

    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * Uploads a base64 data URI (e.g. "data:image/jpeg;base64,...") and returns its public URL.
     */
    public function uploadDataUri(string $dataUri, string $baseName = 'image'): string
    {
        if (!preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.+)$#is', $dataUri, $matches)) {
            throw new \InvalidArgumentException('Invalid image data URI.');
        }

        $mimeType = strtolower($matches[1]);
        $content = base64_decode($matches[2], true);
        if ($content === false) {
            throw new \InvalidArgumentException('Invalid base64 image content.');
        }

        $extension = self::MIME_EXTENSIONS[$mimeType] ?? 'png';
        $safeName = $this->sluggerInterface->slug($baseName);
        $fileName = sprintf('%s-%s.%s', $safeName, uniqid(), $extension);

        $this->storageBucket->upload($content, [
            'name' => $fileName,
            'metadata' => [
                'contentType' => $mimeType,
            ],
        ]);

        return sprintf('https://storage.googleapis.com/%s/%s', $this->storageBucket->name(), $fileName);
    }
}