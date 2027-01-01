<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\DataProvider\DriverCompletedAssignDeliveriesProvider;
use App\DataProvider\DriverTodayAssignDeliveriesProvider;
use App\DataProvider\DriverUpcomingAssignDeliveriesProvider;
use App\Entity\User;
use App\Repository\AssignDeliveryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[ApiResource(
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_ADMIN') or (is_granted('ROLE_DRIVER') and user.getId() == driver)",
            uriTemplate: '/driver/{driver}/assign-deliveries',
            uriVariables: [
                'driver' => new Link(
                    fromClass: User::class,
                    fromProperty: 'assignDeliveries',
                ),
            ],
            // Dedicated, narrow group: the driver list only needs the order
            // number, recipient name and address. Using the full `order:read`
            // group here eager-loads the order's products/payments relations
            // and blows past API Platform's max_joins limit.
            normalizationContext: ['groups' => ['assignDelivery:driver']],
        ),
        new GetCollection(
            security: "is_granted('ROLE_DRIVER')",
            uriTemplate: '/driver/assign-deliveries/today',
            provider: DriverTodayAssignDeliveriesProvider::class,
            paginationEnabled: false,
            normalizationContext: ['groups' => ['assignDelivery:driver']],
        ),
        new GetCollection(
            security: "is_granted('ROLE_DRIVER')",
            uriTemplate: '/driver/assign-deliveries/upcoming',
            provider: DriverUpcomingAssignDeliveriesProvider::class,
            paginationEnabled: false,
            normalizationContext: ['groups' => ['assignDelivery:driver']],
        ),
        new GetCollection(
            security: "is_granted('ROLE_DRIVER')",
            uriTemplate: '/driver/assign-deliveries/completed',
            provider: DriverCompletedAssignDeliveriesProvider::class,
            paginationItemsPerPage: 20,
            normalizationContext: ['groups' => ['assignDelivery:driver']],
        ),
        new Get(),
        new Post(),
        new Put(),
        new Delete(),
    ],
    filters: ['assign_deliveries.search_filter', 'assign_deliveries.order_filter'],
    normalizationContext: ['groups' => ['assignDelivery:read', 'order:read']],
    denormalizationContext: ['groups' => ['assignDelivery:write']]
)]
#[ORM\Entity(repositoryClass: AssignDeliveryRepository::class)]
class AssignDelivery
{
    const COLLECTION_PACKAGING_VALUES = ['intact', 'damaged', 'missing'];
    const COLLECTION_CONDITION_VALUES = ['as_expected', 'damaged'];

    const TYPE_DELIVERY = 'delivery';
    const TYPE_RETURN_COLLECTION = 'return_collection';
    const TYPE_REDELIVERY_RETURN_ITEM = 'redelivery_return_item';

    const COLLECTED_BY_SELF = 'self';
    const COLLECTED_BY_SOMEONE_ELSE = 'someone_else';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'order:read'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\OneToOne(inversedBy: 'assignDelivery', cascade: ['persist', 'remove'])]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write'])]
    private ?Order $assignOrder = null;

    #[ORM\Column]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write', 'order:read'])]
    private ?\DateTime $createdAt = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write', 'order:read'])]
    private ?\DateTime $completedAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write', 'order:read'])]
    private ?string $signedName = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write', 'order:read'])]
    private ?\DateTime $startedAt = null;

    #[ORM\ManyToOne(inversedBy: 'assignDeliveries')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read'])]
    private ?User $driver = null;

    #[ORM\Column]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read'])]
    private ?bool $isCompleted = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read'])]
    private ?bool $isStarted = null;

    #[ORM\Column(length: 6, nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read'])]
    private ?string $deliveryPin = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read', 'assignDelivery:driver'])]
    private ?\DateTime $estimatedArrivalTime = null;

    /** Date the admin scheduled this delivery for, chosen when assigning the order to a driver. */
    #[ORM\Column(nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read', 'assignDelivery:driver'])]
    private ?\DateTime $scheduledFor = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['assignDelivery:read', 'assignDelivery:write', 'order:read', 'assignDelivery:driver'])]
    private ?string $type = null;

    #[ORM\ManyToOne(inversedBy: 'assignDeliveries')]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver'])]
    private ?ProductReturn $productReturn = null;

    #[ORM\ManyToOne(inversedBy: 'assignDeliveries')]
    #[Groups(['assignDelivery:read', 'assignDelivery:driver'])]
    private ?ProductReturnItem $productReturnItem = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    #[Groups(['assignDelivery:driver'])]
    private ?int $deliveryOrder = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['assignDelivery:driver'])]
    private ?string $itinaryId = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $statusToken = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $collectedBy = null;

    #[ORM\Column(nullable: true)]
    private ?bool $isReturnDenied = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $deniedReason = null;

    /**
     * The driver's own inspection at a return pickup, one entry per returned item, kept apart
     * from the admin inspection stored on the return items.
     *
     * @var list<array{returnItemId: int, quantityVerified: bool, serialVerified: ?bool, reasonVerified: bool, packaging: ?string, condition: ?string}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups(['assignDelivery:read'])]
    private ?array $collectionChecks = null;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
        $this->isCompleted = false;
        $this->isStarted = false;
        $this->estimatedArrivalTime = null;
        $this->scheduledFor = null;
        $this->type = self::TYPE_DELIVERY;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAssignOrder(): ?Order
    {
        return $this->assignOrder;
    }

    public function setAssignOrder(?Order $assignOrder): static
    {
        $this->assignOrder = $assignOrder;

        return $this;
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTime $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getCompletedAt(): ?\DateTime
    {
        return $this->completedAt;
    }

    public function setCompletedAt(?\DateTime $completedAt): static
    {
        $this->completedAt = $completedAt;

        return $this;
    }

    public function getSignedName(): ?string
    {
        return $this->signedName;
    }

    public function setSignedName(?string $signedName): static
    {
        $this->signedName = $signedName;

        return $this;
    }

    public function getStartedAt(): ?\DateTime
    {
        return $this->startedAt;
    }

    public function setStartedAt(?\DateTime $startedAt): static
    {
        $this->startedAt = $startedAt;

        return $this;
    }

    public function getDriver(): ?User
    {
        return $this->driver;
    }

    public function setDriver(?User $driver): static
    {
        $this->driver = $driver;

        return $this;
    }

    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write', 'order:read'])]
    #[SerializedName('isCompleted')]
    public function isCompleted(): ?bool
    {
        return $this->isCompleted;
    }

    public function setIsCompleted(bool $isCompleted): static
    {
        $this->isCompleted = $isCompleted;

        return $this;
    }

    #[Groups(['assignDelivery:read', 'assignDelivery:driver', 'assignDelivery:write', 'order:read'])]
    #[SerializedName('isStarted')]
    public function isStarted(): ?bool
    {
        return $this->isStarted;
    }

    public function setIsStarted(?bool $isStarted): static
    {
        $this->isStarted = $isStarted;

        return $this;
    }

    public function getDeliveryPin(): ?string
    {
        return $this->deliveryPin;
    }

    public function setDeliveryPin(?string $deliveryPin): static
    {
        $this->deliveryPin = $deliveryPin;

        return $this;
    }

    public function getEstimatedArrivalTime(): ?\DateTime
    {
        return $this->estimatedArrivalTime;
    }

    public function setEstimatedArrivalTime(?\DateTime $estimatedArrivalTime): static
    {
        $this->estimatedArrivalTime = $estimatedArrivalTime;

        return $this;
    }

    public function getScheduledFor(): ?\DateTime
    {
        return $this->scheduledFor;
    }

    public function setScheduledFor(?\DateTime $scheduledFor): static
    {
        $this->scheduledFor = $scheduledFor;

        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getProductReturn(): ?ProductReturn
    {
        return $this->productReturn;
    }

    public function setProductReturn(?ProductReturn $productReturn): static
    {
        $this->productReturn = $productReturn;

        return $this;
    }

    public function getProductReturnItem(): ?ProductReturnItem
    {
        return $this->productReturnItem;
    }

    public function setProductReturnItem(?ProductReturnItem $productReturnItem): static
    {
        $this->productReturnItem = $productReturnItem;

        return $this;
    }

    public function getDeliveryOrder(): ?int
    {
        return $this->deliveryOrder;
    }

    public function setDeliveryOrder(?int $deliveryOrder): static
    {
        $this->deliveryOrder = $deliveryOrder;

        return $this;
    }

    public function getItinaryId(): ?string
    {
        return $this->itinaryId;
    }

    public function setItinaryId(?string $itinaryId): static
    {
        $this->itinaryId = $itinaryId;

        return $this;
    }

    public function getStatusToken(): ?string
    {
        return $this->statusToken;
    }

    public function setStatusToken(?string $statusToken): static
    {
        $this->statusToken = $statusToken;

        return $this;
    }

    public function getCollectedBy(): ?string
    {
        return $this->collectedBy;
    }

    public function setCollectedBy(?string $collectedBy): static
    {
        $this->collectedBy = $collectedBy;

        return $this;
    }

    // The order this delivery is actually about: a return/redelivery isn't carried on
    // `assignOrder` directly, it hangs off the product return (or return item) instead.
    public function getResolvedOrder(): ?Order
    {
        return match ($this->type) {
            self::TYPE_RETURN_COLLECTION => $this->productReturn?->getReturnOrder(),
            self::TYPE_REDELIVERY_RETURN_ITEM => $this->productReturnItem?->getOrderItem()?->getCurrentOrder(),
            default => $this->assignOrder,
        };
    }

    /**
     * Lines the driver hands over or collects: the order's products for a delivery, the returned
     * lines for a return pickup, and the one item sent back for a redelivery.
     */
    #[Groups(['assignDelivery:driver'])]
    public function getItemsCount(): int
    {
        return match ($this->type) {
            self::TYPE_RETURN_COLLECTION => $this->productReturn?->getReturnItems()->count() ?? 0,
            self::TYPE_REDELIVERY_RETURN_ITEM => null !== $this->productReturnItem ? 1 : 0,
            default => $this->assignOrder?->getProducts()->count() ?? 0,
        };
    }

    /** Whether the driver refused this return pickup, false rather than null when it never was. */
    #[Groups(['assignDelivery:read', 'assignDelivery:driver'])]
    #[SerializedName('isReturnDenied')]
    public function hasBeenReturnDenied(): bool
    {
        return true === $this->isReturnDenied;
    }

    public function isReturnDenied(): ?bool
    {
        return $this->isReturnDenied;
    }

    public function setIsReturnDenied(?bool $isReturnDenied): static
    {
        $this->isReturnDenied = $isReturnDenied;

        return $this;
    }

    #[Groups(['assignDelivery:read', 'assignDelivery:driver'])]
    public function getDeniedReason(): ?string
    {
        return $this->deniedReason;
    }

    public function setDeniedReason(?string $deniedReason): static
    {
        $this->deniedReason = $deniedReason;

        return $this;
    }

    /** @return list<array{returnItemId: int, quantityVerified: bool, serialVerified: ?bool, reasonVerified: bool, packaging: ?string, condition: ?string}>|null */
    public function getCollectionChecks(): ?array
    {
        return $this->collectionChecks;
    }

    /** @param list<array{returnItemId: int, quantityVerified: bool, serialVerified: ?bool, reasonVerified: bool, packaging: ?string, condition: ?string}>|null $collectionChecks */
    public function setCollectionChecks(?array $collectionChecks): static
    {
        $this->collectionChecks = $collectionChecks;

        return $this;
    }
}
