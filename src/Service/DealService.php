<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\AfterCommit;
use App\Entity\DealCampaign;
use App\Entity\DealItem;
use App\Entity\Product;
use App\Exception\DealException;
use App\Message\IndexProductMessage;
use App\Repository\DealCampaignRepository;
use App\Repository\DealItemRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function array_key_exists;
use function count;
use function is_bool;
use function is_int;
use function is_string;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * Deal rules: products added one at a time with a percentage (1-90) and an optional quantity limit, one deal per
 * product at a time, never below cost unless the admin allows it, and the units sold at the deal price.
 */
class DealService
{
    /** A visitor's clicks on the same campaign count once per this window. */
    public const CLICK_WINDOW_SECONDS = 1800;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DealItemRepository $itemRepository,
        private readonly DealCampaignRepository $campaignRepository,
        private readonly RequestThrottleService $throttle,
        private readonly MessageBusInterface $bus,
        private readonly AfterCommit $afterCommit,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $data {discountPercent, quantityLimit?, allowLoss?}
     *
     * @throws DealException
     */
    public function addProduct(DealCampaign $campaign, Product $product, array $data): DealItem
    {
        foreach ($campaign->getItems() as $item) {
            if ($item->getProduct()->getId() === $product->getId()) {
                throw new DealException('product_already_in_deal', 409);
            }
        }
        $item = new DealItem($campaign, $product, self::percent($data['discountPercent'] ?? null));
        $item->setQuantityLimit(self::limit($data['quantityLimit'] ?? null, 0));
        $item->setAllowLoss(self::flag($data['allowLoss'] ?? false));
        // An inactive campaign does not compete: checked when it is reactivated (assertCampaignHasNoOverlap).
        if ($campaign->isActive()) {
            $this->assertNoOverlap($product, $campaign);
        }
        $this->assertNotBelowCost($item);

        $campaign->getItems()->add($item);
        $product->getDealItems()->add($item);
        $campaign->touch();
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        return $item;
    }

    /**
     * @param array<string, mixed> $data any of {discountPercent, quantityLimit, allowLoss}
     *
     * @throws DealException
     */
    public function updateProduct(DealItem $item, array $data): DealItem
    {
        if (array_key_exists('discountPercent', $data)) {
            $item->setDiscountPercent(self::percent($data['discountPercent']));
        }
        if (array_key_exists('quantityLimit', $data)) {
            $item->setQuantityLimit(self::limit($data['quantityLimit'], $item->getSoldQuantity()));
        }
        if (array_key_exists('allowLoss', $data)) {
            $item->setAllowLoss(self::flag($data['allowLoss']));
        }
        $this->assertNotBelowCost($item);
        $item->getCampaign()->touch();
        $this->entityManager->flush();

        return $item;
    }

    public function removeProduct(DealItem $item): void
    {
        $campaign = $item->getCampaign();
        $campaign->getItems()->removeElement($item);
        $item->getProduct()->getDealItems()->removeElement($item);
        $campaign->touch();
        $this->entityManager->flush();
    }

    public function findItem(DealCampaign $campaign, int $productId): ?DealItem
    {
        foreach ($campaign->getItems() as $item) {
            if ($item->getProduct()->getId() === $productId) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Before saving a campaign's new dates or reactivating it: none of its products may then be in another active
     * campaign at the same time.
     *
     * @throws DealException
     */
    public function assertCampaignHasNoOverlap(DealCampaign $campaign): void
    {
        if (!$campaign->isActive()) {
            return;
        }
        foreach ($campaign->getItems() as $item) {
            $this->assertNoOverlap($item->getProduct(), $campaign);
        }
    }

    /**
     * Statistics: $quantity units of $product were just put in a basket. Counted against the deal they are priced
     * under at that moment, if any (the new line's total quantity decides, like the basket price does).
     */
    public function recordBasketAdd(Product $product, int $quantity, int $lineQuantity): void
    {
        if ($quantity < 1) {
            return;
        }
        $item = $product->getActiveDealItem(max(1, $lineQuantity));
        if (null === $item) {
            return;
        }
        // A statistic: never fail the customer's basket over it.
        try {
            $this->itemRepository->incrementBasketAdds($item, $quantity);
        } catch (Throwable $e) {
            $this->logger->error('Could not count a basket add for deal item {id}: {message}', ['id' => $item->getId(), 'message' => $e->getMessage()]);
        }
    }

    /**
     * Counts a storefront click on a live campaign, once per visitor ($visitorKey, e.g. the client IP) per
     * CLICK_WINDOW_SECONDS so reloads and double clicks do not inflate it.
     *
     * @return bool whether the click was counted
     */
    public function recordClick(DealCampaign $campaign, ?string $visitorKey): bool
    {
        if (!$this->throttle->allow('deal-click:' . $campaign->getId() . ':' . ($visitorKey ?? ''), 1, self::CLICK_WINDOW_SECONDS)) {
            return false;
        }
        $this->campaignRepository->incrementClickCount($campaign);

        return true;
    }

    /**
     * Counts the units of a paid order line bought at the deal price. Two payments for the last units at the same
     * moment can both be counted (both customers paid the deal price): logged, and the deal is then over.
     */
    public function recordSale(DealItem $item, int $quantity): void
    {
        $sold = $this->itemRepository->incrementSold($item, $quantity);
        $limit = $item->getQuantityLimit();
        if (null === $limit || $sold < $limit) {
            return;
        }
        if ($sold > $limit) {
            $this->logger->warning('Deal item {id} sold {sold} units for a limit of {limit}.', ['id' => $item->getId(), 'sold' => $sold, 'limit' => $limit]);
        }
        // Sold out: back at the normal price, in search too. The counter is not an ORM change, so re-index here.
        $uid = $item->getProduct()->getUid();
        if (null !== $uid) {
            $dispatch = function () use ($uid): void {
                $this->bus->dispatch(new IndexProductMessage($uid));
            };
            $this->entityManager->getConnection()->isTransactionActive() ? $this->afterCommit->defer($dispatch) : $dispatch();
        }
    }

    /**
     * The campaign's products as the manager lists them.
     *
     * @return list<array<string, mixed>>
     */
    public function listProducts(DealCampaign $campaign): array
    {
        $rows = [];
        foreach ($campaign->getItems() as $item) {
            $product = $item->getProduct();
            $price = $product->getActualPrice();
            $maxDiscount = self::maxDiscountWithoutLoss($product);
            $rows[] = [
                'id' => $product->getId(),
                'uid' => $product->getUid(),
                'title' => $product->getTitle(),
                'coverImage' => $product->getCoverImage(),
                'category' => $product->getCategory()?->getTitle(),
                'subcategory' => $product->getSubcategory()?->getTitle(),
                'isAvailable' => (bool) $product->isAvailable(),
                'actualPrice' => $price,
                'dealPrice' => null !== $price ? $item->apply($price) : null,
                'discountPercent' => $item->getDiscountPercent(),
                'quantityLimit' => $item->getQuantityLimit(),
                'soldQuantity' => $item->getSoldQuantity(),
                'purchaseCount' => $item->getPurchaseCount(),
                'basketAddCount' => $item->getBasketAddCount(),
                'basketAddQuantity' => $item->getBasketAddQuantity(),
                'remainingQuantity' => $item->getRemainingQuantity(),
                'maxDiscountWithoutLoss' => $maxDiscount,
                'allowLoss' => $item->isAllowLoss(),
                'belowCost' => $item->getDiscountPercent() > $maxDiscount,
            ];
        }

        return $rows;
    }

    /**
     * Flips isActive to false on every campaign whose endsAt has passed. getStatus() already
     * reports "ended" from the dates alone and isLiveAt() already excludes it, so this only keeps
     * the isActive flag and the admin list matching reality; meant to run from cron in the background.
     */
    public function deactivateEnded(): int
    {
        $ended = $this->campaignRepository->findEndedActive();
        foreach ($ended as $campaign) {
            $campaign->setIsActive(false);
        }
        if ([] !== $ended) {
            $this->entityManager->flush();
        }

        return count($ended);
    }

    public static function maxDiscountWithoutLoss(Product $product): int
    {
        return PriceCalculator::maxDiscountWithoutLoss((float) $product->getUsdPrice(), (float) $product->getActualPrice());
    }

    /** @throws DealException */
    private function assertNoOverlap(Product $product, DealCampaign $campaign): void
    {
        $overlapping = $this->itemRepository->findOverlapping($product, $campaign);
        if ([] !== $overlapping) {
            $other = $overlapping[0]->getCampaign();
            throw new DealException('product_in_another_deal', 409, ['productId' => $product->getId(), 'campaign' => ['id' => $other->getId(), 'title' => $other->getTitle()]]);
        }
    }

    /** @throws DealException */
    private function assertNotBelowCost(DealItem $item): void
    {
        $max = self::maxDiscountWithoutLoss($item->getProduct());
        if ($item->getDiscountPercent() > $max && !$item->isAllowLoss()) {
            throw new DealException('deal_below_cost', 422, ['maxDiscountWithoutLoss' => $max]);
        }
    }

    /** @throws DealException */
    private static function percent(mixed $value): int
    {
        if (!(is_int($value) || (is_string($value) && ctype_digit($value)))
            || (int) $value < DealItem::MIN_PERCENT || (int) $value > DealItem::MAX_PERCENT) {
            throw new DealException('invalid_discount_percent', 422, ['min' => DealItem::MIN_PERCENT, 'max' => DealItem::MAX_PERCENT]);
        }

        return (int) $value;
    }

    /** @throws DealException */
    private static function limit(mixed $value, int $sold): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }
        // A whole number (50, or "50" from a form), at least 1 and never below the units already sold.
        if (!(is_int($value) || (is_string($value) && ctype_digit($value))) || (int) $value < max(1, $sold)) {
            throw new DealException('invalid_quantity_limit', 422, ['min' => max(1, $sold)]);
        }

        return (int) $value;
    }

    private static function flag(mixed $value): bool
    {
        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
