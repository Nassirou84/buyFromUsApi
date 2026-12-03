<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\User;
use App\Repository\BasketItemRepository;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use InvalidArgumentException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class BasketService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UniqUidGenerator $uniqUidGenerator,
        private BasketItemRepository $basketItemRepository,
        private NormalizerInterface $normalizer,
        private DealService $dealService,
    ) {
    }

    /**
     * The "basket:read" representation of a basket (user or guest) plus its current "total".
     *
     * @return array<string, mixed>
     */
    public function normalizeWithTotal(Basket $basket): array
    {
        $normalized = $this->normalizer->normalize($basket, null, ['groups' => ['basket:read']]);
        $normalized['total'] = $basket->getTotalAmount();

        return $normalized;
    }

    public function createBasketForUser(User $user): Basket
    {
        $basket = new Basket();
        $basket->setUser($user);
        $basket->setUid($this->uniqUidGenerator->generateUniqueUid(Basket::class));
        $this->entityManager->persist($basket);
        $this->entityManager->flush();

        return $basket;
    }

    /**
     * @param array<string, mixed>|null $variant
     * @param string|null               $size    canonical size (Product::resolveSize()), null for products not sold by size
     */
    public function addToBasket(User $user, $product, int $quantity = 1, ?array $variant = null, bool $isFromRelated = false, ?string $size = null): BasketItem
    {
        $basket = $user->getBasket();
        if (!$basket) {
            $basket = $this->createBasketForUser($user);
        }

        $existingItem = null;
        foreach ($this->basketItemRepository->findBy(['basket' => $basket, 'product' => $product]) as $candidate) {
            if ($candidate->isSameLine($variant, $size)) {
                $existingItem = $candidate;
                break;
            }
        }

        if ($existingItem) {
            $existingItem->setQuantity($existingItem->getQuantity() + $quantity);
            $this->entityManager->persist($existingItem);
            $this->entityManager->flush();
            $this->dealService->recordBasketAdd($product, $quantity, (int) $existingItem->getQuantity());

            return $existingItem;
        }

        $basketItem = new BasketItem();
        $basketItem->setProduct($product);
        $basketItem->setVariant($variant);
        $basketItem->setSize($size);
        $basketItem->setPriceAtAdd((float) $product->getEffectivePriceForVariant($variant));
        $basketItem->setBasket($basket);
        $basketItem->setQuantity($quantity);
        // An existing item keeps its origin; only a new line records where it came from
        $basketItem->setIsFromRelated($isFromRelated);
        $this->entityManager->persist($basketItem);
        $this->entityManager->flush();
        $this->dealService->recordBasketAdd($product, $quantity, $quantity);

        return $basketItem;
    }

    /**
     * Sets the size of a line already in $basket (e.g. moved from the wishlist without one). When the basket already
     * holds the same product + variant in that size, the two lines are merged and that other line is returned.
     *
     * @param string $size canonical size (Product::resolveSize())
     */
    public function changeBasketItemSize(Basket $basket, BasketItem $basketItem, string $size): BasketItem
    {
        if (!$basket->getBasketItems()->contains($basketItem)) {
            throw new InvalidArgumentException('Le panier ne contient pas cet article.');
        }

        foreach ($basket->getBasketItems() as $other) {
            if ($other !== $basketItem
                && $other->getProduct() === $basketItem->getProduct()
                && $other->isSameLine($basketItem->getVariant(), $size)) {
                $other->setQuantity($other->getQuantity() + $basketItem->getQuantity());
                $basket->removeBasketItem($basketItem);
                $this->entityManager->remove($basketItem);
                $this->entityManager->flush();

                return $other;
            }
        }

        $basketItem->setSize($size);
        $this->entityManager->flush();

        return $basketItem;
    }

    public function removeFromBasket(User $user, BasketItem $basketItem): void
    {
        $basket = $user->getBasket();
        if ($basket && $basket->getBasketItems()->contains($basketItem)) {
            $this->entityManager->remove($basketItem);
            $this->entityManager->flush();
        }
    }

    public function clearBasket(User $user): void
    {
        $basket = $user->getBasket();
        if ($basket) {
            foreach ($basket->getBasketItems() as $basketItem) {
                $this->entityManager->remove($basketItem);
            }
            $this->entityManager->flush();
        }
    }

    public function updateBasketItemQuantity(User $user, BasketItem $basketItem, int $quantity): BasketItem
    {
        $basket = $user->getBasket();
        if ($basket && $basket->getBasketItems()->contains($basketItem)) {
            if ($quantity <= 0) {
                $this->removeFromBasket($user, $basketItem);
            } else {
                $added = $quantity - (int) $basketItem->getQuantity();
                $basketItem->setQuantity($quantity);
                $this->entityManager->persist($basketItem);
                $this->entityManager->flush();
                if (null !== $basketItem->getProduct()) {
                    $this->dealService->recordBasketAdd($basketItem->getProduct(), $added, $quantity);
                }
            }
        } else {
            throw new Exception('Le panier de l\'utilisateur ne contient pas cet article.');
        }

        return $basketItem;
    }
}
