<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\ProductCollectionRepository;
use App\State\ProductCollectionProcessor;
use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A merchandising collection: a titled, illustrated and coloured selection of products, built by the admin in the
 * manager (products added one by one, see AdminProductCollectionController). Never deleted: the admin deactivates it.
 *
 * Its type keeps the gift collections (embedded with their products in the app's Discover > Gifts section,
 * GET /api/collections/gifts) apart from the standard ones (GET /api/collections).
 *
 * Named ProductCollection, not Collection, which is Doctrine's collection interface.
 */
#[ApiResource(
    shortName: 'Collection',
    operations: [
        new GetCollection(
            uriTemplate: '/admin/collections',
            security: "is_granted('ROLE_ADMIN')",
            order: ['createdAt' => 'DESC'],
            paginationEnabled: false,
        ),
        new Get(
            uriTemplate: '/admin/collections/{id}',
            security: "is_granted('ROLE_ADMIN')",
        ),
        new Post(
            uriTemplate: '/admin/collections',
            security: "is_granted('ROLE_ADMIN')",
            processor: ProductCollectionProcessor::class,
        ),
        new Patch(
            uriTemplate: '/admin/collections/{id}',
            security: "is_granted('ROLE_ADMIN')",
            processor: ProductCollectionProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['collection:read']],
    denormalizationContext: ['groups' => ['collection:write']],
)]
#[ORM\Entity(repositoryClass: ProductCollectionRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'IDX_COLLECTION_HOMEPAGE', columns: ['is_active', 'display_on_home_page'])]
#[ORM\Index(name: 'IDX_COLLECTION_TYPE', columns: ['is_active', 'type'])]
class ProductCollection
{
    public const DEFAULT_COLOR = '#004AC6';

    public const TYPE_STANDARD = 'standard';
    /** Shown with its products in the app's Discover > Gifts section, not among the standard collections. */
    public const TYPE_GIFT = 'gift';
    public const TYPES = [self::TYPE_STANDARD, self::TYPE_GIFT];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['collection:read'])]
    /** @phpstan-ignore-next-line set by Doctrine */
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Groups(['collection:read', 'collection:write'])]
    private ?string $title = null;

    /**
     * Storefront / app URL part (/collections/{slug}), set from the title on creation and kept when the title
     * changes so shared and indexed links keep working. Never only digits (those are ids).
     * Nullable for the collections created before slugs: app:collections:fill-slugs gives them one.
     */
    #[ORM\Column(length: 160, unique: true, nullable: true)]
    #[Groups(['collection:read'])]
    private ?string $slug = null;

    #[ORM\Column(length: 20, options: ['default' => self::TYPE_STANDARD])]
    #[Assert\NotBlank]
    #[Assert\Choice(choices: self::TYPES, message: 'The type must be one of: standard, gift.')]
    #[Groups(['collection:read', 'collection:write'])]
    private string $type = self::TYPE_STANDARD;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 5000)]
    #[Groups(['collection:read', 'collection:write'])]
    private ?string $description = null;

    /** Public URL of the image, uploaded first through POST /api/admin/collection/upload-image. */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Assert\Url(requireTld: false)]
    #[Groups(['collection:read', 'collection:write'])]
    private ?string $imageUrl = null;

    /** Hex colour, e.g. "#004AC6". */
    #[ORM\Column(length: 7)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/', message: 'The color must be a hex color such as #004AC6.')]
    #[Groups(['collection:read', 'collection:write'])]
    private string $color = self::DEFAULT_COLOR;

    /** Inactive collections are kept with their products, but are not shown to customers. */
    #[ORM\Column]
    #[Groups(['collection:write'])]
    private bool $isActive = true;

    /** Shown on the storefront's homepage (GET /api/collections/homepage) while also active. */
    #[ORM\Column(options: ['default' => false])]
    #[Groups(['collection:write'])]
    private bool $displayOnHomePage = false;

    /** Storefront clicks on the collection (POST /api/collections/{slug}/click), at most one per visitor per window. */
    #[ORM\Column(options: ['default' => 0])]
    #[Groups(['collection:read'])]
    private int $clickCount = 0;

    #[ORM\Column]
    #[Groups(['collection:read'])]
    private DateTime $createdAt;

    #[ORM\Column]
    #[Groups(['collection:read'])]
    private DateTime $updatedAt;

    /** @var Collection<int, ProductCollectionItem> in the order the products were added */
    #[ORM\OneToMany(targetEntity: ProductCollectionItem::class, mappedBy: 'collection', orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $items;

    public function __construct()
    {
        $this->createdAt = new DateTime();
        $this->updatedAt = new DateTime();
        $this->items = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new DateTime();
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

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function isGift(): bool
    {
        return self::TYPE_GIFT === $this->type;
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

    // Without it the serializer names it "active" (the "is" of the getter is dropped).
    #[Groups(['collection:read'])]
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

    #[Groups(['collection:read'])]
    #[SerializedName('displayOnHomePage')]
    public function isDisplayOnHomePage(): bool
    {
        return $this->displayOnHomePage;
    }

    public function setDisplayOnHomePage(bool $displayOnHomePage): static
    {
        $this->displayOnHomePage = $displayOnHomePage;

        return $this;
    }

    public function getClickCount(): int
    {
        return $this->clickCount;
    }

    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTime
    {
        return $this->updatedAt;
    }

    /**
     * @return Collection<int, ProductCollectionItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    #[Groups(['collection:read'])]
    public function getProductCount(): int
    {
        return $this->items->count();
    }
}
