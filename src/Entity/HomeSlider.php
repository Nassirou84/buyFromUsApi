<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\HomeSliderRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The homepage slider of one platform (storefront or mobile app), set up from the manager and independent from
 * the banners. It showcases products, deal campaigns or collections, in the order of $itemIds.
 */
#[ORM\Entity(repositoryClass: HomeSliderRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_HOME_SLIDER_PLATFORM', fields: ['platform'])]
class HomeSlider
{
    public const PLATFORM_WEB = 'web';
    public const PLATFORM_MOBILE = 'mobile';
    public const PLATFORMS = [self::PLATFORM_WEB, self::PLATFORM_MOBILE];

    public const MODE_PRODUCTS = 'products';
    public const MODE_DEALS = 'deals';
    public const MODE_COLLECTIONS = 'collections';
    public const MODES = [self::MODE_PRODUCTS, self::MODE_DEALS, self::MODE_COLLECTIONS];

    public const DEFAULT_INTERVAL_SECONDS = 5;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $platform;

    #[ORM\Column(length: 16)]
    private string $mode = self::MODE_PRODUCTS;

    #[ORM\Column]
    private bool $isActive = false;

    /** Optional heading shown above the slider. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $title = null;

    /** Seconds each slide stays before the next one. */
    #[ORM\Column]
    private int $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS;

    /**
     * Ids of the showcased products, deal campaigns or collections (per $mode), in slide order. With the deals
     * mode an empty list means every live deal.
     *
     * @var array<mixed> as stored (JSON); read it through getItemIds()
     */
    #[ORM\Column(type: Types::JSON)]
    private array $itemIds = [];

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?User $updatedBy = null;

    public function __construct(string $platform)
    {
        $this->platform = $platform;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPlatform(): string
    {
        return $this->platform;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function setMode(string $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getIntervalSeconds(): int
    {
        return $this->intervalSeconds;
    }

    public function setIntervalSeconds(int $intervalSeconds): static
    {
        $this->intervalSeconds = $intervalSeconds;

        return $this;
    }

    /** @return list<int> */
    public function getItemIds(): array
    {
        return array_values(array_map(intval(...), $this->itemIds));
    }

    /** @param list<int> $itemIds */
    public function setItemIds(array $itemIds): static
    {
        $this->itemIds = $itemIds;

        return $this;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    public function touch(?User $by): static
    {
        $this->updatedAt = new DateTimeImmutable();
        $this->updatedBy = $by;

        return $this;
    }
}
