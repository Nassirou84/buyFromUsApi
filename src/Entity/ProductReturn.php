<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Enumeration\ProductReturnStatusEnum;
use App\Filter\ProductReturnDropOffFilter;
use App\Filter\ProductReturnKeywordFilter;
use App\Repository\ProductReturnRepository;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new Get(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product_return:read', 'product_return:read:admin']],
        ),
        new GetCollection(
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product_return:read', 'product_return:read:admin']],
            filters: ['return_request.search_filter', ProductReturnKeywordFilter::class, ProductReturnDropOffFilter::class],
            // Most recent returns first; id breaks ties between returns opened at the same second.
            order: ['createdAt' => 'DESC', 'id' => 'DESC'],
        ),
        new Post(
            routeName: 'app_product_return',
            uriTemplate: '/api/product-return/initiate',
        ),
    ],
    normalizationContext: ['groups' => ['product_return:read']],
)]
#[ORM\Entity(repositoryClass: ProductReturnRepository::class)]
class ProductReturn
{
    public const STORE_CREDIT = 'credit';
    public const REFUND = 'refund';
    /** Days after a driver refused the pickup before the case can be closed without a refund. */
    public const REFUSED_PICKUP_CLOSE_DELAY_DAYS = 14;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['product_return:read', 'assignDelivery:read', 'order:read:details'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'productReturns')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['product_return:read', 'assignDelivery:read', 'assignDelivery:driver'])]
    #[Assert\NotNull]
    private ?Order $returnOrder = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product_return:read', 'assignDelivery:read'])]
    #[Assert\Email]
    private ?string $email = null;

    #[ORM\Column]
    #[Assert\NotNull]
    #[Groups(['product_return:read', 'assignDelivery:read', 'assignDelivery:driver', 'order:read:details'])]
    private ?DateTime $createdAt = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product_return:read', 'order:read:details'])]
    #[Assert\NotNull]
    private ?string $refundtype = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['product_return:read', 'assignDelivery:read', 'assignDelivery:driver', 'order:read:details'])]
    private ?string $additionalDetails = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product_return:read', 'assignDelivery:read', 'assignDelivery:driver', 'order:read:details'])]
    #[Assert\NotNull]
    private ?string $uid = null;

    #[ORM\Column(length: 20)]
    #[Groups(['product_return:read', 'assignDelivery:read', 'assignDelivery:driver', 'order:read:details'])]
    #[Assert\NotNull]
    private ?string $status = null;

    /**
     * @var Collection<int, ProductReturnItem>
     */
    #[ORM\OneToMany(targetEntity: ProductReturnItem::class, mappedBy: 'productReturn', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Groups(['product_return:read', 'assignDelivery:driver', 'order:read:details'])]
    private Collection $returnItems;

    // Admin-only internal note about the return; never shown to the customer (unlike $additionalDetails,
    // which is what the customer themselves wrote when opening the return).
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['product_return:read'])]
    private ?string $returnNote = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product_return:read', 'order:read:details'])]
    private ?int $totalToBeRefunded = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product_return:read', 'order:read:details'])]
    private ?DateTime $completedAt = null;

    #[ORM\ManyToOne]
    #[Groups(['product_return:read:admin'])]
    private ?User $completedBy = null;

    /** The admin who opened the return for the customer; null when the customer opened it on the storefront. */
    #[ORM\ManyToOne]
    private ?User $createdBy = null;

    /** When the customer brought the parcel to the facility and an admin collected it there. */
    #[ORM\Column(nullable: true)]
    private ?DateTime $collectedAtFacilityAt = null;

    /** The admin who collected the return at the facility. */
    #[ORM\ManyToOne]
    private ?User $collectedAtFacilityBy = null;

    /**
     * When an admin checked the items a driver brought back (serial numbers scanned or typed, or
     * items without one confirmed). Inspection can only start once the items were checked; a
     * return collected at the facility was checked there.
     */
    #[ORM\Column(nullable: true)]
    private ?DateTime $itemsVerifiedAt = null;

    /** The admin who checked the items. */
    #[ORM\ManyToOne]
    private ?User $itemsVerifiedBy = null;

    /**
     * @var Collection<int, Refund>
     */
    #[ORM\OneToMany(targetEntity: Refund::class, mappedBy: 'productReturn')]
    #[Groups(['product_return:read:admin'])]
    private Collection $refunds;

    /**
     * @var Collection<int, AssignDelivery>
     */
    #[ORM\OneToMany(targetEntity: AssignDelivery::class, mappedBy: 'productReturn')]
    private Collection $assignDeliveries;

    #[ORM\Column(nullable: true)]
    private ?bool $isDeniedCollection = null;

    public function __construct()
    {
        $this->createdAt = new DateTime();
        $this->returnItems = new ArrayCollection();
        $this->refunds = new ArrayCollection();
        $this->assignDeliveries = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReturnOrder(): ?Order
    {
        return $this->returnOrder;
    }

    public function setReturnOrder(?Order $returnOrder): static
    {
        $this->returnOrder = $returnOrder;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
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

    public function getRefundtype(): ?string
    {
        return $this->refundtype;
    }

    public function setRefundtype(string $refundtype): static
    {
        $this->refundtype = $refundtype;

        return $this;
    }

    public function getAdditionalDetails(): ?string
    {
        return $this->additionalDetails;
    }

    public function setAdditionalDetails(?string $additionalDetails): static
    {
        $this->additionalDetails = $additionalDetails;

        return $this;
    }

    public function getUid(): ?string
    {
        return $this->uid;
    }

    public function setUid(string $uid): static
    {
        $this->uid = $uid;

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

    /**
     * @return Collection<int, ProductReturnItem>
     */
    public function getReturnItems(): Collection
    {
        return $this->returnItems;
    }

    public function addReturnItem(ProductReturnItem $returnItem): static
    {
        if (!$this->returnItems->contains($returnItem)) {
            $this->returnItems->add($returnItem);
            $returnItem->setProductReturn($this);
        }

        return $this;
    }

    public function removeReturnItem(ProductReturnItem $returnItem): static
    {
        if ($this->returnItems->removeElement($returnItem)) {
            // set the owning side to null (unless already changed)
            if ($returnItem->getProductReturn() === $this) {
                $returnItem->setProductReturn(null);
            }
        }

        return $this;
    }

    public function getReturnNote(): ?string
    {
        return $this->returnNote;
    }

    public function setReturnNote(?string $returnNote): static
    {
        $this->returnNote = $returnNote;

        return $this;
    }

    public function getTotalToBeRefunded(): ?int
    {
        return $this->totalToBeRefunded;
    }

    public function setTotalToBeRefunded(?int $totalToBeRefunded): static
    {
        $this->totalToBeRefunded = $totalToBeRefunded;

        return $this;
    }

    public function getCompletedAt(): ?DateTime
    {
        return $this->completedAt;
    }

    public function setCompletedAt(?DateTime $completedAt): static
    {
        $this->completedAt = $completedAt;

        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): static
    {
        $this->createdBy = $createdBy;

        return $this;
    }

    /** Name of the admin who opened the return for the customer; null when the customer opened it. */
    #[Groups(['product_return:read:admin'])]
    public function getCreatedByAdminName(): ?string
    {
        return $this->createdBy?->getFullName();
    }

    public function getCollectedAtFacilityAt(): ?DateTime
    {
        return $this->collectedAtFacilityAt;
    }

    public function getCollectedAtFacilityBy(): ?User
    {
        return $this->collectedAtFacilityBy;
    }

    public function markCollectedAtFacility(User $collectedBy, DateTime $collectedAt): static
    {
        $this->collectedAtFacilityBy = $collectedBy;
        $this->collectedAtFacilityAt = $collectedAt;

        return $this;
    }

    /**
     * Who collected the return at the facility and when; null when it wasn't collected there.
     *
     * @return array{collectedAt: DateTime, collectedByName: string}|null
     */
    #[Groups(['product_return:read:admin'])]
    public function getFacilityCollection(): ?array
    {
        if (null === $this->collectedAtFacilityAt) {
            return null;
        }

        return [
            'collectedAt' => $this->collectedAtFacilityAt,
            'collectedByName' => $this->collectedAtFacilityBy?->getFullName() ?? '',
        ];
    }

    public function markItemsVerified(User $verifiedBy, DateTime $verifiedAt): static
    {
        $this->itemsVerifiedBy = $verifiedBy;
        $this->itemsVerifiedAt = $verifiedAt;

        return $this;
    }

    /** The returned items were checked against the order, so inspection can start. */
    public function isItemsVerified(): bool
    {
        return null !== $this->itemsVerifiedAt || null !== $this->collectedAtFacilityAt;
    }

    /**
     * Who checked the returned items and when; null until they were checked. Returns collected
     * at the facility before this check existed fall back to the facility collection.
     *
     * @return array{verifiedAt: DateTime, verifiedByName: string}|null
     */
    #[Groups(['product_return:read:admin'])]
    public function getItemsVerification(): ?array
    {
        if (null !== $this->itemsVerifiedAt) {
            return ['verifiedAt' => $this->itemsVerifiedAt, 'verifiedByName' => $this->itemsVerifiedBy?->getFullName() ?? ''];
        }
        if (null !== $this->collectedAtFacilityAt) {
            return ['verifiedAt' => $this->collectedAtFacilityAt, 'verifiedByName' => $this->collectedAtFacilityBy?->getFullName() ?? ''];
        }

        return null;
    }

    public function getCompletedBy(): ?User
    {
        return $this->completedBy;
    }

    public function setCompletedBy(?User $completedBy): static
    {
        $this->completedBy = $completedBy;

        return $this;
    }

    /**
     * @return Collection<int, Refund>
     */
    public function getRefunds(): Collection
    {
        return $this->refunds;
    }

    /**
     * @return Collection<int, AssignDelivery>
     */
    public function getAssignDeliveries(): Collection
    {
        return $this->assignDeliveries;
    }

    public function addAssignDelivery(AssignDelivery $assignDelivery): static
    {
        if (!$this->assignDeliveries->contains($assignDelivery)) {
            $this->assignDeliveries->add($assignDelivery);
            $assignDelivery->setProductReturn($this);
        }

        return $this;
    }

    public function removeAssignDelivery(AssignDelivery $assignDelivery): static
    {
        if ($this->assignDeliveries->removeElement($assignDelivery)) {
            // set the owning side to null (unless already changed)
            if ($assignDelivery->getProductReturn() === $this) {
                $assignDelivery->setProductReturn(null);
            }
        }

        return $this;
    }

    public function isDeniedCollection(): ?bool
    {
        return $this->isDeniedCollection;
    }

    public function setIsDeniedCollection(?bool $isDeniedCollection): static
    {
        $this->isDeniedCollection = $isDeniedCollection;

        return $this;
    }

    /** A driver refused a pickup of this return (it stays initiated until a new pickup collects it). */
    #[Groups(['product_return:read:admin', 'product_return:fleet'])]
    #[SerializedName('isDeniedCollection')]
    public function getIsDeniedCollection(): bool
    {
        return true === $this->isDeniedCollection;
    }

    /** The latest pickup a driver refused, or null when none was refused. */
    public function findLatestRefusedPickup(): ?AssignDelivery
    {
        $latest = null;
        foreach ($this->assignDeliveries as $assignment) {
            if (AssignDelivery::TYPE_RETURN_COLLECTION !== $assignment->getType() || true !== $assignment->isReturnDenied()) {
                continue;
            }
            if (null === $latest || $assignment->getCompletedAt() > $latest->getCompletedAt()) {
                $latest = $assignment;
            }
        }

        return $latest;
    }

    /** A pickup assigned to a driver that isn't done yet (refused pickups are done). */
    public function hasPendingPickup(): bool
    {
        return null !== $this->findActivePickup();
    }

    /** The pickup assigned to a driver that isn't done yet (refused pickups are done), most recently created first. */
    private function findActivePickup(): ?AssignDelivery
    {
        $active = null;
        foreach ($this->assignDeliveries as $assignment) {
            if (AssignDelivery::TYPE_RETURN_COLLECTION !== $assignment->getType()
                || true === $assignment->isCompleted()
                || true === $assignment->isReturnDenied()) {
                continue;
            }
            if (null === $active || $assignment->getCreatedAt() > $active->getCreatedAt()) {
                $active = $assignment;
            }
        }

        return $active;
    }

    /**
     * The driver currently on their way to collect this return, with the pickup window and the
     * PIN the customer reads out to them to confirm the hand-off. Null once collected (or if a
     * pickup was refused and none has been reassigned yet).
     *
     * @return array{driverName: string, driverPhone: ?string, isStarted: bool, scheduledFor: ?DateTime, estimatedArrivalTime: ?DateTime, deliveryPin: ?string}|null
     */
    #[Groups(['product_return:read', 'order:read:details'])]
    public function getActiveCollection(): ?array
    {
        $assignment = $this->findActivePickup();
        if (null === $assignment) {
            return null;
        }

        return [
            'driverName' => $assignment->getDriver()?->getFullName() ?? '',
            'driverPhone' => $assignment->getDriver()?->getPhone(),
            'isStarted' => (bool) $assignment->isStarted(),
            'scheduledFor' => $assignment->getScheduledFor(),
            'estimatedArrivalTime' => $assignment->getEstimatedArrivalTime(),
            'deliveryPin' => $assignment->getDeliveryPin(),
        ];
    }

    /**
     * When a return whose pickup was refused can be closed without a refund: REFUSED_PICKUP_CLOSE_DELAY_DAYS
     * after the latest refusal, giving the customer time to bring the parcel to the facility. Null when the
     * return isn't waiting after a refusal (never refused, or already collected or closed).
     */
    #[Groups(['product_return:read:admin'])]
    public function getRefusedCloseAvailableAt(): ?\DateTimeImmutable
    {
        if (ProductReturnStatusEnum::INITIATED->value !== $this->status || true !== $this->isDeniedCollection) {
            return null;
        }
        $refusedAt = $this->findLatestRefusedPickup()?->getCompletedAt();
        if (null === $refusedAt) {
            return null;
        }

        return \DateTimeImmutable::createFromMutable($refusedAt)->modify(sprintf('+%d days', self::REFUSED_PICKUP_CLOSE_DELAY_DAYS));
    }

    /**
     * What each driver reported at a pickup of this return, oldest first: whether it was
     * collected or refused (and why), and their own check of every returned item. A pickup
     * that isn't done yet is listed with no outcome.
     *
     * @return list<array{driverName: string, scheduledFor: ?\DateTime, createdAt: ?\DateTime, isStarted: bool, isCompleted: bool, completedAt: ?\DateTime, isDenied: bool, deniedReason: ?string, signedName: ?string, collectedBy: ?string, checks: list<array<string, mixed>>}>
     */
    #[Groups(['product_return:read:admin', 'product_return:fleet'])]
    public function getCollectionReports(): array
    {
        $reports = [];
        foreach ($this->assignDeliveries as $assignment) {
            if (AssignDelivery::TYPE_RETURN_COLLECTION !== $assignment->getType()) {
                continue;
            }
            $reports[] = [
                'driverName' => $assignment->getDriver()?->getFullName() ?? '',
                'scheduledFor' => $assignment->getScheduledFor(),
                'createdAt' => $assignment->getCreatedAt(),
                'isStarted' => (bool) $assignment->isStarted(),
                'isCompleted' => (bool) $assignment->isCompleted(),
                'completedAt' => $assignment->getCompletedAt(),
                'isDenied' => true === $assignment->isReturnDenied(),
                'deniedReason' => $assignment->getDeniedReason(),
                'signedName' => $assignment->getSignedName(),
                'collectedBy' => $assignment->getCollectedBy(),
                'checks' => $assignment->getCollectionChecks() ?? [],
            ];
        }
        usort($reports, static fn (array $a, array $b): int => ($a['createdAt'] <=> $b['createdAt']));

        return $reports;
    }
}