<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model;
use App\Controller\AddSerialNumberController;
use App\Repository\OrderItemRepository;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/order_items/add_serial_number',
            controller: AddSerialNumberController::class,
            openapi: new Model\Operation(
                summary: 'Add serial number to order item, accepts orderItemId and productSerialNumber in a JSON payload'
            )
        )
    ],
    normalizationContext: ['groups' => ['product_return:read']]
)]
#[ORM\Entity(repositoryClass: OrderItemRepository::class)]
class OrderItem
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SHIPPED = 'shipped';
    public const STATUS_COMPLETED = 'completed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['order:read'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['order:read', 'product_return:read', 'assignDelivery:driver'])]
    private ?Product $product = null;

    #[ORM\Column]
    #[Groups(['order:read', 'product_return:read', 'assignDelivery:driver'])]
    private ?int $quantity = null;

    #[ORM\Column]
    #[Groups(['order:read', 'product_return:read'])]
    private ?float $unitPrice = null;

    /** The deal the line was bought under (unitPrice is then the deal price); its sale is counted once paid. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DealItem $dealItem = null;

    /** The deal's percentage when bought, kept even if the deal is later changed or removed. */
    #[ORM\Column(nullable: true)]
    #[Groups(['order:read'])]
    private ?int $dealDiscountPercent = null;

    #[ORM\Column]
    #[Groups(['order:read'])]
    private ?DateTime $createdAt = null;

    #[ORM\Column(length: 255)]
    #[Groups(['order:read'])]
    private ?string $status = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['order:read'])]
    private ?DateTime $updatedAt = null;

    #[ORM\ManyToOne(inversedBy: 'products')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Order $currentOrder = null;

    /**
     * The whole selected variant object (title, image, price, ...), copied from the basket item at checkout.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups(['order:read', 'product_return:read', 'assignDelivery:driver'])]
    private ?array $variant = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['order:read', 'product_return:read', 'assignDelivery:driver'])]
    private ?string $productSerialNumber = null;

    /**
     * Size picked by the customer, copied from the basket item at checkout (null when the product isn't sold by size).
     */
    #[ORM\Column(length: 20, nullable: true)]
    #[Groups(['order:read', 'product_return:read', 'assignDelivery:driver'])]
    private ?string $size = null;

    public function __construct()
    {
        $this->createdAt = new DateTime();
        $this->status = self::STATUS_PENDING;
        $this->updatedAt = new DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getQuantity(): ?int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): static
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function getUnitPrice(): ?float
    {
        return $this->unitPrice;
    }

    public function setUnitPrice(float $unitPrice): static
    {
        $this->unitPrice = $unitPrice;

        return $this;
    }

    public function getDealItem(): ?DealItem
    {
        return $this->dealItem;
    }

    public function setDealItem(?DealItem $dealItem): static
    {
        $this->dealItem = $dealItem;
        $this->dealDiscountPercent = $dealItem?->getDiscountPercent();

        return $this;
    }

    public function getDealDiscountPercent(): ?int
    {
        return $this->dealDiscountPercent;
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

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getUpdatedAt(): ?DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?DateTime $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getCurrentOrder(): ?Order
    {
        return $this->currentOrder;
    }

    public function setCurrentOrder(?Order $currentOrder): static
    {
        $this->currentOrder = $currentOrder;

        return $this;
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

    #[Groups(['order:read', 'product_return:read'])]
    public function getVariantLabel(): ?string
    {
        return Product::getVariantLabel($this->variant);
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

    public function getProductSerialNumber(): ?string
    {
        return $this->productSerialNumber;
    }

    public function setProductSerialNumber(?string $productSerialNumber): static
    {
        $this->productSerialNumber = $productSerialNumber;

        return $this;
    }
}