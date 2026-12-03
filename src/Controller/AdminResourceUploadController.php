<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\GcsUploaderService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function in_array;
use function is_string;

/**
 * The admin resource uploader (dashboard header): stores an image, video or document for a campaign, a banner,
 * customer support or anything else in the bucket, and returns its public link to copy.
 *
 * Multipart fields: `file`, `type` (image|video|document), `purpose` (campaign|banner|customer_support|other).
 */
final class AdminResourceUploadController extends AbstractController
{
    public const TYPES = ['image', 'video', 'document'];
    public const PURPOSES = ['campaign', 'banner', 'customer_support', 'other'];

    /** Largest file per type, in bytes. PHP's upload_max_filesize (docker/php.ini) must allow the largest. */
    public const MAX_SIZES = [
        'image' => 10 * 1024 * 1024,
        'video' => 100 * 1024 * 1024,
        'document' => 25 * 1024 * 1024,
    ];

    /** MIME types accepted per type. No SVG or HTML: the bucket is public and would serve their scripts. */
    public const MIME_TYPES = [
        'image' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'],
        'video' => ['video/mp4', 'video/webm', 'video/quicktime'],
        'document' => [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'text/csv',
            'text/plain',
        ],
    ];

    #[Route('api/admin/resources/upload', name: 'app_admin_resource_upload', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function __invoke(Request $request, GcsUploaderService $gcsUploaderService): JsonResponse
    {
        $type = $request->request->get('type');
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            return $this->json(['error' => 'invalid_type'], 400);
        }

        $purpose = $request->request->get('purpose');
        if (!is_string($purpose) || !in_array($purpose, self::PURPOSES, true)) {
            return $this->json(['error' => 'invalid_purpose'], 400);
        }

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->json(['error' => 'no_file'], 400);
        }
        // A file over PHP's own limit arrives as an invalid upload, not as a large one.
        if (\UPLOAD_ERR_INI_SIZE === $file->getError() || \UPLOAD_ERR_FORM_SIZE === $file->getError()) {
            return $this->json(['error' => 'file_too_large', 'maxBytes' => self::MAX_SIZES[$type]], 413);
        }
        if (!$file->isValid()) {
            return $this->json(['error' => 'no_file'], 400);
        }

        $size = (int) $file->getSize();
        if ($size > self::MAX_SIZES[$type]) {
            return $this->json(['error' => 'file_too_large', 'maxBytes' => self::MAX_SIZES[$type]], 413);
        }

        // The MIME type is read from the content, not taken from the browser.
        $mimeType = (string) $file->getMimeType();
        if (!in_array($mimeType, self::MIME_TYPES[$type], true)) {
            return $this->json(['error' => 'unsupported_file_type'], 415);
        }

        $url = $gcsUploaderService->uploadResource($file, $type, $purpose);

        return $this->json([
            'url' => $url,
            'name' => $file->getClientOriginalName(),
            'type' => $type,
            'purpose' => $purpose,
            'mimeType' => $mimeType,
            'size' => $size,
        ], 201);
    }
}
