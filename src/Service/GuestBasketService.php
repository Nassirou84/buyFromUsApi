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
use Symfony\Component\HttpFoundation\Cookie;

class GuestBasketService
{
  /** Cookie holding a guest's basket uid (HttpOnly, 30 days). */
  public const COOKIE_NAME = 'guest_basket_uid';

  public function __construct(
    private UniqUidGenerator $uniqUidGenerator,
    private BasketRepository $basketRepository,
    private EntityManagerInterface $entityManager,
    private BasketItemRepository $basketItemRepository,
    private DealService $dealService,
    private string $environment,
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

  /**
   * Cookie that hands a guest their basket uid. In production, SameSite=None + Secure
   * because the storefront calls the API from another origin over HTTPS; locally/in
   * tests, SameSite=None would silently drop the cookie since it requires HTTPS.
   */
  public function createCookie(string $basketUid): Cookie
  {
    $isSecureEnvironment = 'prod' === $this->environment;

    return Cookie::create(self::COOKIE_NAME)
      ->withValue($basketUid)
      ->withExpires(new \DateTimeImmutable('+30 days'))
      ->withPath('/')
      ->withHttpOnly(true)
      ->withSecure($isSecureEnvironment)
      ->withSameSite($isSecureEnvironment ? Cookie::SAMESITE_NONE : Cookie::SAMESITE_LAX);
  }

  /**
   * The guest basket for this uid, or a new one when there is none (no cookie yet,
   * or an unknown/stale uid).
   */
  private function retrieveBasket(?string $basketUid): Basket
  {
    return $this->findBasket($basketUid) ?? $this->createBasketAndPersist();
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
   * @param string|null $size canonical size (Product::resolveSize()), null for products not sold by size
   */
  public function addToBasket(Product $product, ?string $basketUid, int $quantity = 1, ?array $variant = null, bool $isFromRelated = false, ?string $size = null): BasketItem
  {
    $basket = $this->retrieveBasket($basketUid);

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
    $basketItem->lockCurrentPrice();
    $basketItem->setBasket($basket);
    $basketItem->setQuantity($quantity);
    // An existing item keeps its origin; only a new line records where it came from
    $basketItem->setIsFromRelated($isFromRelated);
    $this->entityManager->persist($basketItem);
    $this->entityManager->flush();
    $this->dealService->recordBasketAdd($product, $quantity, $quantity);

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
      $added = $newQuantity - (int) $basketItem->getQuantity();
      $basketItem->setQuantity($newQuantity);
      $this->entityManager->persist($basketItem);
      $this->entityManager->flush();
      if (null !== $basketItem->getProduct()) {
        $this->dealService->recordBasketAdd($basketItem->getProduct(), $added, $newQuantity);
      }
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

    $userBasketItems = $userBasket->getBasketItems()->toArray();

    $guestItems = $guestBasket->getBasketItems()->toArray();

    foreach ($guestItems as $guestItem) {
      $productId = $guestItem->getProduct()->getId();

      // Same line = same product, variant and size; a shirt in M and in L stay two lines.
      $existingItem = null;
      foreach ($userBasketItems as $userItem) {
        if ($userItem->getProduct()->getId() === $productId && $userItem->isSameLine($guestItem->getVariant(), $guestItem->getSize())) {
          $existingItem = $userItem;
          break;
        }
      }

      if (null !== $existingItem) {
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