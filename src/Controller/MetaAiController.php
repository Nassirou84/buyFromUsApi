<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\MetaAiException;
use App\Service\ImageFormatConverter;
use App\Service\MetaAiService;
use InvalidArgumentException;
use RuntimeException;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function array_key_exists;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_string;

use const PHP_URL_SCHEME;

/**
 * Catalog image generation with Meta AI. Admins only.
 */
#[Route('api/meta-ai', name: 'app_meta_ai')]
#[IsGranted('ROLE_ADMIN')]
final class MetaAiController extends AbstractController
{
    /** A clean-up done by the server itself, without the image model. */
    private const MODE_QUICK = 'quick';
    private const MAX_INSTRUCTIONS_LENGTH = 1000;
    private const MAX_SPECS = 12;
    private const MAX_FEATURES = 6;
    private const MAX_DESCRIPTION_LENGTH = 5000;
    private const MAX_REFERENCE_BYTES = 10 * 1024 * 1024;
    private const REFERENCE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/avif'];

    /**
     * One catalog image per call, so the admin sees results as they arrive. Always under 180 KB
     * (ImageFormatConverter::MAX_OUTPUT_BYTES). multipart/form-data:
     * - `mode`: `polish` (clean the source photo into the main image), `quick` (a basic clean-up without AI, in a
     *   fraction of a second) or `showcase` (stage it in a new shot)
     * - the source photo: an uploaded `image` file or a remote `imageUrl` (e.g. a photo scraped from Amazon)
     * - `style` (showcase only): one of MetaAiService::IMAGE_STYLES; `auto` when omitted
     * - optional context: `title`, `brand`, `category`, `subcategory`, `description`, `features[]`, `specs[]`
     *   ("Name: value"), `instructions`, `aspectRatio`. The product details make the shot precise; any text
     *   drawn on the image is in French.
     */
    #[Route('/generate-image', name: 'app_meta_ai_generate_image', methods: ['POST'])]
    public function generateImage(
        Request $request,
        MetaAiService $metaAiService,
        HttpClientInterface $httpClient,
        ImageFormatConverter $converter,
    ): Response {
        $input = $request->request;

        $mode = (string) $input->get('mode', '');
        if (self::MODE_QUICK !== $mode && !in_array($mode, MetaAiService::IMAGE_MODES, true)) {
            return new JsonResponse(['error' => 'Unsupported mode'], Response::HTTP_BAD_REQUEST);
        }
        $style = (string) $input->get('style', '') ?: MetaAiService::IMAGE_STYLE_AUTO;
        if (MetaAiService::IMAGE_MODE_SHOWCASE === $mode && !array_key_exists($style, MetaAiService::IMAGE_STYLES)) {
            return new JsonResponse(['error' => 'Unsupported style'], Response::HTTP_BAD_REQUEST);
        }

        $aspectRatio = (string) $input->get('aspectRatio', '');
        if ('' !== $aspectRatio && !in_array($aspectRatio, MetaAiService::IMAGE_ASPECT_RATIOS, true)) {
            return new JsonResponse(['error' => 'Unsupported aspect ratio'], Response::HTTP_BAD_REQUEST);
        }

        $instructions = trim((string) $input->get('instructions', ''));
        if (mb_strlen($instructions) > self::MAX_INSTRUCTIONS_LENGTH) {
            return new JsonResponse(['error' => 'The instructions are too long'], Response::HTTP_BAD_REQUEST);
        }

        $upload = $request->files->get('image');
        $url = trim((string) $input->get('imageUrl', ''));
        if ($upload instanceof UploadedFile) {
            $mimeType = $upload->isValid() ? $upload->getMimeType() : null;
            if (!in_array($mimeType, self::REFERENCE_MIME_TYPES, true) || $upload->getSize() > self::MAX_REFERENCE_BYTES) {
                return new JsonResponse(['error' => 'The image must be PNG, JPEG, WebP or AVIF, up to 10 MB'], Response::HTTP_BAD_REQUEST);
            }
            $source = new Image((string) file_get_contents($upload->getPathname()), $mimeType);
        } elseif ('' !== $url) {
            $source = $this->downloadReference($httpClient, $url);
            if (null === $source) {
                return new JsonResponse(['error' => 'Could not load the image', 'url' => $url], Response::HTTP_BAD_REQUEST);
            }
        } else {
            return new JsonResponse(['error' => 'No image provided'], Response::HTTP_BAD_REQUEST);
        }

        if (self::MODE_QUICK === $mode) {
            try {
                $output = $converter->quickPolish($source->asBinary(), $source->getFormat());
            } catch (InvalidArgumentException $e) {
                return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
            }

            return new JsonResponse(['image' => ['mimeType' => $output['mimeType'], 'data' => base64_encode($output['data'])], 'text' => null]);
        }

        // AVIF is not a safe model input: send it as PNG.
        try {
            $modelInput = MetaAiService::IMAGE_MODE_POLISH === $mode
                ? $converter->toLightInput($source->asBinary(), $source->getFormat())
                : $converter->toModelInput($source->asBinary(), $source->getFormat());
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        $source = new Image($modelInput['data'], $modelInput['mimeType']);

        $context = [
            'title' => mb_substr(trim((string) $input->get('title', '')), 0, 300),
            'brand' => mb_substr(trim((string) $input->get('brand', '')), 0, 100),
            'category' => mb_substr(trim((string) $input->get('category', '')), 0, 100),
            'subcategory' => mb_substr(trim((string) $input->get('subcategory', '')), 0, 100),
            // The product details the admin already has, so the shot matches the exact product.
            'description' => mb_substr(trim((string) $input->get('description', '')), 0, self::MAX_DESCRIPTION_LENGTH),
            'features' => $this->stringList($input->all()['features'] ?? [], self::MAX_FEATURES, 200),
            'style' => MetaAiService::IMAGE_MODE_SHOWCASE === $mode ? $style : null,
            'specs' => $this->stringList($input->all()['specs'] ?? [], self::MAX_SPECS, 120),
            'instructions' => $instructions,
            // Polish only: a laptop gets a new screen wallpaper and its stickers cleaned up to the chip ones.
            'editWallpaper' => MetaAiService::IMAGE_MODE_POLISH === $mode && $input->getBoolean('editWallpaper'),
            // Polish only: a variant's specs, shown on a small card at the bottom of its image.
            'variantSpecs' => MetaAiService::IMAGE_MODE_POLISH === $mode
                ? $this->stringList($input->all()['variantSpecs'] ?? [], MetaAiService::MAX_VARIANT_SPECS, 60)
                : [],
        ];

        // Showcase only: other photos of the product, so the model copies the real thing (a new phone model is
        // otherwise drawn as an older one it knows). An unusable reference is skipped, it is only extra help.
        $references = [];
        if (MetaAiService::IMAGE_MODE_SHOWCASE === $mode) {
            $files = $request->files->all()['referenceImages'] ?? [];
            $urls = $input->all()['referenceUrls'] ?? [];
            foreach (is_array($files) ? $files : [] as $file) {
                if ($file instanceof UploadedFile && $file->isValid()
                    && in_array($file->getMimeType(), self::REFERENCE_MIME_TYPES, true)
                    && $file->getSize() <= self::MAX_REFERENCE_BYTES) {
                    $references[] = new Image((string) file_get_contents($file->getPathname()), (string) $file->getMimeType());
                }
            }
            foreach (is_array($urls) ? $urls : [] as $referenceUrl) {
                if (count($references) >= MetaAiService::MAX_REFERENCE_IMAGES) {
                    break;
                }
                $reference = is_string($referenceUrl) ? $this->downloadReference($httpClient, trim($referenceUrl)) : null;
                if (null !== $reference) {
                    $references[] = $reference;
                }
            }
            $references = array_values(array_filter(array_map(
                static function (Image $reference) use ($converter): ?Image {
                    try {
                        $converted = $converter->toModelInput($reference->asBinary(), $reference->getFormat());
                    } catch (InvalidArgumentException) {
                        return null;
                    }

                    return new Image($converted['data'], $converted['mimeType']);
                },
                array_slice($references, 0, MetaAiService::MAX_REFERENCE_IMAGES),
            )));
        }

        try {
            $result = $metaAiService->generateProductImage($mode, $source, $context, '' === $aspectRatio ? null : $aspectRatio, $references);
        } catch (MetaAiException) {
            return new JsonResponse(['error' => 'The image generation failed'], Response::HTTP_BAD_GATEWAY);
        }

        if (null === $result['image']) {
            // The model sometimes answers with text only (for example when it declines the request).
            return new JsonResponse(
                ['error' => 'No image was generated', 'message' => $result['text']],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // The catalog only takes PNG or JPEG, and every generated image must stay under 1 MB.
        try {
            $output = $converter->toOutput(base64_decode($result['image']['data'], true), $result['image']['mimeType']);
        } catch (InvalidArgumentException) {
            return new JsonResponse(['error' => 'The generated image could not be converted'], Response::HTTP_BAD_GATEWAY);
        }
        $result['image'] = ['mimeType' => $output['mimeType'], 'data' => base64_encode($output['data'])];

        return new JsonResponse($result);
    }

    /**
     * @return list<string> the non-empty strings of $value, trimmed and cut to $maxLength, at most $max of them
     */
    private function stringList(mixed $value, int $max, int $maxLength): array
    {
        $items = array_filter(
            array_map(static fn (mixed $item): string => is_string($item) ? mb_substr(trim($item), 0, $maxLength) : '', (array) $value),
            static fn (string $item): bool => '' !== $item,
        );

        return array_slice(array_values($items), 0, $max);
    }

    // Remote references come from the browser, so only public http(s) hosts are reachable.
    private function downloadReference(HttpClientInterface $httpClient, string $url): ?Image
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        try {
            $response = (new NoPrivateNetworkHttpClient($httpClient))->request('GET', $url, [
                'timeout' => 10,
                'max_redirects' => 3,
                'on_progress' => static function (int $downloaded): void {
                    if ($downloaded > self::MAX_REFERENCE_BYTES) {
                        throw new RuntimeException('Reference image too large');
                    }
                },
            ]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $mimeType = strtolower(trim(explode(';', $response->getHeaders()['content-type'][0] ?? '')[0]));
            if (!in_array($mimeType, self::REFERENCE_MIME_TYPES, true)) {
                return null;
            }

            return new Image($response->getContent(), $mimeType);
        } catch (HttpClientException|RuntimeException) {
            return null;
        }
    }
}
