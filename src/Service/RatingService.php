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

class RatingService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderRepository $orderRepository,
        private readonly ProductRepository $productRepository,
        private readonly RatingRepository $ratingRepository,
        private readonly GcsUploaderService $gcsUploaderService,
        private readonly UniqUidGenerator $uniqUidGenerator,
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
        if (null !== $this->ratingRepository->findOneBy([
            'ratedBy' => $user,
            'product' => $product,
            'currentOrder' => $order,
        ])) {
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
     * Live (moderated) ratings of a product, newest first.
     *
     * @return array{items: list<Rating>, total: int}
     *
     * @throws InvalidArgumentException when the product cannot be found
     */
    public function getLiveRatingsForProduct(string $productUid, int $page, int $itemsPerPage): array
    {
        $product = $this->productRepository->findOneBy(['uid' => $productUid]);
        if (!$product instanceof Product) {
            throw new InvalidArgumentException('product_not_found');
        }

        return [
            'items' => $this->ratingRepository->findLiveByProduct($product, $itemsPerPage, ($page - 1) * $itemsPerPage),
            'total' => $this->ratingRepository->countLiveByProduct($product),
        ];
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
