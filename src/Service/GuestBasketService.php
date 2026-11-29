<?php

namespace App\Service;
use App\Entity\Basket;
use App\Entity\BasketItem;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Wishlist;
use App\Repository\BasketItemRepository;
use App\Repository\BasketRepository;
use App\Service\UniqUidGenerator;
use Doctrine\ORM\EntityManagerInterface;

class GuestBasketService
{
  public function __construct(
    private UniqUidGenerator $uniqUidGenerator,
    private BasketRepository $basketRepository,
    private EntityManagerInterface $entityManager,
    private BasketItemRepository $basketItemRepository,
  ) {
  }

  public function createOrRetrieveBasket(
    ?string $basketUid = null
  ) {
    return $basketUid ? $this->retrieveBasket($basketUid) : $this->createBasketAndPersist();
  }

  /**
   * The guest basket with this uid, or null when there is none (no cookie yet, or
   * an unknown/stale uid). Never creates one.
   */
  public function findBasket(?string $basketUid): ?Basket
  {
    if (null === $basketUid || '' === $basketUid) {
      return null;
    }

    return $this->basketRepository->findOneBy(['uid' => $basketUid]);
  }

  /**
   * A new, empty guest basket (persisted).
   */
  public function createBasket(): Basket
  {
    return $this->createBasketAndPersist();
  }

  private function retrieveBasket(string $basketUid): Basket
  {
    $basket = $this->basketRepository->findOneBy(['uid' => $basketUid]);
    if (!$basket) {
      return $this->createBasketAndPersist();
    }
    return $basket;
  }

  private function createBasketAndPersist(): Basket
  {
    $basketUid = $this->uniqUidGenerator->generateUniqueUid(
      Basket::class
    );
    $basket = new Basket();

    $basket->setUid($basketUid);
    $basket->setCreatedAt(new \DateTimeImmutable());

    $this->entityManager->persist($basket);
    $this->entityManager->flush();

    return $basket;
  }


  /**
   * @param array<string, mixed>|null $variant
   */
  public function addToBasket(Product $product, ?string $basketUid, int $quantity = 1, ?array $variant = null): BasketItem
  {
    $basket = $this->retrieveBasket($basketUid);

    $existingItem = null;
    foreach ($this->basketItemRepository->findBy(['basket' => $basket, 'product' => $product]) as $candidate) {
      if ($candidate->isSameVariant($variant)) {
        $existingItem = $candidate;
        break;
      }
    }

    if ($existingItem) {
      $existingItem->setQuantity($existingItem->getQuantity() + $quantity);
      $this->entityManager->persist($existingItem);
      $this->entityManager->flush();

      return $existingItem;
    }

    $basketItem = new BasketItem();
    $basketItem->setProduct($product);
    $basketItem->setVariant($variant);
    $basketItem->setPriceAtAdd($product->getActualPriceForVariant($variant));
    $basketItem->setBasket($basket);
    $basketItem->setQuantity($quantity);
    $this->entityManager->persist($basketItem);
    $this->entityManager->flush();

    return $basketItem;
  }

  public function removeFromBasket(?string $basketUid, BasketItem $basketItem): void
  {
    $basket = $this->retrieveBasket($basketUid);
    if ($basket->getBasketItems()->contains($basketItem)) {
      $this->entityManager->remove($basketItem);
      $this->entityManager->flush();
    }
  }

  public function updateBasketItemQuantity(?string $basketUid, BasketItem $basketItem, int $newQuantity): BasketItem
  {
    $basket = $this->retrieveBasket($basketUid);
    if ($basket->getBasketItems()->contains($basketItem)) {
      $basketItem->setQuantity($newQuantity);
      $this->entityManager->persist($basketItem);
      $this->entityManager->flush();
    }

    return $basketItem;
  }

  public function clearBasket(?string $basketUid): void
  {
    $basket = $this->retrieveBasket($basketUid);
    foreach ($basket->getBasketItems() as $basketItem) {
      $this->entityManager->remove($basketItem);
    }
    $this->entityManager->flush();
  }

  public function moveWishlistToBasket(?string $basketUid, Wishlist $wishlist): void
  {
    $productInWishlist = $wishlist->getProduct();
    $this->addToBasket($productInWishlist, $basketUid, 1, null);
    $this->entityManager->remove($wishlist);
    $this->entityManager->flush();
  }

  public function mergeGuestBasketIntoUserBasket(?string $guestBasketUid, User $user): Basket
  {
    $userBasket = $this->basketRepository->findOneBy(['user' => $user]);
    if (!$userBasket) {
      $userBasket = $this->createBasketAndPersist();
      $userBasket->setUser($user);
      $this->entityManager->persist($userBasket);
      $this->entityManager->flush();
    }
    $guestBasket = $this->retrieveBasket($guestBasketUid);

    $userBasketItemsByProduct = [];
    foreach ($userBasket->getBasketItems() as $item) {
      $userBasketItemsByProduct[$item->getProduct()->getId()] = $item;
    }

    $guestItems = $guestBasket->getBasketItems()->toArray();

    foreach ($guestItems as $guestItem) {
      $productId = $guestItem->getProduct()->getId();

      if (isset($userBasketItemsByProduct[$productId])) {
        $existingItem = $userBasketItemsByProduct[$productId];
        $newQuantity = max($existingItem->getQuantity(), $guestItem->getQuantity());
        $existingItem->setQuantity($newQuantity);

        $guestBasket->removeBasketItem($guestItem);
        $this->entityManager->remove($guestItem);
      } else {
        $guestBasket->removeBasketItem($guestItem);

        $guestItem->setBasket($userBasket);
        $userBasket->addBasketItem($guestItem);

        $this->entityManager->persist($guestItem);
      }
    }

    $this->entityManager->flush();

    return $userBasket;
  }
}