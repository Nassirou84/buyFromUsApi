<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;
use App\Entity\Product;
use App\Entity\Rating;
use App\Entity\User;
use App\Enumeration\OrderStatusEnum;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\Repository\RatingRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

use function sprintf;

use const DATE_ATOM;

class RatingService
{
    /** "Positive" for the home page: 3 stars or more. */
    public const POSITIVE_MIN_RATE = 4;

    private const RECENT_RATINGS_TAG = 'recent_ratings';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderRepository $orderRepository,
        private readonly ProductRepository $productRepository,
        private readonly RatingRepository $ratingRepository,
        private readonly GcsUploaderService $gcsUploaderService,
        private readonly UniqUidGenerator $uniqUidGenerator,
        private readonly TagAwareCacheInterface $productRatingsCache,
    ) {
    }

    /**
     * Creates a rating for a product the user bought in the given order. The rating
     * is stored offline (isLive = false) until it is moderated.
     *
     * @param list<string>       $tags
     * @param list<UploadedFile> $files already validated (type/size/count) by the caller
     *
     * @throws InvalidArgumentException when the order or product cannot be found
     * @throws DomainException          when the user did not purchase the product, or already rated it
     */
    public function createRating(
        User $user,
        string $orderUid,
        string $productUid,
        int $rate,
        ?string $content,
        array $tags,
        array $files,
    ): Rating {
        $order = $this->orderRepository->findOneBy(['uid' => $orderUid]);
        $product = $this->productRepository->findOneBy(['uid' => $productUid]);

        // Same answer for "unknown order" and "someone else's order" so order uids cannot be probed.
        if (!$order instanceof Order || $order->getCustomer()?->getId() !== $user->getId()) {
            throw new InvalidArgumentException('order_not_found');
        }
        if (!$product instanceof Product) {
            throw new InvalidArgumentException('product_not_found');
        }
        if (!$this->hasPurchased($order, $product)) {
            throw new DomainException('product_not_purchased');
        }
        if (
            null !== $this->ratingRepository->findOneBy([
                'ratedBy' => $user,
                'product' => $product,
                'currentOrder' => $order,
            ])
        ) {
            throw new DomainException('already_rated');
        }

        $uid = $this->uniqUidGenerator->generateUniqueUid(Rating::class);

        $images = [];
        foreach ($files as $file) {
            $images[] = $this->gcsUploaderService->uploadRatingImage($file, $uid);
        }

        $rating = (new Rating())
            ->setUid($uid)
            ->setRatedBy($user)
            ->setProduct($product)
            ->setCurrentOrder($order)
            ->setRate($rate)
            ->setContent($content)
            ->setTags([] === $tags ? null : $tags)
            ->setImages([] === $images ? null : $images)
            ->setIsLive(false)
            ->setCreatedAt(new DateTime());

        $this->entityManager->persist($rating);
        $this->entityManager->flush();

        return $rating;
    }

    /**
     * Moderation: publishes (isLive = true) or unpublishes a rating.
     *
     * @throws InvalidArgumentException when the rating cannot be found
     */
    public function setLive(string $uid, bool $isLive): Rating
    {
        $rating = $this->ratingRepository->findOneBy(['uid' => $uid]);
        if (!$rating instanceof Rating) {
            throw new InvalidArgumentException('rating_not_found');
        }

        if ($rating->isLive() !== $isLive) {
            $this->entityManager->wrapInTransaction(function () use ($rating, $isLive): void {
                $rating->setIsLive($isLive);
                $this->entityManager->flush();

                $product = $rating->getProduct();
                if ($product instanceof Product) {
                    $this->refreshProductRateTotals($product);
                    $this->entityManager->flush();
                }
            });

            // After the commit, so a concurrent read can't re-cache the old page set.
            $productUid = $rating->getProduct()?->getUid();
            if (null !== $productUid) {
                $this->productRatingsCache->invalidateTags([self::productRatingsTag($productUid), self::RECENT_RATINGS_TAG]);
            }
        }

        return $rating;
    }

    /**
     * Recomputes the product's rate totals from its live ratings:
     * productRate = sum of the rates, totalRates = number of ratings
     * (average = productRate / totalRates).
     */
    private function refreshProductRateTotals(Product $product): void
    {
        $totals = $this->ratingRepository->liveTotalsByProduct($product);

        $product
            ->setProductRate($totals['sum'])
            ->setTotalRates($totals['count']);
    }

    /**
     * One page of a product's live (moderated) ratings, newest first, as the public
     * endpoint returns it: reviewer shown as "First L.", no isLive / user id / email.
     *
     * Cached per product + page + page size, and cleared by setLive() whenever one of
     * the product's ratings goes live or offline. Unknown products are not cached.
     *
     * @return array{
     *     items: list<array{uid: ?string, rate: ?int, content: ?string, tags: list<string>, images: list<string>, createdAt: ?string, author: ?string}>,
     *     page: int,
     *     itemsPerPage: int,
     *     total: int,
     *     totalPages: int,
     * }
     *
     * @throws InvalidArgumentException when the product cannot be found
     */
    public function getPublicRatingsPage(string $productUid, int $page, int $itemsPerPage): array
    {
        $key = sprintf('product_ratings_%s_%d_%d', hash('xxh128', $productUid), $page, $itemsPerPage);

        return $this->productRatingsCache->get($key, function (ItemInterface $item) use ($productUid, $page, $itemsPerPage): array {
            $product = $this->productRepository->findOneBy(['uid' => $productUid]);
            if (!$product instanceof Product) {
                // Thrown out of the callback, so nothing is stored.
                throw new InvalidArgumentException('product_not_found');
            }
            $item->tag(self::productRatingsTag($productUid));

            $total = $this->ratingRepository->countLiveByProduct($product);
            $items = [];
            foreach ($this->ratingRepository->findLiveByProduct($product, $itemsPerPage, ($page - 1) * $itemsPerPage) as $rating) {
                $items[] = [
                    'uid' => $rating->getUid(),
                    'rate' => $rating->getRate(),
                    'content' => $rating->getContent(),
                    'tags' => $rating->getTags() ?? [],
                    'images' => $rating->getImages() ?? [],
                    'createdAt' => $rating->getCreatedAt()?->format(DATE_ATOM),
                    'author' => self::publicAuthorName($rating->getRatedBy()),
                ];
            }

            return [
                'items' => $items,
                'page' => $page,
                'itemsPerPage' => $itemsPerPage,
                'total' => $total,
                'totalPages' => (int) ceil($total / $itemsPerPage),
            ];
        });
    }

    /**
     * Latest positive reviews for the home page: live, POSITIVE_MIN_RATE stars or
     * more, with a written review, newest first, each with the product to link to.
     *
     * Cached per limit and cleared by setLive() whenever any rating goes live or
     * offline. Product title/slug/photo changes show within the pool TTL (1 h).
     *
     * @return list<array{
     *     uid: ?string,
     *     rate: ?int,
     *     content: ?string,
     *     tags: list<string>,
     *     images: list<string>,
     *     createdAt: ?string,
     *     author: ?string,
     *     product: array{uid: ?string, slug: ?string, title: ?string, coverImage: ?string},
     * }>
     */
    public function getRecentPositiveRatings(int $limit): array
    {
        return $this->productRatingsCache->get('recent_positive_ratings_' . $limit, function (ItemInterface $item) use ($limit): array {
            $item->tag(self::RECENT_RATINGS_TAG);

            $reviews = [];

            $recentPositiveRates = $this->ratingRepository->findRecentPositiveRates(self::POSITIVE_MIN_RATE, $limit);

            foreach ($recentPositiveRates as $rating) {
                $product = $rating->getProduct();
                $reviews[] = [
                    'uid' => $rating->getUid(),
                    'rate' => $rating->getRate(),
                    'content' => $rating->getContent(),
                    'tags' => $rating->getTags() ?? [],
                    'images' => $rating->getImages() ?? [],
                    'createdAt' => $rating->getCreatedAt()?->format(DATE_ATOM),
                    'author' => self::publicAuthorName($rating->getRatedBy()),
                    'product' => [
                        'uid' => $product?->getUid(),
                        'slug' => $product?->getSlug(),
                        'title' => $product?->getTitle(),
                        'coverImage' => $product?->getCoverImage(),
                    ],
                ];
            }

            return $reviews;
        });
    }

    /**
     * Cache tag shared by every cached page of one product's ratings. Hashed because
     * tags can't contain characters such as {}()/\@: that a uid might.
     */
    private static function productRatingsTag(string $productUid): string
    {
        return 'product_ratings_' . hash('xxh128', $productUid);
    }

    /**
     * "First L." (or whichever part is set), so reviews never expose the full name.
     */
    private static function publicAuthorName(?User $user): ?string
    {
        if (!$user instanceof User) {
            return null;
        }

        $firstName = trim((string) $user->getFirstName());
        $lastName = trim((string) $user->getLastName());
        if ('' === $firstName) {
            return '' === $lastName ? null : mb_strtoupper(mb_substr($lastName, 0, 1)) . '.';
        }

        return '' === $lastName ? $firstName : $firstName . ' ' . mb_strtoupper(mb_substr($lastName, 0, 1)) . '.';
    }

    /**
     * The order must be paid, not cancelled, and contain the product.
     */
    private function hasPurchased(Order $order, Product $product): bool
    {
        if (true !== $order->isPaidSuccessfully() || OrderStatusEnum::CANCELLED->value === $order->getStatus()) {
            return false;
        }

        foreach ($order->getProducts() as $orderItem) {
            if ($orderItem->getProduct()?->getId() === $product->getId()) {
                return true;
            }
        }

        return false;
    }
}