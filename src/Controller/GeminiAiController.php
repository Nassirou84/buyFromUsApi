<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use App\Service\GeminiService;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Route('api/gemini', name: 'app_gemini_ai')]
#[IsGranted('ROLE_ADMIN')]
final class GeminiAiController extends AbstractController
{
    private const MAX_PROMPT_LENGTH = 2000;
    private const MAX_REFERENCE_IMAGES = 4;
    private const MAX_REFERENCE_BYTES = 10 * 1024 * 1024;
    private const REFERENCE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    #[Route('/generate-product-content', name: 'app_gemini_generate_product_content', methods: ['POST'])]
    public function generateProductContent(
        Request $request,
        GeminiService $geminiService
    ): Response {
        $data = json_decode($request->getContent(), true);

        if (empty($data)) {
            return new JsonResponse(['error' => 'No data provided'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $product = $geminiService->generateProductContentFor($data);
        } catch (\JsonException $e) {
            return new JsonResponse(['error' => 'Invalid JSON returned by the AI'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse($product);
    }

    #[Route('/generate-product-content-from-title', name: 'app_gemini_generate_product_content_from_title', methods: ['POST'])]
    public function generateProductContentFromTitle(
        Request $request,
        GeminiService $geminiService
    ): Response {
        $data = json_decode($request->getContent(), true);

        if (empty($data['title'])) {
            return new JsonResponse(['error' => 'No title provided'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $product = $geminiService->generateProductContentFromTitle($data['title']);
        } catch (\JsonException $e) {
            return new JsonResponse(['error' => 'Invalid JSON returned by the AI'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse($product);
    }

    /**
     * multipart/form-data: `prompt` (required), `aspectRatio` (optional), reference images as uploaded
     * `images[]` files and/or remote `imageUrls[]` (for example photos scraped from Amazon).
     */
    #[Route('/generate-image', name: 'app_gemini_generate_image', methods: ['POST'])]
    public function generateImage(
        Request $request,
        GeminiService $geminiService,
        HttpClientInterface $httpClient,
    ): Response {
        $prompt = trim((string) $request->request->get('prompt', ''));
        if ('' === $prompt) {
            return new JsonResponse(['error' => 'No prompt provided'], Response::HTTP_BAD_REQUEST);
        }
        if (mb_strlen($prompt) > self::MAX_PROMPT_LENGTH) {
            return new JsonResponse(['error' => 'The prompt is too long'], Response::HTTP_BAD_REQUEST);
        }

        $aspectRatio = $request->request->get('aspectRatio');
        if (null !== $aspectRatio && '' !== $aspectRatio && !\in_array($aspectRatio, GeminiService::IMAGE_ASPECT_RATIOS, true)) {
            return new JsonResponse(['error' => 'Unsupported aspect ratio'], Response::HTTP_BAD_REQUEST);
        }

        $uploads = array_values(array_filter(
            (array) ($request->files->all()['images'] ?? []),
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        ));
        $urls = array_values(array_filter(
            (array) ($request->request->all()['imageUrls'] ?? []),
            static fn (mixed $url): bool => \is_string($url) && '' !== $url,
        ));
        if (\count($uploads) + \count($urls) > self::MAX_REFERENCE_IMAGES) {
            return new JsonResponse(
                ['error' => sprintf('At most %d reference images are allowed', self::MAX_REFERENCE_IMAGES)],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $references = [];
        foreach ($uploads as $upload) {
            $mimeType = $upload->isValid() ? $upload->getMimeType() : null;
            if (!\in_array($mimeType, self::REFERENCE_MIME_TYPES, true) || $upload->getSize() > self::MAX_REFERENCE_BYTES) {
                return new JsonResponse(['error' => 'Reference images must be PNG, JPEG or WebP, up to 10 MB'], Response::HTTP_BAD_REQUEST);
            }
            $references[] = new Image((string) file_get_contents($upload->getPathname()), $mimeType);
        }
        foreach ($urls as $url) {
            $image = $this->downloadReference($httpClient, $url);
            if (null === $image) {
                return new JsonResponse(['error' => 'Could not load a reference image', 'url' => $url], Response::HTTP_BAD_REQUEST);
            }
            $references[] = $image;
        }

        try {
            $result = $geminiService->generateImage($prompt, $references, $aspectRatio ?: null);
        } catch (PlatformException) {
            return new JsonResponse(['error' => 'The image generation failed'], Response::HTTP_BAD_GATEWAY);
        }

        if ([] === $result['images']) {
            // The model sometimes answers with text only (for example when it declines the prompt).
            return new JsonResponse(
                ['error' => 'No image was generated', 'message' => $result['text']],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return new JsonResponse($result);
    }

    // Remote references come from the browser, so only public http(s) hosts are reachable.
    private function downloadReference(HttpClientInterface $httpClient, string $url): ?Image
    {
        $scheme = parse_url($url, \PHP_URL_SCHEME);
        if (!\in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        try {
            $response = (new NoPrivateNetworkHttpClient($httpClient))->request('GET', $url, [
                'timeout' => 10,
                'max_redirects' => 3,
                'on_progress' => static function (int $downloaded): void {
                    if ($downloaded > self::MAX_REFERENCE_BYTES) {
                        throw new \RuntimeException('Reference image too large');
                    }
                },
            ]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $mimeType = strtolower(trim(explode(';', $response->getHeaders()['content-type'][0] ?? '')[0]));
            if (!\in_array($mimeType, self::REFERENCE_MIME_TYPES, true)) {
                return null;
            }

            return new Image($response->getContent(), $mimeType);
        } catch (HttpClientException|\RuntimeException) {
            return null;
        }
    }
}
