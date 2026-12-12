<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Rating;
use App\Entity\User;
use App\Service\RatingService;
use App\Service\RatingSummaryService;
use DomainException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;

use const DATE_ATOM;
use const FILTER_VALIDATE_INT;

final class RatingController extends AbstractController
{
    private const MAX_FILES = 5;
    private const MAX_FILE_SIZE = 5 * 1024 * 1024; // 5 MB
    private const MAX_CONTENT_LENGTH = 5000;
    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const DEFAULT_ITEMS_PER_PAGE = 10;
    private const MAX_ITEMS_PER_PAGE = 50;
    private const DEFAULT_RECENT_LIMIT = 10;
    private const MAX_RECENT_LIMIT = 20;

    #[Route('/rating', name: 'app_rating')]
    public function index(): Response
    {
        return $this->render('rating/index.html.twig', [
            'controller_name' => 'RatingController',
        ]);
    }

    /**
     * Customer posts a rating for a product they bought (multipart/form-data):
     * orderUid, productUid, rate (1-5), content?, tags[]?, images[]? (max 5, 5 MB each).
     *
     * Access: logged-in user only, and only for a product in one of their own paid orders.
     * The rating is created offline (isLive = false) pending moderation.
     */
    #[Route('/api/ratings', name: 'app_rating_create', methods: ['POST'])]
    public function create(Request $request, RatingService $ratingService): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $orderUid = trim((string) $request->request->get('orderUid', ''));
        $productUid = trim((string) $request->request->get('productUid', ''));
        $rate = filter_var($request->request->get('rate'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 5],
        ]);
        if ('' === $orderUid || '' === $productUid || false === $rate) {
            return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
        }

        $content = trim((string) $request->request->get('content', ''));
        if (mb_strlen($content) > self::MAX_CONTENT_LENGTH) {
            return $this->json(['error' => 'content_too_long'], Response::HTTP_BAD_REQUEST);
        }

        $rawTags = $request->request->all()['tags'] ?? [];
        $tags = [];
        foreach (is_array($rawTags) ? $rawTags : [$rawTags] as $tag) {
            // simple_array is comma-separated: commas inside a tag would split it.
            if (is_string($tag) && '' !== ($tag = trim(str_replace(',', ' ', $tag)))) {
                $tags[] = $tag;
            }
        }

        $files = [];
        $uploaded = $request->files->all();
        array_walk_recursive($uploaded, static function ($file) use (&$files): void {
            $files[] = $file;
        });
        if (count($files) > self::MAX_FILES) {
            return $this->json(['error' => 'too_many_images', 'max' => self::MAX_FILES], Response::HTTP_BAD_REQUEST);
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                return $this->json(['error' => 'invalid_file'], Response::HTTP_BAD_REQUEST);
            }
            if ($file->getSize() > self::MAX_FILE_SIZE) {
                return $this->json(['error' => 'image_too_large'], Response::HTTP_BAD_REQUEST);
            }
            if (!in_array($file->getMimeType(), self::ALLOWED_MIME_TYPES, true)) {
                return $this->json(['error' => 'invalid_file_type'], Response::HTTP_BAD_REQUEST);
            }
        }

        try {
            $rating = $ratingService->createRating(
                $user,
                $orderUid,
                $productUid,
                $rate,
                '' === $content ? null : $content,
                $tags,
                $files,
            );
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (DomainException $e) {
            $status = 'already_rated' === $e->getMessage() ? Response::HTTP_CONFLICT : Response::HTTP_FORBIDDEN;

            return $this->json(['error' => $e->getMessage()], $status);
        }

        return $this->json($this->describe($rating), Response::HTTP_CREATED);
    }

    /**
     * Live reviews of a product, newest first. Query: page (default 1), itemsPerPage (default 10, max 50).
     *
     * Access: public. Only ratings with isLive = true are returned, and the reviewer is
     * shown as "First L." (no email or user id). Pages are cached server side and
     * cleared when one of the product's ratings is moderated.
     */
    #[Route('/api/products/{uid}/ratings', name: 'app_product_ratings', methods: ['GET'])]
    public function productRatings(string $uid, Request $request, RatingService $ratingService): JsonResponse
    {
        $page = max(1, (int) $request->query->get('page', 1));
        $itemsPerPage = min(
            self::MAX_ITEMS_PER_PAGE,
            max(1, (int) $request->query->get('itemsPerPage', self::DEFAULT_ITEMS_PER_PAGE)),
        );

        try {
            $result = $ratingService->getPublicRatingsPage($uid, $page, $itemsPerPage);
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return $this->json($result);
    }

    /**
     * GET /api/ratings/recent?limit= (default 10, max 20).
     *
     * Latest positive reviews for the home page: live, 3 stars or more, with a written
     * review, newest first. Each one carries its product (uid, slug, title,
     * coverImage) so the card can link to /products/{slug}. Reviewer shown as
     * "First L.". Cached server side, cleared when a rating is moderated.
     *
     * Access: public.
     */
    // priority: matched before API Platform's GET /api/ratings/{id}.
    #[Route('/api/ratings/recent', name: 'app_ratings_recent', methods: ['GET'], priority: 1)]
    public function recent(Request $request, RatingService $ratingService): JsonResponse
    {
        $limit = min(self::MAX_RECENT_LIMIT, max(1, (int) $request->query->get('limit', self::DEFAULT_RECENT_LIMIT)));

        return $this->json(['items' => $ratingService->getRecentPositiveRatings($limit)]);
    }

    /**
     * Moderation: makes a rating live (visible) or takes it back offline.
     *
     * Body (JSON, optional): {"isLive": true|false}. Defaults to true.
     *
     * Access: ROLE_ADMIN only.
     */
    #[Route('/api/admin/ratings/{uid}/live', name: 'app_admin_rating_live', methods: ['PATCH'])]
    #[IsGranted('ROLE_ADMIN')]
    public function setLive(string $uid, Request $request, RatingService $ratingService, RatingSummaryService $summaryService): JsonResponse
    {
        $isLive = true;
        if ('' !== $request->getContent()) {
            try {
                $body = $request->toArray();
            } catch (JsonException) {
                return $this->json(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
            }
            if (array_key_exists('isLive', $body)) {
                if (!is_bool($body['isLive'])) {
                    return $this->json(['error' => 'invalid_input'], Response::HTTP_BAD_REQUEST);
                }
                $isLive = $body['isLive'];
            }
        }

        try {
            $rating = $ratingService->setLive($uid, $isLive);
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }
        // The admin summary counts pending and live ratings: refresh it now rather than after its five minutes.
        $summaryService->invalidate();

        return $this->json($this->describe($rating));
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Rating $rating): array
    {
        return [
            'uid' => $rating->getUid(),
            'rate' => $rating->getRate(),
            'content' => $rating->getContent(),
            'tags' => $rating->getTags() ?? [],
            'images' => $rating->getImages() ?? [],
            'isLive' => $rating->isLive(),
            'createdAt' => $rating->getCreatedAt()?->format(DATE_ATOM),
        ];
    }
}