<?php

namespace App\Service;

use App\Entity\Basket;
use App\Entity\Order;
use App\Entity\PromoCode;
use App\Entity\PromoCodeUsage;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\PromoCodeRepository;
use App\Repository\PromoCodeUsageRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;


class PromoCodeService
{

  public function __construct(
    private PromoCodeRepository $promoCodeRepository,
    private PromoCodeUsageRepository $promoCodeUsageRepository,
    private OrderRepository $orderRepository,
    private EntityManagerInterface $entityManagerInterface
  ) {
  }

  public function markAsUsed(string $promoCode, Basket $basket): void
  {
    $promoCodeEntity = $this->promoCodeRepository->findOneBy(['code' => $promoCode]);
    if ($promoCodeEntity) {
      $promoCodeUsage = new PromoCodeUsage();
      $promoCodeUsage->setPromoCode($promoCodeEntity);
      $promoCodeUsage->setUser($basket->getUser());
      $this->entityManagerInterface->persist($promoCodeUsage);
      try {
        $this->entityManagerInterface->flush();
      } catch (UniqueConstraintViolationException) {
        // Two concurrent checkouts both passed the earlier "already used"
        // check; the DB-level unique constraint is the real guard here.
        throw new \Exception('promo_code_already_used');
      }
    }
  }

  public function checkPromoCode(string $promoCode, Basket $basket): bool
  {
    $promoCodeEntity = $this->promoCodeRepository->findOneBy(['code' => $promoCode]);
    if (!$promoCodeEntity) {
      throw new \Exception('promo_code_not_found');
    }
    if (!$promoCodeEntity->isActive()) {
      throw new \Exception('promo_code_inactive');
    }
    $now = new \DateTime();
    if ($promoCodeEntity->getStartsAt() && $promoCodeEntity->getStartsAt() > $now) {
      throw new \Exception('promo_code_not_started');
    }
    if ($promoCodeEntity->getExpiresAt() && $promoCodeEntity->getExpiresAt() < $now) {
      throw new \Exception('promo_code_expired');
    }
    if ($promoCodeEntity->getMaxClaims() !== null && $promoCodeEntity->getCurrentClaims() >= $promoCodeEntity->getMaxClaims()) {
      throw new \Exception('promo_code_limit_reached');
    }
    if ($promoCodeEntity->getMinSpend() !== null && $basket->getTotalAmount() < $promoCodeEntity->getMinSpend()) {
      throw new \Exception('promo_code_minimum_spend_not_reached');
    }
    if ($this->promoCodeUsageRepository->hasUserUsedPromoCode($basket->getUser(), $promoCodeEntity)) {
      throw new \Exception('promo_code_already_used');
    }
    $isApplicable = $this->termsApplicable($promoCodeEntity, $basket);

    return $isApplicable;
  }

  public function termsApplicable($promoCodeEntity, Basket $basket): bool
  {
    $isApplicable = false;

    // A general code: the admin chose no restriction, so terms is left unset. Treat that
    // the same as APPLY_ALL_USERS instead of falling through to the "not applicable" default.
    switch ($promoCodeEntity->getTerms() ?: PromoCode::APPLY_ALL_USERS) {
      case PromoCode::APPLY_ALL_USERS:
        $isApplicable = true;
        break;
      case PromoCode::APPLY_SPECIFIC_USERS:
        $isApplicable = $this->specificUsersApplicable($promoCodeEntity, $basket);
        break;
      case PromoCode::APPLY_FIRST_TIME_PURCHASE:
        $isApplicable = $this->firstTimePurchaseApplicable($basket);
        break;
      case PromoCode::APPLY_MINIMUM_ORDER_AMOUNT:
        $isApplicable = $this->minimumOrderAmountApplicable($promoCodeEntity, $basket);
        break;
      case PromoCode::APPLY_TARGET_QUANTITY:
        $isApplicable = $this->targetQuantityApplicable($promoCodeEntity, $basket);
        break;
      case PromoCode::APPLY_TARGET_CATEGORY:
        $isApplicable = $this->targetCategoryApplicable($promoCodeEntity, $basket);
        break;
      default:
        $isApplicable = false;
    }
    return $isApplicable;
  }

  public function amountAfterDiscount(string $promoCode, Basket $basket): float
  {
    $promoCodeEntity = $this->promoCodeRepository->findOneBy(['code' => $promoCode]);
    if (!$promoCodeEntity) {
      return $basket->getTotalAmount();
    }
    $discountedAmount = $this->discountedAmount($promoCode, $basket);
    $totalAmount = $basket->getTotalAmount();
    return $totalAmount - $discountedAmount;
  }

  public function discountedAmount(string $promoCode, Basket $basket): float
  {
    $promoCodeEntity = $this->promoCodeRepository->findOneBy(['code' => $promoCode]);
    if (!$promoCodeEntity) {
      return 0.0;
    }
    $discount = (float) $promoCodeEntity->getDiscount();
    // Deal lines take no promo code on top (same rule as checkout, OrderService::createPendingOrder).
    $totalAmount = $basket->getPromoEligibleAmount();
    if ($promoCodeEntity->getType() === PromoCode::TYPE_FIXED) {
      return min($discount, $totalAmount);
    }
    return $totalAmount * ($discount / 100);
  }

  /**
   * Discount amount for an explicit subtotal, instead of the basket's priceAtAdd total.
   * Lets callers that compute the subtotal from the current variant-aware unit prices
   * (e.g. the pending-order/checkout flow) apply the same fixed/percentage rules on that
   * figure, so the discount matches the prices actually charged.
   */
  public function discountedAmountForAmount(string $promoCode, float $amount): float
  {
    $promoCodeEntity = $this->promoCodeRepository->findOneBy(['code' => $promoCode]);
    if (!$promoCodeEntity) {
      return 0.0;
    }
    $discount = (float) $promoCodeEntity->getDiscount();
    if ($promoCodeEntity->getType() === PromoCode::TYPE_FIXED) {
      return min($discount, $amount);
    }
    return $amount * ($discount / 100);
  }

  public function specificUsersApplicable($promoCodeEntity, Basket $basket): bool
  {
    return $promoCodeEntity->getUser() === $basket->getUser();
  }

  public function firstTimePurchaseApplicable(Basket $basket): bool
  {
    $user = $basket->getUser();
    $previousOrders = $this->orderRepository->findBy(['customer' => $user]);
    return count($previousOrders) === 0;
  }

  public function minimumOrderAmountApplicable($promoCodeEntity, Basket $basket): bool
  {
    $minimumAmount = $promoCodeEntity->getTarget();
    return $basket->getTotalAmount() >= $minimumAmount;
  }

  public function targetQuantityApplicable($promoCodeEntity, Basket $basket): bool
  {
    $targetQuantity = (int) $promoCodeEntity->getTarget();
    $totalQuantity = 0;
    foreach ($basket->getBasketItems() as $basketItem) {
      $totalQuantity += $basketItem->getQuantity();
    }
    return $totalQuantity >= $targetQuantity;
  }

  public function targetCategoryApplicable($promoCodeEntity, Basket $basket): bool
  {
    $targetCategory = $promoCodeEntity->getTarget();
    foreach ($basket->getBasketItems() as $basketItem) {
      if ($basketItem->getProduct()->getCategory() === $targetCategory) {
        return true;
      }
    }
    return false;
  }

  public function createPromoCodeForWelcomeUser(User $user): PromoCode
  {
    $promoCode = new PromoCode();
    $promoCode->setCode('WELCOME-' . $user->getId());
    $promoCode->setDiscount('10');
    $promoCode->setTerms(PromoCode::APPLY_SPECIFIC_USERS);
    $promoCode->setTarget((string) $user->getId());
    $promoCode->setExpiresAt((new \DateTime())->modify('+1 month'));
    $promoCode->setUser($user);

    $this->entityManagerInterface->persist($promoCode);
    $this->entityManagerInterface->flush();

    return $promoCode;
  }

  /**
   * Ends a promo code for good: promo codes are never edited or deleted, only deactivated
   * with an expiry date in the past, so orders and refunds that used it keep its terms.
   */
  public function terminate(PromoCode $promoCode): PromoCode
  {
    $promoCode->setIsActive(false);

    $now = new \DateTime();
    if ($promoCode->getExpiresAt() === null || $promoCode->getExpiresAt() > $now) {
      $promoCode->setExpiresAt((clone $now)->modify('-1 day'));
    }

    $this->entityManagerInterface->flush();

    return $promoCode;
  }

  /**
   * Flips isActive to false on every promo code whose expiresAt has passed. Checkout already
   * refuses an expired code regardless of isActive (checkPromoCode), so this only keeps the
   * isActive flag and the admin list matching reality; meant to run from cron in the background.
   */
  public function deactivateExpired(): int
  {
    $expired = $this->promoCodeRepository->findExpiredActive();
    foreach ($expired as $promoCode) {
      $promoCode->setIsActive(false);
    }
    if ([] !== $expired) {
      $this->entityManagerInterface->flush();
    }

    return count($expired);
  }

  public function getOrderPromoCode(Order $order): ?PromoCode
  {
    $promoCode = $order->getPromoCode();
    $entity = $this->entityManagerInterface->getRepository(PromoCode::class)->findOneBy(['code' => $promoCode]);
    return $entity;
  }
}