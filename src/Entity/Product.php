<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use App\Enumeration\SizeTypeEnum;
use App\Filter\ProductKeywordFilter;
use App\Filter\ProductNewArrivalsFilter;
use App\Filter\ProductPriceRangeFilter;
use App\Repository\ProductRepository;
use App\Service\KeywordNormalizer;
use App\Service\PriceCalculator;
use App\State\ProductBySlugProvider;
use App\State\ProductStateProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/products/get-one-product',
            paginationEnabled: false,
            normalizationContext: ['groups' => ['product:read', 'product:read:details']],
            filters: ['products.search_filter'],
            provider: ProductBySlugProvider::class,
        ),
        new \ApiPlatform\Metadata\Get(),
        new GetCollection(
            normalizationContext: ['groups' => ['product:read']],
            paginationItemsPerPage: 12,
            // The storefront listing asks for its page size (?itemsPerPage=25), like the search; 12 for everyone else.
            paginationClientItemsPerPage: true,
            paginationMaximumItemsPerPage: 48,
            filters: ['products.search_filter', 'products.boolean_filter', 'products.order_filter', 'products.date_filter', ProductKeywordFilter::class, ProductPriceRangeFilter::class, ProductNewArrivalsFilter::class],
        ),
        new GetCollection(
            routeName: 'app_product_search_suggestions',
            paginationEnabled: false
        ),
        new GetCollection(
            uriTemplate: '/admin/get-products',
            security: "is_granted('ROLE_ADMIN')",
            normalizationContext: ['groups' => ['product:read', 'product:read:admin', 'product:read:details']],
            paginationItemsPerPage: 9,
            filters: ['products.search_filter', 'products.boolean_filter', 'products.order_filter', 'products.date_filter', ProductKeywordFilter::class, ProductPriceRangeFilter::class, ProductNewArrivalsFilter::class],
        ),
        new \ApiPlatform\Metadata\Post(
            processor: ProductStateProcessor::class,
            security: "is_granted('ROLE_ADMIN')",
        ),
        new \ApiPlatform\Metadata\Put(
            security: "is_granted('ROLE_ADMIN')",
        ),
        new Patch(
            security: "is_granted('ROLE_ADMIN')",
        ),
        new Delete(
            security: "is_granted('ROLE_ADMIN')",
        ),
    ],
    normalizationContext: ['groups' => ['product:read', 'product:read:details', 'order:read', 'wishlist:read', 'basket:read']],
)]
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Index(name: 'idx_product_uid', columns: ['uid'])]
#[ORM\Index(name: 'idx_product_slug', columns: ['slug'])]
class Product
{
    public const SALES_TAX_RATES = 0.18;

    public const PRODUCT_CONDITION_NEW = 'new';
    public const PRODUCT_CONDITION_USED = 'used';
    public const PRODUCT_CONDITION_REFURBISHED = 'refurbished';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['product:read', 'order:read', 'wishlist:read', 'basket:read'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product:read', 'order:read', 'wishlist:read', 'basket:read', 'product_return:read', 'assignDelivery:driver'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $title = null;

    #[ORM\Column]
    #[Groups(['product:read', 'wishlist:read', 'basket:read'])]
    private ?\DateTime $createdAt = null;

    /**
     * @var Collection<int, Photo>
     */
    #[ORM\OneToMany(targetEntity: Photo::class, mappedBy: 'product', orphanRemoval: true)]
    #[Groups(['product:read', 'wishlist:read', 'order:read', 'basket:read'])]
    private Collection $photos;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['product:read:admin', 'order:read:admin', 'order:read'])]
    #[Assert\Url]
    private ?string $scrappingUrl = null;

    // Where the product is bought from today. Same as scrappingUrl for a scraped product; the manager asks for it
    // when the scrape failed. Required by the admin form only, so older products can have none.
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['product:read:admin'])]
    #[Assert\Url]
    private ?string $currentSupplierLink = null;

    // The product's id at the seller (an Amazon ASIN, for instance). Optional.
    #[ORM\Column(length: 64, nullable: true)]
    #[Groups(['product:read:admin'])]
    #[Assert\Length(max: 64)]
    private ?string $sellerAsin = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product:read', 'order:read', 'wishlist:read', 'basket:read', 'order:read:admin', 'product_return:read'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $seller = null;

    #[ORM\Column(length: 255)]
    #[Groups(['product:read', 'order:read', 'wishlist:read', 'basket:read', 'product_return:read'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $brand = null;

    #[ORM\Column]
    #[Assert\NotNull]
    #[Assert\PositiveOrZero]
    #[Groups(['product:read:admin', 'order:read:admin'])]
    private ?float $usdPrice = null;

    #[ORM\Column]
    #[Assert\NotNull]
    private ?bool $isAvailable = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $description = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['product:read:details'])]
    private ?string $customerSays = null;

    #[ORM\ManyToOne(inversedBy: 'products')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['product:read:details'])]
    #[Assert\NotNull]
    private ?Category $category = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details'])]
    private ?array $features = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details'])]
    private ?array $variants = null;

    /**
     * USD source cost of each variant, keyed by variant id. Kept apart from $variants, which shoppers can read
     * (and which basket and order lines copy): costs are for admins only.
     *
     * @var array<string, float>|null
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:admin'])]
    private ?array $variantSourcePrices = null;

    /**
     * The source's own id of each variant (an Amazon ASIN, for instance), keyed by variant id: what a new scrape
     * is matched on, since titles get renamed and translated. Admins only, like the costs.
     *
     * @var array<string, string>|null
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:admin'])]
    private ?array $variantSourceIds = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:admin'])]
    private ?\DateTime $lastScrappingAt = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details'])]
    private ?array $details = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Groups(['product:read', 'order:read', 'wishlist:read', 'basket:read', 'product_return:read'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'The slug may only contain lowercase letters, digits and hyphens.')]
    private ?string $slug = null;

    /**
     * Number of times this product's page was fetched by slug. Bumped in Redis on every fetch
     * (ProductViewService::recordView()) and flushed here by the app:product-views:sync cron job,
     * not on every request, to keep the product page read-heavy and DB-write-free.
     */
    #[ORM\Column]
    #[Groups(['product:read:details'])]
    private int $viewCount = 0;

    /**
     * Units of this product bought on a successfully paid order. Bumped by one UPDATE per
     * product in OrderService::confirmOrderAsPaid(), outside the ORM like the counters above.
     */
    #[ORM\Column]
    #[Groups(['product:read:details'])]
    private int $orderCount = 0;

    /**
     * Units of this product given back on a customer-initiated return. Bumped in
     * ProductReturnService::initiateReturn() once the return is persisted.
     */
    #[ORM\Column]
    #[Groups(['product:read:details'])]
    private int $returnCount = 0;

    /**
     * Units of this product on an order the customer cancelled. Bumped in
     * OrderService::cancelOrder() once the cancellation workflow transition is applied.
     */
    #[ORM\Column]
    #[Groups(['product:read:details'])]
    private int $cancelCount = 0;

    #[ORM\ManyToOne(inversedBy: 'products')]
    #[Groups(['product:read:details'])]
    private ?Subcategory $subcategory = null;

    #[ORM\Column(length: 10)]
    #[Assert\Length(max: 10)]
    #[Groups(['product:read:details', 'order:read', 'product_return:read'])]
    private ?string $uid = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:admin'])]
    private ?\DateTime $updatedAt = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    #[Groups(['product:read:admin'])]
    private ?float $latestPrice = null;

    #[ORM\Column]
    #[Assert\NotNull]
    #[Assert\PositiveOrZero]
    #[Groups(['product:read:admin'])]
    private ?float $fullPrice = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 0, max: 5)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?float $overallRating = null;

    #[ORM\Column(nullable: true)]
    #[Assert\PositiveOrZero]
    #[Groups(['product:read:details', 'product:read'])]
    private ?int $overallRatingsCounts = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    #[Groups(['product:read:admin'])]
    private ?string $returnPolicy = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Choice(choices: [self::PRODUCT_CONDITION_NEW, self::PRODUCT_CONDITION_USED, self::PRODUCT_CONDITION_REFURBISHED])]
    #[Groups(['product:read:details', 'product:read'])]
    private ?string $productCondition = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?bool $acceptReturn = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?bool $primeDelivery = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?bool $sellerChoice = null;

    /**
     * Set by the admin: the storefront shows the product condition chart on the product page.
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?bool $showConditionChart = null;

    /**
     * Set by the admin: the product is covered by an extended warranty (shown on the product page).
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?bool $extendedWarranty = null;

    /**
     * Set by the admin: the customer must pick a size (of type $sizeType) to add this product to the basket.
     */
    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read', 'basket:read', 'order:read'])]
    private ?bool $sizeSupport = null;

    /**
     * One of SizeTypeEnum's values; required when $sizeSupport is on.
     */
    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Choice(callback: [SizeTypeEnum::class, 'values'])]
    #[Groups(['product:read:details', 'product:read', 'basket:read', 'order:read'])]
    private ?string $sizeType = null;

    /**
     * Keywords (tags) of the product. A new product starts with its subcategory's keywords; the admin removes or
     * adds some. Cleaned by KeywordNormalizer.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    // @phpstan-ignore property.unusedType (rows saved before this column existed load NULL)
    private ?array $keywords = [];

    /**
     * Lowercase copy of $keywords ("mini pc | gaming pc"), kept by setKeywords() for the catalog search: the JSON
     * column escapes accents ("\u00e9") on SQLite and MariaDB, so LIKE cannot search it. Never serialized.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $keywordsSearch = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?int $numberOfView = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?int $numberOfReturn = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?int $numberOfOrder = null;

    /**
     * @var Collection<int, Rating>
     */
    #[ORM\OneToMany(targetEntity: Rating::class, mappedBy: 'product', orphanRemoval: true)]
    private Collection $ratings;

    /** @var Collection<int, DealItem> the product in deal campaigns (one live at a time) */
    #[ORM\OneToMany(targetEntity: DealItem::class, mappedBy: 'product')]
    private Collection $dealItems;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?int $productRate = null;

    #[ORM\Column(nullable: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private ?int $totalRates = null;

    /**
     * @var Collection<int, RelatedProduct>
     */
    #[ORM\OneToMany(targetEntity: RelatedProduct::class, mappedBy: 'product', orphanRemoval: true)]
    private Collection $relatedProducts;

    /**
     * @var Collection<int, CarCompatibility>
     */
    #[ORM\OneToMany(targetEntity: CarCompatibility::class, mappedBy: 'product', orphanRemoval: true)]
    #[Groups(['product:read:details', 'product:read'])]
    private Collection $carCompatibilities;



    public function __construct(
    ) {
        $this->createdAt = new \DateTime();
        $this->viewCount = 0;
        $this->photos = new ArrayCollection();
        $this->lastScrappingAt = null;
        $this->updatedAt = new \DateTime();
        $this->latestPrice = null;
        $this->acceptReturn = false;
        $this->primeDelivery = false;
        $this->sellerChoice = false;
        $this->sizeSupport = false;
        $this->showConditionChart = false;
        $this->extendedWarranty = false;
        $this->ratings = new ArrayCollection();
        $this->dealItems = new ArrayCollection();
        $this->relatedProducts = new ArrayCollection();
        $this->carCompatibilities = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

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

    /**
     * @return Collection<int, Photo>
     */
    public function getPhotos(): Collection
    {
        return $this->photos;
    }

    public function addPhoto(Photo $photo): static
    {
        if (!$this->photos->contains($photo)) {
            $this->photos->add($photo);
            $photo->setProduct($this);
        }

        return $this;
    }

    public function removePhoto(Photo $photo): static
    {
        if ($this->photos->removeElement($photo)) {
            // set the owning side to null (unless already changed)
            if ($photo->getProduct() === $this) {
                $photo->setProduct(null);
            }
        }

        return $this;
    }

    public function getScrappingUrl(): ?string
    {
        return $this->scrappingUrl;
    }

    public function setScrappingUrl(?string $scrappingUrl): static
    {
        $this->scrappingUrl = $scrappingUrl;

        return $this;
    }

    public function getCurrentSupplierLink(): ?string
    {
        return $this->currentSupplierLink;
    }

    public function setCurrentSupplierLink(?string $currentSupplierLink): static
    {
        $link = null !== $currentSupplierLink ? trim($currentSupplierLink) : null;
        $this->currentSupplierLink = '' === $link ? null : $link;

        return $this;
    }

    public function getSellerAsin(): ?string
    {
        return $this->sellerAsin;
    }

    public function setSellerAsin(?string $sellerAsin): static
    {
        $asin = null !== $sellerAsin ? trim($sellerAsin) : null;
        $this->sellerAsin = '' === $asin ? null : $asin;

        return $this;
    }

    public function getSeller(): ?string
    {
        return $this->seller;
    }

    public function setSeller(string $seller): static
    {
        $this->seller = $seller;

        return $this;
    }

    public function getBrand(): ?string
    {
        return $this->brand;
    }

    public function setBrand(string $brand): static
    {
        $this->brand = $brand;

        return $this;
    }

    public function getUsdPrice(): ?float
    {
        return $this->usdPrice;
    }

    public function setUsdPrice(float $usdPrice): static
    {
        $this->usdPrice = $usdPrice;

        return $this;
    }

    #[Groups(['product:read:admin', 'order:read:admin', 'product:read:details', 'product:read', 'basket:read', 'order:read'])]
    #[SerializedName('isAvailable')]
    public function isAvailable(): ?bool
    {
        return $this->isAvailable;
    }

    public function setIsAvailable(bool $isAvailable): static
    {
        $this->isAvailable = $isAvailable;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getCustomerSays(): ?string
    {
        return $this->customerSays;
    }

    public function setCustomerSays(?string $customerSays): static
    {
        $this->customerSays = $customerSays;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getFeatures(): ?array
    {
        return $this->features;
    }

    public function setFeatures(?array $features): static
    {
        $this->features = $features;

        return $this;
    }

    public function getVariants(): ?array
    {
        return $this->variants;
    }

    public function setVariants(?array $variants): static
    {
        $this->variants = $variants;

        return $this;
    }

    /**
     * @return array<string, float>|null
     */
    public function getVariantSourcePrices(): ?array
    {
        return $this->variantSourcePrices;
    }

    /**
     * Keeps only positive amounts.
     *
     * @param array<array-key, mixed> $prices variant id => USD source cost
     */
    public function setVariantSourcePrices(array $prices): static
    {
        $clean = [];
        foreach ($prices as $id => $price) {
            if (is_numeric($price) && (float) $price > 0) {
                $clean[$id] = (float) $price;
            }
        }
        $this->variantSourcePrices = [] === $clean ? null : $clean;

        return $this;
    }

    /**
     * @return array<string, string>|null
     */
    public function getVariantSourceIds(): ?array
    {
        return $this->variantSourceIds;
    }

    /**
     * Keeps only non-empty strings.
     *
     * @param array<array-key, mixed> $ids variant id => the source's id
     */
    public function setVariantSourceIds(array $ids): static
    {
        $clean = [];
        foreach ($ids as $id => $sourceId) {
            if (is_string($sourceId) && '' !== trim($sourceId)) {
                $clean[$id] = trim($sourceId);
            }
        }
        $this->variantSourceIds = [] === $clean ? null : $clean;

        return $this;
    }

    public function getLastScrappingAt(): ?\DateTime
    {
        return $this->lastScrappingAt;
    }

    public function setLastScrappingAt(?\DateTime $lastScrappingAt): static
    {
        $this->lastScrappingAt = $lastScrappingAt;

        return $this;
    }

    public function getDetails(): ?array
    {
        return $this->details;
    }

    public function setDetails(?array $details): static
    {
        $this->details = $details;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getViewCount(): int
    {
        return $this->viewCount;
    }

    public function setViewCount(int $viewCount): static
    {
        $this->viewCount = $viewCount;

        return $this;
    }

    public function getOrderCount(): int
    {
        return $this->orderCount;
    }

    public function setOrderCount(int $orderCount): static
    {
        $this->orderCount = $orderCount;

        return $this;
    }

    public function getReturnCount(): int
    {
        return $this->returnCount;
    }

    public function setReturnCount(int $returnCount): static
    {
        $this->returnCount = $returnCount;

        return $this;
    }

    public function getCancelCount(): int
    {
        return $this->cancelCount;
    }

    public function setCancelCount(int $cancelCount): static
    {
        $this->cancelCount = $cancelCount;

        return $this;
    }

    #[Groups(['product:read', 'product:read:details', 'order:read', 'basket:read', 'wishlist:read', 'product_return:read'])]
    public function getActualPrice(): ?float
    {
        return null !== $this->fullPrice ? PriceCalculator::calculate($this->fullPrice) : null;
    }

    /**
     * The previous ("was") price converted like getActualPrice(), so the front end can show the difference with it.
     * Null when there is no latestPrice.
     */
    #[Groups(['product:read', 'product:read:details', 'basket:read', 'wishlist:read'])]
    public function getLastPrice(): ?float
    {
        if (null === $this->latestPrice || $this->latestPrice <= 0) {
            return null;
        }

        return PriceCalculator::calculate($this->latestPrice);
    }

    /**
     * Variants with their retail "price" converted like getActualPrice(). Kept separate from "variants" so the
     * raw values can be edited and saved back untouched.
     *
     * Each variant also gets a "previousPrice" (its was-price): the variant's actualPrice scaled by the
     * product's own markdown (getLastPrice() / getActualPrice()), so every variant shows the same
     * percentage off as the main item. Null when the main item has no was-price above its price.
     *
     * @return array<int, array<string, mixed>>|null
     */
    #[Groups(['product:read:details'])]
    public function getActualVariants(): ?array
    {
        if (null === $this->variants) {
            return null;
        }

        $deal = $this->getActiveDealItem();

        // Main item's markdown, e.g. 1.25 when it was 25% more expensive. Null when there is none.
        $actualPrice = $this->getActualPrice();
        $lastPrice = $this->getLastPrice();
        $markdown = null !== $lastPrice && null !== $actualPrice && $actualPrice > 0 && $lastPrice > $actualPrice
            ? $lastPrice / $actualPrice
            : null;

        return array_map(static function (mixed $variant) use ($markdown, $deal): mixed {
            if (!is_array($variant)) {
                return $variant;
            }

            $price = $variant['price'] ?? null;
            if (is_string($price)) {
                // Take the first amount only ("$1,299.99", "USD 19.99 - 29.99"), never glue several numbers together.
                $price = preg_match('/\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|\.\d+/', $price, $matches) ? str_replace(',', '', $matches[0]) : null;
            }
            $variant['actualPrice'] = is_numeric($price) && (float) $price > 0
                ? PriceCalculator::calculate((float) $price)
                : null;

            $variant['previousPrice'] = null !== $markdown && null !== $variant['actualPrice']
                ? round($variant['actualPrice'] * $markdown)
                : null;
            // The variant's price while the product's deal is live; actualPrice stays the normal price.
            $variant['dealPrice'] = null !== $deal && null !== $variant['actualPrice'] ? $deal->apply((float) $variant['actualPrice']) : null;

            return $variant;
        }, $this->variants);
    }

    /**
     * How many variants (options) the customer can pick from, for the listing cards ("3 options"): the variants that
     * have a title or name. 0 for a product without variants.
     */
    #[Groups(['product:read'])]
    public function getVariantCount(): int
    {
        $count = 0;
        foreach ($this->variants ?? [] as $variant) {
            if (is_array($variant) && null !== self::getVariantLabel($variant)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * The lowest price the customer can pick on the product page (the deal price while a deal is live), for the
     * listing cards ("From 45 000 FCFA"). That is the cheapest variant: the product's own price only counts when a
     * variant has no price and is sold at it. Null for a product without variants.
     */
    #[Groups(['product:read'])]
    public function getFromPrice(): ?float
    {
        if (0 === $this->getVariantCount()) {
            return null;
        }
        $deal = $this->getActiveDealItem();
        $prices = [];
        $main = $this->getActualPrice();
        foreach ($this->getActualVariants() ?? [] as $variant) {
            if (null === self::getVariantLabel($variant)) {
                continue;
            }
            $price = $variant['actualPrice'] ?? $main;
            if (is_numeric($price) && (float) $price > 0) {
                $prices[] = (float) $price;
            }
        }
        if ([] === $prices) {
            return null;
        }
        $lowest = min($prices);

        return null !== $deal ? $deal->apply($lowest) : $lowest;
    }

    /**
     * Title/name identifying a variant object, or null when it has none.
     *
     * @param array<string, mixed>|null $variant
     */
    public static function getVariantLabel(?array $variant): ?string
    {
        $label = $variant['title'] ?? $variant['name'] ?? null;

        return is_string($label) && '' !== trim($label) ? trim($label) : null;
    }

    /**
     * Variant label and picked size as one line for receipts and emails, e.g. "Red · Taille M".
     *
     * @param array<string, mixed>|null $variant
     */
    public static function getVariantAndSizeLabel(?array $variant, ?string $size): ?string
    {
        $parts = array_filter([
            self::getVariantLabel($variant),
            null !== $size && '' !== $size ? 'Taille ' . $size : null,
        ]);

        return [] === $parts ? null : implode(' · ', $parts);
    }

    /**
     * The stored variant (raw, as saved by the admin) matching the given one by title/name, or null when unknown.
     *
     * @param array<string, mixed>|null $variant
     *
     * @return array<string, mixed>|null
     */
    public function findVariant(?array $variant): ?array
    {
        $needle = self::getVariantLabel($variant);
        if (null === $needle) {
            return null;
        }

        foreach ($this->variants ?? [] as $candidate) {
            $label = is_array($candidate) ? self::getVariantLabel($candidate) : null;
            if (null !== $label && mb_strtolower($label) === mb_strtolower($needle)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Retail price of the given variant (matched by title/name), falling back to getActualPrice()
     * when no variant is given, it is unknown, or it has no usable price.
     *
     * @param array<string, mixed>|null $variant
     */
    /**
     * The product's live deal, when $quantity units can be bought at its price now (or at $at).
     */
    public function getActiveDealItem(int $quantity = 1, ?\DateTimeInterface $at = null): ?DealItem
    {
        foreach ($this->dealItems as $item) {
            if ($item->isAvailableFor($quantity, $at)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The price while a deal is live (actualPrice minus the deal's percentage), null otherwise. actualPrice itself
     * always stays the normal price.
     */
    #[Groups(['product:read', 'product:read:details', 'basket:read', 'wishlist:read'])]
    public function getDealPrice(): ?float
    {
        $deal = $this->getActiveDealItem();
        $price = $this->getActualPrice();

        return null !== $deal && null !== $price ? $deal->apply($price) : null;
    }

    /**
     * The live deal for the storefront: percentage, end, units left at the deal price (null: no limit), campaign.
     *
     * @return array{percent: int, endsAt: ?string, remaining: ?int, campaign: array{id: ?int, title: ?string, slug: ?string, color: string}}|null
     */
    #[Groups(['product:read', 'product:read:details', 'basket:read', 'wishlist:read'])]
    public function getDeal(): ?array
    {
        $deal = $this->getActiveDealItem();
        if (null === $deal) {
            return null;
        }
        $campaign = $deal->getCampaign();

        return [
            'percent' => $deal->getDiscountPercent(),
            'endsAt' => $campaign->getEndsAt()?->format(\DateTimeInterface::ATOM),
            'remaining' => $deal->getRemainingQuantity(),
            'campaign' => ['id' => $campaign->getId(), 'title' => $campaign->getTitle(), 'slug' => $campaign->getSlug(), 'color' => $campaign->getColor()],
        ];
    }

    /**
     * What a customer pays for one unit of $variant when buying $quantity: the deal price while the deal is live and
     * has enough units left for the whole line, else the normal price.
     *
     * @param array<string, mixed>|null $variant
     */
    public function getEffectivePriceForVariant(?array $variant, int $quantity = 1): ?float
    {
        $price = $this->getActualPriceForVariant($variant);
        $deal = $this->getActiveDealItem($quantity);

        return null !== $deal && null !== $price ? $deal->apply($price) : $price;
    }

    /**
     * @return Collection<int, DealItem>
     */
    public function getDealItems(): Collection
    {
        return $this->dealItems;
    }

    public function getActualPriceForVariant(?array $variant): ?float
    {
        $needle = self::getVariantLabel($variant);
        if (null !== $needle) {
            foreach ($this->getActualVariants() ?? [] as $candidate) {
                $label = self::getVariantLabel($candidate);
                if (null !== $label && mb_strtolower($label) === mb_strtolower($needle) && isset($candidate['actualPrice'])) {
                    return (float) $candidate['actualPrice'];
                }
            }
        }

        return $this->getActualPrice();
    }

    public function isShowConditionChart(): ?bool
    {
        return $this->showConditionChart;
    }

    public function setShowConditionChart(?bool $showConditionChart): static
    {
        $this->showConditionChart = $showConditionChart;

        return $this;
    }

    public function isExtendedWarranty(): ?bool
    {
        return $this->extendedWarranty;
    }

    public function setExtendedWarranty(?bool $extendedWarranty): static
    {
        $this->extendedWarranty = $extendedWarranty;

        return $this;
    }

    public function isSizeSupport(): ?bool
    {
        return $this->sizeSupport;
    }

    public function setSizeSupport(?bool $sizeSupport): static
    {
        $this->sizeSupport = $sizeSupport;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getKeywords(): array
    {
        return $this->keywords ?? [];
    }

    /**
     * @param array<mixed>|null $keywords
     */
    public function setKeywords(?array $keywords): static
    {
        $this->keywords = KeywordNormalizer::normalize($keywords);
        $this->keywordsSearch = [] === $this->keywords ? null : mb_strtolower(implode(' | ', $this->keywords));

        return $this;
    }

    public function getKeywordsSearch(): ?string
    {
        return $this->keywordsSearch;
    }

    public function getSizeType(): ?string
    {
        return $this->sizeType;
    }

    public function setSizeType(?string $sizeType): static
    {
        $this->sizeType = $sizeType;

        return $this;
    }

    /**
     * Whether a size must be picked for this product (size support on with a known size type).
     */
    public function requiresSize(): bool
    {
        return true === $this->sizeSupport && null !== SizeTypeEnum::tryFrom((string) $this->sizeType);
    }

    /**
     * The sizes the customer can choose from, empty when the product isn't sold by size.
     *
     * @return list<string>
     */
    #[Groups(['product:read:details', 'product:read'])]
    public function getSizeOptions(): array
    {
        return $this->requiresSize() ? SizeTypeEnum::from((string) $this->sizeType)->sizes() : [];
    }

    /**
     * The canonical spelling of a customer-picked size, or null when the product isn't sold by size or the size isn't valid for it.
     */
    public function resolveSize(mixed $size): ?string
    {
        return $this->requiresSize() ? SizeTypeEnum::from((string) $this->sizeType)->normalizeSize($size) : null;
    }

    #[Assert\Callback]
    public function validateSizeSupport(ExecutionContextInterface $context): void
    {
        if (true === $this->sizeSupport && null === $this->sizeType) {
            $context->buildViolation('A size type is required when size support is enabled.')
                ->atPath('sizeType')
                ->addViolation();
        }
    }

    /**
     * Flot Care: used products are only covered by the 5-day return, never by the extended warranty.
     */
    #[Assert\Callback]
    public function validateExtendedWarranty(ExecutionContextInterface $context): void
    {
        if (true === $this->extendedWarranty && self::PRODUCT_CONDITION_USED === $this->productCondition) {
            $context->buildViolation('A used product cannot have an extended warranty.')
                ->atPath('extendedWarranty')
                ->addViolation();
        }
    }

    public function getSubcategory(): ?Subcategory
    {
        return $this->subcategory;
    }

    public function setSubcategory(?Subcategory $subcategory): static
    {
        $this->subcategory = $subcategory;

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

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getLatestPrice(): ?float
    {
        return $this->latestPrice;
    }

    public function setLatestPrice(?float $latestPrice): static
    {
        $this->latestPrice = $latestPrice;

        return $this;
    }

    public function getFullPrice(): ?float
    {
        return $this->fullPrice;
    }

    public function setFullPrice(float $fullPrice): static
    {
        $this->fullPrice = $fullPrice;

        return $this;
    }

    public function getOverallRating(): ?float
    {
        return $this->overallRating;
    }

    public function setOverallRating(?float $overallRating): static
    {
        $this->overallRating = $overallRating;

        return $this;
    }

    public function getOverallRatingsCounts(): ?int
    {
        return $this->overallRatingsCounts;
    }

    public function setOverallRatingsCounts(?int $overallRatingsCounts): static
    {
        $this->overallRatingsCounts = $overallRatingsCounts;

        return $this;
    }

    public function getReturnPolicy(): ?string
    {
        return $this->returnPolicy;
    }

    public function setReturnPolicy(?string $returnPolicy): static
    {
        $this->returnPolicy = $returnPolicy;

        return $this;
    }

    public function getProductCondition(): ?string
    {
        return $this->productCondition;
    }

    public function setProductCondition(string $productCondition): static
    {
        $this->productCondition = $productCondition;

        return $this;
    }

    public function isAcceptReturn(): ?bool
    {
        return $this->acceptReturn;
    }

    public function setAcceptReturn(?bool $acceptReturn): static
    {
        $this->acceptReturn = $acceptReturn;

        return $this;
    }

    #[Groups(['product:read:details', 'product:read'])]
    public function isPrimeDelivery(): ?bool
    {
        return $this->primeDelivery;
    }

    public function setPrimeDelivery(?bool $primeDelivery): static
    {
        $this->primeDelivery = $primeDelivery;

        return $this;
    }


    #[Groups(['product:read:details', 'product:read'])]
    public function isSellerChoice(): ?bool
    {
        return $this->sellerChoice;
    }

    public function setSellerChoice(?bool $sellerChoice): static
    {
        $this->sellerChoice = $sellerChoice;

        return $this;
    }

    #[Groups(['product:read', 'product:read:details'])]
    #[SerializedName('amountSaved')]
    public function getAmountSaved(): ?float
    {
        return $this->getLastPrice() - $this->getActualPrice();
    }

    #[Groups(['product_return:read', 'assignDelivery:driver'])]
    public function getCoverImage(): ?string
    {
        $photos = $this->photos;
        if (count($photos) === 0) {
            return null;
        }
        foreach ($photos as $photo) {
            if ($photo->isCover()) {
                return $photo->getUrl();
            }
        }
        return $this->photos[0]?->getUrl();
    }

    public function getNumberOfView(): ?int
    {
        return $this->numberOfView;
    }

    public function setNumberOfView(?int $numberOfView): static
    {
        $this->numberOfView = $numberOfView;

        return $this;
    }

    public function getNumberOfReturn(): ?int
    {
        return $this->numberOfReturn;
    }

    public function setNumberOfReturn(?int $numberOfReturn): static
    {
        $this->numberOfReturn = $numberOfReturn;

        return $this;
    }

    public function getNumberOfOrder(): ?int
    {
        return $this->numberOfOrder;
    }

    public function setNumberOfOrder(?int $numberOfOrder): static
    {
        $this->numberOfOrder = $numberOfOrder;

        return $this;
    }

    /**
     * @return Collection<int, Rating>
     */
    public function getRatings(): Collection
    {
        return $this->ratings;
    }

    public function addRating(Rating $rating): static
    {
        if (!$this->ratings->contains($rating)) {
            $this->ratings->add($rating);
            $rating->setProduct($this);
        }

        return $this;
    }

    public function removeRating(Rating $rating): static
    {
        if ($this->ratings->removeElement($rating)) {
            // set the owning side to null (unless already changed)
            if ($rating->getProduct() === $this) {
                $rating->setProduct(null);
            }
        }

        return $this;
    }

    public function getProductRate(): ?int
    {
        return $this->productRate;
    }

    public function setProductRate(?int $productRate): static
    {
        $this->productRate = $productRate;

        return $this;
    }

    public function getTotalRates(): ?int
    {
        return $this->totalRates;
    }

    public function setTotalRates(?int $totalRates): static
    {
        $this->totalRates = $totalRates;

        return $this;
    }

    /**
     * @return Collection<int, RelatedProduct>
     */
    public function getRelatedProducts(): Collection
    {
        return $this->relatedProducts;
    }

    public function addRelatedProduct(RelatedProduct $relatedProduct): static
    {
        if (!$this->relatedProducts->contains($relatedProduct)) {
            $this->relatedProducts->add($relatedProduct);
            $relatedProduct->setProduct($this);
        }

        return $this;
    }

    public function removeRelatedProduct(RelatedProduct $relatedProduct): static
    {
        if ($this->relatedProducts->removeElement($relatedProduct)) {
            // set the owning side to null (unless already changed)
            if ($relatedProduct->getProduct() === $this) {
                $relatedProduct->setProduct(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, CarCompatibility>
     */
    public function getCarCompatibilities(): Collection
    {
        return $this->carCompatibilities;
    }

    public function addCarCompatibility(CarCompatibility $carCompatibility): static
    {
        if (!$this->carCompatibilities->contains($carCompatibility)) {
            $this->carCompatibilities->add($carCompatibility);
            $carCompatibility->setProduct($this);
        }

        return $this;
    }

    public function removeCarCompatibility(CarCompatibility $carCompatibility): static
    {
        if ($this->carCompatibilities->removeElement($carCompatibility)) {
            // set the owning side to null (unless already changed)
            if ($carCompatibility->getProduct() === $this) {
                $carCompatibility->setProduct(null);
            }
        }

        return $this;
    }
}