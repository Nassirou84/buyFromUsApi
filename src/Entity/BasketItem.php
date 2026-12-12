<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\BasketItemRepository;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ORM\Entity(repositoryClass: BasketItemRepository::class)]
#[Groups(['basket:read'])]
class BasketItem implements \JsonSerializable
{
    /** How long a basket line keeps the price it was added at, before it is refreshed to the current one. */
    private const PRICE_LOCK_DAYS = 7;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private ?DateTime $createdAt = null;

    #[ORM\Column]
    private ?float $priceAtAdd = null;

    /**
     * priceAtAdd is charged as-is until this moment; past it, getUnitPrice() falls back to the product's
     * current price and refreshExpiredPriceLock() re-locks that new price for another PRICE_LOCK_DAYS.
     */
    #[ORM\Column(nullable: true)]
    private ?DateTime $priceLockedUntil = null;

    /**
     * The whole selected variant object (title, image, price, ...), as stored on the product.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $variant = null;

    #[ORM\Column(nullable: true)]
    private ?DateTime $priceDropNotifiedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Product $product = null;

    #[ORM\ManyToOne(inversedBy: 'basketItems')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Basket $basket = null;

    #[ORM\Column]
    private ?int $quantity = null;

    #[ORM\Column(nullable: true)]
    private ?bool $isFromRelated = null;

    /**
     * Size picked by the customer (canonical value from Product::getSizeOptions()), null for products not sold by size.
     */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $size = null;

    public function __construct()
    {
        $this->createdAt = new DateTime();
        $this->priceDropNotifiedAt = new DateTime();
        $this->quantity = 1;
        $this->isFromRelated = false;
    }

    public function setId(?int $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCreatedAt(): ?DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTime $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getPriceAtAdd(): ?float
    {
        return $this->priceAtAdd;
    }

    public function setPriceAtAdd(float $priceAtAdd): static
    {
        $this->priceAtAdd = $priceAtAdd;

        return $this;
    }

    public function getPriceLockedUntil(): ?DateTime
    {
        return $this->priceLockedUntil;
    }

    public function setPriceLockedUntil(?DateTime $priceLockedUntil): static
    {
        $this->priceLockedUntil = $priceLockedUntil;

        return $this;
    }

    /**
     * Locks priceAtAdd (just set by the caller) in for PRICE_LOCK_DAYS from now. Called when a line is first
     * added to the basket.
     */
    public function lockCurrentPrice(): static
    {
        $this->priceLockedUntil = (new DateTime())->modify('+' . self::PRICE_LOCK_DAYS . ' days');

        return $this;
    }

    public function isPriceLocked(): bool
    {
        return null !== $this->priceLockedUntil && $this->priceLockedUntil > new DateTime();
    }

    /**
     * When the lock has expired, re-prices this line at the product's current price and starts a new
     * PRICE_LOCK_DAYS lock. Returns whether anything changed (the caller should flush when it does).
     */
    public function refreshExpiredPriceLock(): bool
    {
        if (null === $this->priceLockedUntil || $this->isPriceLocked()) {
            return false;
        }

        $this->priceAtAdd = (float) $this->product?->getEffectivePriceForVariant($this->variant, max(1, (int) $this->quantity));
        $this->priceLockedUntil = (new DateTime())->modify('+' . self::PRICE_LOCK_DAYS . ' days');

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getVariant(): ?array
    {
        return $this->variant;
    }

    /**
     * @param array<string, mixed>|null $variant
     */
    public function setVariant(?array $variant): static
    {
        $this->variant = $variant;

        return $this;
    }

    public function getVariantLabel(): ?string
    {
        return Product::getVariantLabel($this->variant);
    }

    /**
     * Whether this item holds the given variant (matched by title/name, both null meaning "no variant").
     *
     * @param array<string, mixed>|null $variant
     */
    public function isSameVariant(?array $variant): bool
    {
        $label = $this->getVariantLabel();
        $other = Product::getVariantLabel($variant);

        return null === $label || null === $other
            ? $label === $other
            : mb_strtolower($label) === mb_strtolower($other);
    }

    /**
     * Whether this item is the same basket line as the given variant + size (same product assumed).
     *
     * @param array<string, mixed>|null $variant
     */
    public function isSameLine(?array $variant, ?string $size): bool
    {
        return $this->isSameVariant($variant) && $this->size === $size;
    }

    public function getSize(): ?string
    {
        return $this->size;
    }

    public function setSize(?string $size): static
    {
        $this->size = $size;

        return $this;
    }

    /**
     * Variant and size as one human-readable label (e.g. "Red · Taille M"), or null when neither is set.
     */
    public function getVariantAndSizeLabel(): ?string
    {
        return Product::getVariantAndSizeLabel($this->variant, $this->size);
    }

    public function getPriceDropNotifiedAt(): ?DateTime
    {
        return $this->priceDropNotifiedAt;
    }

    public function setPriceDropNotifiedAt(?DateTime $priceDropNotifiedAt): static
    {
        $this->priceDropNotifiedAt = $priceDropNotifiedAt;

        return $this;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function setProduct(?Product $product): static
    {
        $this->product = $product;

        return $this;
    }

    public function getBasket(): ?Basket
    {
        return $this->basket;
    }

    public function setBasket(?Basket $basket): static
    {
        $this->basket = $basket;

        return $this;
    }

    /**
     * Current price of one unit. While the price lock is active, this is priceAtAdd, frozen against both
     * exchange-rate moves and deals; once it expires it falls back to the product's live price (the deal price
     * while one is active and has enough units left for this line) until refreshExpiredPriceLock() re-locks it.
     * Checkout charges it.
     */
    public function getUnitPrice(): float
    {
        if ($this->isPriceLocked()) {
            return (float) $this->priceAtAdd;
        }

        return (float) $this->product?->getEffectivePriceForVariant($this->variant, max(1, (int) $this->quantity));
    }

    /** The deal this line is priced under, null at the normal price (also null while the price lock is active). */
    #[Ignore]
    public function getDealItem(): ?DealItem
    {
        if ($this->isPriceLocked()) {
            return null;
        }

        return $this->product?->getActiveDealItem(max(1, (int) $this->quantity));
    }

    public function getQuantity(): ?int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): static
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'createdAt' => $this->createdAt?->format(\DateTimeInterface::ATOM),
            'priceAtAdd' => $this->priceAtAdd,
            // What checkout charges now: priceAtAdd while priceLockedUntil hasn't passed, else the product's
            // live price (deal price while one is active).
            'unitPrice' => null !== $this->product ? $this->getUnitPrice() : null,
            'priceLockedUntil' => $this->priceLockedUntil?->format(\DateTimeInterface::ATOM),
            'variant' => $this->variant,
            'size' => $this->size,
            'priceDropNotifiedAt' => $this->priceDropNotifiedAt?->format(\DateTimeInterface::ATOM),
            'product' => $this->product,
            'basket' => $this->basket?->getUid(),
            'quantity' => $this->quantity,
            'isFromRelated' => (bool) $this->isFromRelated,
        ];
    }

    public function isFromRelated(): ?bool
    {
        return $this->isFromRelated;
    }

    public function setIsFromRelated(?bool $isFromRelated): static
    {
        $this->isFromRelated = $isFromRelated;

        return $this;
    }
}