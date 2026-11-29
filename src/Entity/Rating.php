<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use App\Repository\RatingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;

#[ApiResource(
    operations: [
        // Admin list of every rating (live or pending moderation), newest first.
        new GetCollection(
            uriTemplate: '/admin/ratings',
            security: "is_granted('ROLE_ADMIN')",
            order: ['createdAt' => 'DESC', 'id' => 'DESC'],
            paginationItemsPerPage: 20,
            normalizationContext: ['groups' => ['rating:read:admin']],
        ),
    ],
)]
#[ORM\Entity(repositoryClass: RatingRepository::class)]
class Rating
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['rating:read:admin'])]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'ratings')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Product $product = null;

    #[ORM\Column]
    #[Groups(['rating:read:admin'])]
    private ?int $rate = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups(['rating:read:admin'])]
    private ?string $content = null;

    #[ORM\Column(type: Types::SIMPLE_ARRAY, nullable: true)]
    #[Groups(['rating:read:admin'])]
    private ?array $tags = null;

    #[ORM\Column]
    #[Groups(['rating:read:admin'])]
    private ?\DateTime $createdAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $ratedBy = null;

    #[ORM\Column]
    #[Groups(['rating:read:admin'])]
    private ?bool $isLive = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Order $currentOrder = null;

    #[ORM\Column(length: 12)]
    #[Groups(['rating:read:admin'])]
    private ?string $uid = null;

    /**
     * Public GCS URLs of the images attached to the rating (images/ratings/{uid}/).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups(['rating:read:admin'])]
    private ?array $images = null;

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

    public function getRate(): ?int
    {
        return $this->rate;
    }

    public function setRate(int $rate): static
    {
        $this->rate = $rate;

        return $this;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function setContent(?string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getTags(): ?array
    {
        return $this->tags;
    }

    public function setTags(?array $tags): static
    {
        $this->tags = $tags;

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

    public function getRatedBy(): ?User
    {
        return $this->ratedBy;
    }

    public function setRatedBy(?User $ratedBy): static
    {
        $this->ratedBy = $ratedBy;

        return $this;
    }


    #[Groups(['rating:read:admin'])]
    #[SerializedName('isLive')]
    public function isLive(): ?bool
    {
        return $this->isLive;
    }

    public function setIsLive(bool $isLive): static
    {
        $this->isLive = $isLive;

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

    public function getUid(): ?string
    {
        return $this->uid;
    }

    public function setUid(string $uid): static
    {
        $this->uid = $uid;

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getImages(): ?array
    {
        return $this->images;
    }

    /**
     * @param list<string>|null $images
     */
    public function setImages(?array $images): static
    {
        $this->images = $images;

        return $this;
    }

    /**
     * The rated product, flattened so the admin list doesn't depend on Product's groups.
     *
     * @return array{uid: ?string, title: ?string, slug: ?string, coverImage: ?string}|null
     */
    #[Groups(['rating:read:admin'])]
    public function getProductSummary(): ?array
    {
        if (!$this->product) {
            return null;
        }

        return [
            'uid' => $this->product->getUid(),
            'title' => $this->product->getTitle(),
            'slug' => $this->product->getSlug(),
            'coverImage' => $this->product->getCoverImage(),
        ];
    }

    /**
     * The customer who posted the rating.
     *
     * @return array{fullName: string, email: ?string}|null
     */
    #[Groups(['rating:read:admin'])]
    public function getRatedBySummary(): ?array
    {
        if (!$this->ratedBy) {
            return null;
        }

        return [
            'fullName' => $this->ratedBy->getFullName(),
            'email' => $this->ratedBy->getEmail(),
        ];
    }

    /**
     * Uid of the order the rated product was bought in.
     */
    #[Groups(['rating:read:admin'])]
    public function getOrderUid(): ?string
    {
        return $this->currentOrder?->getUid();
    }
}