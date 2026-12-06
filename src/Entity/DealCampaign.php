<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\DealCampaignRepository;
use App\State\DealCampaignProcessor;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A deal campaign ("Black Friday", "Ventes flash du week-end"): products discounted by a percentage, each with its
 * own optional quantity limit (DealItem), between two dates. Built in the manager, never deleted (deactivated).
 *
 * A product's normal price (actualPrice) never changes: while its deal is live, Product::getDealPrice() gives the
 * discounted price, which the basket and checkout charge.
 */
#[ApiResource(
    shortName: 'DealCampaign',
    operations: [
        new GetCollection(
            uriTemplate: '/admin/deals',
            security: "is_granted('ROLE_ADMIN')",
            order: ['startsAt' => 'DESC'],
            paginationEnabled: false,
        ),
        new Get(uriTemplate: '/admin/deals/{id}', security: "is_granted('ROLE_ADMIN')"),
        new Post(uriTemplate: '/admin/deals', security: "is_granted('ROLE_ADMIN')", processor: DealCampaignProcessor::class),
        new Patch(uriTemplate: '/admin/deals/{id}', security: "is_granted('ROLE_ADMIN')", processor: DealCampaignProcessor::class),
    ],
    normalizationContext: ['groups' => ['deal:read']],
    denormalizationContext: ['groups' => ['deal:write']],
)]
#[ORM\Entity(repositoryClass: DealCampaignRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'IDX_DEAL_CAMPAIGN_PERIOD', columns: ['is_active', 'starts_at', 'ends_at'])]
class DealCampaign
{
    public const DEFAULT_COLOR = '#E11D48';

    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_LIVE = 'live';
    public const STATUS_ENDED = 'ended';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['deal:read'])]
    /** @phpstan-ignore-next-line set by Doctrine */
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['deal:read', 'deal:write'])]
    private ?string $title = null;

    /** Storefront URL part (/deals/{slug}), set from the title on creation. */
    #[ORM\Column(length: 160, unique: true)]
    #[Groups(['deal:read'])]
    private ?string $slug = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 5000)]
    #[Groups(['deal:read', 'deal:write'])]
    private ?string $description = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Assert\Url(requireTld: false)]
    #[Groups(['deal:read', 'deal:write'])]
    private ?string $imageUrl = null;

    #[ORM\Column(length: 7)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/', message: 'The color must be a hex color such as #E11D48.')]
    #[Groups(['deal:read', 'deal:write'])]
    private string $color = self::DEFAULT_COLOR;

    #[ORM\Column]
    #[Assert\NotNull]
    #[Groups(['deal:read', 'deal:write'])]
    private ?DateTimeImmutable $startsAt = null;

    #[ORM\Column]
    #[Assert\NotNull]
    #[Groups(['deal:read', 'deal:write'])]
    private ?DateTimeImmutable $endsAt = null;

    #[ORM\Column]
    #[Groups(['deal:write'])]
    private bool $isActive = true;

    /** Storefront clicks on the campaign (POST /api/deals/{slug}/click), at most one per visitor per window. */
    #[ORM\Column(options: ['default' => 0])]
    #[Groups(['deal:read'])]
    private int $clickCount = 0;

    #[ORM\Column]
    #[Groups(['deal:read'])]
    private DateTimeImmutable $createdAt;

    #[ORM\Column]
    #[Groups(['deal:read'])]
    private DateTimeImmutable $updatedAt;

    /** @var Collection<int, DealItem> */
    #[ORM\OneToMany(targetEntity: DealItem::class, mappedBy: 'campaign', orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $items;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTimeImmutable();
        $this->items = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    #[Assert\Callback]
    public function validatePeriod(ExecutionContextInterface $context): void
    {
        if (null !== $this->startsAt && null !== $this->endsAt && $this->endsAt <= $this->startsAt) {
            $context->buildViolation('The deal must end after it starts.')->atPath('endsAt')->addViolation();
        }
    }

    /** Active, and $at (now by default) within its period. */
    public function isLiveAt(?DateTimeInterface $at = null): bool
    {
        $at ??= new DateTimeImmutable();

        return $this->isActive && null !== $this->startsAt && null !== $this->endsAt
            && $this->startsAt <= $at && $at < $this->endsAt;
    }

    #[Groups(['deal:read'])]
    public function getStatus(): string
    {
        $now = new DateTimeImmutable();

        return match (true) {
            !$this->isActive => self::STATUS_INACTIVE,
            null !== $this->startsAt && $now < $this->startsAt => self::STATUS_UPCOMING,
            null !== $this->endsAt && $now >= $this->endsAt => self::STATUS_ENDED,
            default => self::STATUS_LIVE,
        };
    }

    /** Whether the two periods share a moment. */
    public function overlaps(self $other): bool
    {
        return null !== $this->startsAt && null !== $this->endsAt && null !== $other->startsAt && null !== $other->endsAt
            && $this->startsAt < $other->endsAt && $other->startsAt < $this->endsAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = null === $title ? null : trim($title);

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $description = null === $description ? null : trim($description);
        $this->description = '' === $description ? null : $description;

        return $this;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function setImageUrl(?string $imageUrl): static
    {
        $this->imageUrl = '' === $imageUrl ? null : $imageUrl;

        return $this;
    }

    public function getColor(): string
    {
        return $this->color;
    }

    public function setColor(string $color): static
    {
        $this->color = strtoupper(trim($color));

        return $this;
    }

    public function getStartsAt(): ?DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function setStartsAt(?DateTimeImmutable $startsAt): static
    {
        $this->startsAt = $startsAt;

        return $this;
    }

    public function getEndsAt(): ?DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function setEndsAt(?DateTimeImmutable $endsAt): static
    {
        $this->endsAt = $endsAt;

        return $this;
    }

    // Without it the serializer names it "active" (the "is" of the getter is dropped).
    #[Groups(['deal:read'])]
    #[SerializedName('isActive')]
    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getClickCount(): int
    {
        return $this->clickCount;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return Collection<int, DealItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    #[Groups(['deal:read'])]
    public function getProductCount(): int
    {
        return $this->items->count();
    }

    /** Times its products were put in a basket while it was live (see DealItem::getBasketAddCount()). */
    #[Groups(['deal:read'])]
    public function getBasketAddCount(): int
    {
        return array_sum(array_map(static fn (DealItem $item): int => $item->getBasketAddCount(), $this->items->toArray()));
    }

    /** Paid order lines bought at its deal prices. */
    #[Groups(['deal:read'])]
    public function getPurchaseCount(): int
    {
        return array_sum(array_map(static fn (DealItem $item): int => $item->getPurchaseCount(), $this->items->toArray()));
    }

    /** Units paid at its deal prices. */
    #[Groups(['deal:read'])]
    public function getSoldQuantity(): int
    {
        return array_sum(array_map(static fn (DealItem $item): int => $item->getSoldQuantity(), $this->items->toArray()));
    }
}
