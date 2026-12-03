<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Product;
use App\Entity\ProductCollection;
use App\Entity\ProductCollectionItem;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The products of a collection, added and removed one at a time from the manager.
 */
class ProductCollectionService
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * The collection's products, in the order they were added, as the manager lists them.
     *
     * @return list<array<string, mixed>>
     */
    public function listProducts(ProductCollection $collection): array
    {
        $products = [];
        foreach ($collection->getItems() as $item) {
            $product = $item->getProduct();
            $products[] = [
                'id' => $product->getId(),
                'uid' => $product->getUid(),
                'title' => $product->getTitle(),
                'slug' => $product->getSlug(),
                'coverImage' => $product->getCoverImage(),
                'actualPrice' => $product->getActualPrice(),
                'isAvailable' => (bool) $product->isAvailable(),
                'category' => $product->getCategory()?->getTitle(),
                'subcategory' => $product->getSubcategory()?->getTitle(),
                'position' => $item->getPosition(),
                'addedAt' => $item->getAddedAt()->format(DateTimeInterface::ATOM),
            ];
        }

        return $products;
    }

    /**
     * Adds the product at the end of the collection.
     *
     * @return bool false when the product is already in it
     */
    public function addProduct(ProductCollection $collection, Product $product): bool
    {
        $last = 0;
        foreach ($collection->getItems() as $item) {
            if ($item->getProduct()->getId() === $product->getId()) {
                return false;
            }
            $last = max($last, $item->getPosition());
        }

        $item = new ProductCollectionItem($collection, $product, $last + 1);
        $collection->getItems()->add($item);
        $collection->touch();
        $this->entityManager->persist($item);
        $this->entityManager->flush();

        return true;
    }

    /**
     * @return bool false when the product is not in the collection
     */
    public function removeProduct(ProductCollection $collection, Product $product): bool
    {
        foreach ($collection->getItems() as $item) {
            if ($item->getProduct()->getId() === $product->getId()) {
                // orphanRemoval deletes the item.
                $collection->getItems()->removeElement($item);
                $collection->touch();
                $this->entityManager->flush();

                return true;
            }
        }

        return false;
    }
}
