<?php

declare(strict_types=1);

namespace App\Entity;

use DateTime;
use Doctrine\ORM\Mapping as ORM;

/**
 * One product of a ProductCollection, at its place in the collection (the order it was added in).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'UNIQ_COLLECTION_ITEM_PRODUCT', columns: ['collection_id', 'product_id'])]
class ProductCollectionItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line set by Doctrine */
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ProductCollection $collection;

    /** A deleted product leaves its collections. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\Column]
    private int $position;

    #[ORM\Column]
    private DateTime $addedAt;

    public function __construct(ProductCollection $collection, Product $product, int $position)
    {
        $this->collection = $collection;
        $this->product = $product;
        $this->position = $position;
        $this->addedAt = new DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCollection(): ProductCollection
    {
        return $this->collection;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getAddedAt(): DateTime
    {
        return $this->addedAt;
    }
}
