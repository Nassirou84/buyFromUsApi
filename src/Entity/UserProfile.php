<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserProfileRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Per-user marketing/engagement notification preferences — one row per User, created with every
 * default at true on registration (UserService::createUser). Each boolean gates an email template
 * in templates/email/ that is not transactional or security-critical (those always send regardless
 * of this entity): cart/wishlist/promo reminders, personalized recommendations, review requests,
 * inactivity win-back and deal alerts.
 */
#[ORM\Entity(repositoryClass: UserProfileRepository::class)]
class UserProfile
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    /** @phpstan-ignore-next-line */
    private ?int $id = null;

    #[ORM\OneToOne(inversedBy: 'userProfile', cascade: ['persist', 'remove'])]
    #[ORM\JoinColumn(nullable: false, unique: true)]
    private ?User $user = null;

    /** templates/email/cart_reminder.html.twig — items left in the basket. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $cartReminder = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $cartReminderLastSentAt = null;

    /** templates/email/cart_price_drop.html.twig — a basket item's price dropped. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $cartPriceDrop = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $cartPriceDropLastSentAt = null;

    /** templates/email/wishlist_reminder.html.twig — wishlist items still available. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $wishlistReminder = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $wishlistReminderLastSentAt = null;

    /** templates/email/promo_code_expiring.html.twig — a saved promo code is about to expire. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $promoCodeExpiring = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $promoCodeExpiringLastSentAt = null;

    /** templates/email/promo_code_offer.html.twig — a new promo code offer. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $promoCodeOffer = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $promoCodeOfferLastSentAt = null;

    /** templates/email/personalized_recommendations.html.twig — picks based on browsing/purchase history. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $personalizedRecommendations = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $personalizedRecommendationsLastSentAt = null;

    /** templates/email/review_request.html.twig — asked to review a delivered product. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $reviewRequest = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $reviewRequestLastSentAt = null;

    /** templates/email/inactivity_reminder.html.twig — "we miss you" win-back after a dormant account. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $inactivityReminder = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $inactivityReminderLastSentAt = null;

    /** templates/email/deal_started.html.twig — a flash deal/campaign just went live. */
    #[ORM\Column]
    #[Groups(['user:read', 'user:login:read', 'user:edit'])]
    private bool $dealStarted = true;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $dealStartedLastSentAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function isCartReminder(): bool
    {
        return $this->cartReminder;
    }

    public function setCartReminder(bool $cartReminder): static
    {
        $this->cartReminder = $cartReminder;

        return $this;
    }

    public function getCartReminderLastSentAt(): ?DateTimeImmutable
    {
        return $this->cartReminderLastSentAt;
    }

    public function setCartReminderLastSentAt(?DateTimeImmutable $cartReminderLastSentAt): static
    {
        $this->cartReminderLastSentAt = $cartReminderLastSentAt;

        return $this;
    }

    public function isCartPriceDrop(): bool
    {
        return $this->cartPriceDrop;
    }

    public function setCartPriceDrop(bool $cartPriceDrop): static
    {
        $this->cartPriceDrop = $cartPriceDrop;

        return $this;
    }

    public function getCartPriceDropLastSentAt(): ?DateTimeImmutable
    {
        return $this->cartPriceDropLastSentAt;
    }

    public function setCartPriceDropLastSentAt(?DateTimeImmutable $cartPriceDropLastSentAt): static
    {
        $this->cartPriceDropLastSentAt = $cartPriceDropLastSentAt;

        return $this;
    }

    public function isWishlistReminder(): bool
    {
        return $this->wishlistReminder;
    }

    public function setWishlistReminder(bool $wishlistReminder): static
    {
        $this->wishlistReminder = $wishlistReminder;

        return $this;
    }

    public function getWishlistReminderLastSentAt(): ?DateTimeImmutable
    {
        return $this->wishlistReminderLastSentAt;
    }

    public function setWishlistReminderLastSentAt(?DateTimeImmutable $wishlistReminderLastSentAt): static
    {
        $this->wishlistReminderLastSentAt = $wishlistReminderLastSentAt;

        return $this;
    }

    public function isPromoCodeExpiring(): bool
    {
        return $this->promoCodeExpiring;
    }

    public function setPromoCodeExpiring(bool $promoCodeExpiring): static
    {
        $this->promoCodeExpiring = $promoCodeExpiring;

        return $this;
    }

    public function getPromoCodeExpiringLastSentAt(): ?DateTimeImmutable
    {
        return $this->promoCodeExpiringLastSentAt;
    }

    public function setPromoCodeExpiringLastSentAt(?DateTimeImmutable $promoCodeExpiringLastSentAt): static
    {
        $this->promoCodeExpiringLastSentAt = $promoCodeExpiringLastSentAt;

        return $this;
    }

    public function isPromoCodeOffer(): bool
    {
        return $this->promoCodeOffer;
    }

    public function setPromoCodeOffer(bool $promoCodeOffer): static
    {
        $this->promoCodeOffer = $promoCodeOffer;

        return $this;
    }

    public function getPromoCodeOfferLastSentAt(): ?DateTimeImmutable
    {
        return $this->promoCodeOfferLastSentAt;
    }

    public function setPromoCodeOfferLastSentAt(?DateTimeImmutable $promoCodeOfferLastSentAt): static
    {
        $this->promoCodeOfferLastSentAt = $promoCodeOfferLastSentAt;

        return $this;
    }

    public function isPersonalizedRecommendations(): bool
    {
        return $this->personalizedRecommendations;
    }

    public function setPersonalizedRecommendations(bool $personalizedRecommendations): static
    {
        $this->personalizedRecommendations = $personalizedRecommendations;

        return $this;
    }

    public function getPersonalizedRecommendationsLastSentAt(): ?DateTimeImmutable
    {
        return $this->personalizedRecommendationsLastSentAt;
    }

    public function setPersonalizedRecommendationsLastSentAt(?DateTimeImmutable $personalizedRecommendationsLastSentAt): static
    {
        $this->personalizedRecommendationsLastSentAt = $personalizedRecommendationsLastSentAt;

        return $this;
    }

    public function isReviewRequest(): bool
    {
        return $this->reviewRequest;
    }

    public function setReviewRequest(bool $reviewRequest): static
    {
        $this->reviewRequest = $reviewRequest;

        return $this;
    }

    public function getReviewRequestLastSentAt(): ?DateTimeImmutable
    {
        return $this->reviewRequestLastSentAt;
    }

    public function setReviewRequestLastSentAt(?DateTimeImmutable $reviewRequestLastSentAt): static
    {
        $this->reviewRequestLastSentAt = $reviewRequestLastSentAt;

        return $this;
    }

    public function isInactivityReminder(): bool
    {
        return $this->inactivityReminder;
    }

    public function setInactivityReminder(bool $inactivityReminder): static
    {
        $this->inactivityReminder = $inactivityReminder;

        return $this;
    }

    public function getInactivityReminderLastSentAt(): ?DateTimeImmutable
    {
        return $this->inactivityReminderLastSentAt;
    }

    public function setInactivityReminderLastSentAt(?DateTimeImmutable $inactivityReminderLastSentAt): static
    {
        $this->inactivityReminderLastSentAt = $inactivityReminderLastSentAt;

        return $this;
    }

    public function isDealStarted(): bool
    {
        return $this->dealStarted;
    }

    public function setDealStarted(bool $dealStarted): static
    {
        $this->dealStarted = $dealStarted;

        return $this;
    }

    public function getDealStartedLastSentAt(): ?DateTimeImmutable
    {
        return $this->dealStartedLastSentAt;
    }

    public function setDealStartedLastSentAt(?DateTimeImmutable $dealStartedLastSentAt): static
    {
        $this->dealStartedLastSentAt = $dealStartedLastSentAt;

        return $this;
    }
}
