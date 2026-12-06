<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DealItemRepository;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * One product of a deal campaign: its discount and optional quantity limit. soldQuantity counts the units paid at
 * the deal price (see DealService::recordSale); once it reaches the limit the product is back at its normal price.
 * The basket and purchase counters (basketAddCount, basketAddQuantity, purchaseCount) are statistics for the manager,
 * written with single UPDATE statements (DealItemRepository), never through the ORM.
 */
#[ORM\Entity(repositoryClass: DealItemRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_DEAL_ITEM_PRODUCT', columns: ['campaign_id', 'product_id'])]
class DealItem
{
    public const MIN_PERCENT = 1;
    public const MAX_PERCENT = 90;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line set by Doctrine */
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DealCampaign $campaign;

    #[ORM\ManyToOne(inversedBy: 'dealItems')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\Column]
    private int $discountPercent;

    /** Units sold at the deal price at most; null for no limit. */
    #[ORM\Column(nullable: true)]
    private ?int $quantityLimit = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $soldQuantity = 0;

    /** Times the product was put in a basket (new line or more units) at the deal price; see DealService::recordBasketAdd. */
    #[ORM\Column(options: ['default' => 0])]
    private int $basketAddCount = 0;

    /** Units put in a basket at the deal price (removals are not subtracted). */
    #[ORM\Column(options: ['default' => 0])]
    private int $basketAddQuantity = 0;

    /** Paid order lines bought at the deal price (soldQuantity counts their units). */
    #[ORM\Column(options: ['default' => 0])]
    private int $purchaseCount = 0;

    /** The admin confirmed this discount even though it sells below cost. */
    #[ORM\Column(options: ['default' => false])]
    private bool $allowLoss = false;

    #[ORM\Column]
    private DateTimeImmutable $addedAt;

    public function __construct(DealCampaign $campaign, Product $product, int $discountPercent)
    {
        $this->campaign = $campaign;
        $this->product = $product;
        $this->discountPercent = $discountPercent;
        $this->addedAt = new DateTimeImmutable();
    }

    /**
     * Whether $quantity units can be bought at the deal price at $at (now by default): the campaign is live and
     * enough units are left.
     */
    public function isAvailableFor(int $quantity = 1, ?DateTimeInterface $at = null): bool
    {
        $remaining = $this->getRemainingQuantity();

        return $this->campaign->isLiveAt($at) && (null === $remaining || $remaining >= max(1, $quantity));
    }

    /** The deal price of $price (whole currency units, like the catalog prices). */
    public function apply(float $price): float
    {
        return round($price * (100 - $this->discountPercent) / 100);
    }

    public function getRemainingQuantity(): ?int
    {
        return null === $this->quantityLimit ? null : max(0, $this->quantityLimit - $this->soldQuantity);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCampaign(): DealCampaign
    {
        return $this->campaign;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getDiscountPercent(): int
    {
        return $this->discountPercent;
    }

    public function setDiscountPercent(int $discountPercent): static
    {
        $this->discountPercent = $discountPercent;

        return $this;
    }

    public function getQuantityLimit(): ?int
    {
        return $this->quantityLimit;
    }

    public function setQuantityLimit(?int $quantityLimit): static
    {
        $this->quantityLimit = $quantityLimit;

        return $this;
    }

    public function getSoldQuantity(): int
    {
        return $this->soldQuantity;
    }

    public function getBasketAddCount(): int
    {
        return $this->basketAddCount;
    }

    public function getBasketAddQuantity(): int
    {
        return $this->basketAddQuantity;
    }

    public function getPurchaseCount(): int
    {
        return $this->purchaseCount;
    }

    public function isAllowLoss(): bool
    {
        return $this->allowLoss;
    }

    public function setAllowLoss(bool $allowLoss): static
    {
        $this->allowLoss = $allowLoss;

        return $this;
    }

    public function getAddedAt(): DateTimeImmutable
    {
        return $this->addedAt;
    }
}
