<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\UserProfile;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

use function sprintf;

/**
 * Per-type send cooldowns for marketing emails. Each type's last-sent timestamp lives on UserProfile.
 */
final class MarketingEmailService
{
    public const TYPE_CART_REMINDER = 'cartReminder';
    public const TYPE_CART_PRICE_DROP = 'cartPriceDrop';
    public const TYPE_WISHLIST_REMINDER = 'wishlistReminder';
    public const TYPE_PROMO_CODE_EXPIRING = 'promoCodeExpiring';
    public const TYPE_PROMO_CODE_OFFER = 'promoCodeOffer';
    public const TYPE_PERSONALIZED_RECOMMENDATIONS = 'personalizedRecommendations';
    public const TYPE_REVIEW_REQUEST = 'reviewRequest';
    public const TYPE_INACTIVITY_REMINDER = 'inactivityReminder';
    public const TYPE_DEAL_STARTED = 'dealStarted';

    private const COOLDOWN_DAYS = [
        self::TYPE_CART_REMINDER => 3,
        self::TYPE_CART_PRICE_DROP => 3,
        self::TYPE_WISHLIST_REMINDER => 7,
        self::TYPE_PROMO_CODE_EXPIRING => 3,
        self::TYPE_PROMO_CODE_OFFER => 3,
        self::TYPE_PERSONALIZED_RECOMMENDATIONS => 14,
        self::TYPE_REVIEW_REQUEST => 7,
        self::TYPE_INACTIVITY_REMINDER => 30,
        self::TYPE_DEAL_STARTED => 1,
    ];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * True when no email of this type was sent yet, or its cooldown has elapsed.
     */
    public function canSend(UserProfile $profile, string $type): bool
    {
        $lastSentAt = match ($type) {
            self::TYPE_CART_REMINDER => $profile->getCartReminderLastSentAt(),
            self::TYPE_CART_PRICE_DROP => $profile->getCartPriceDropLastSentAt(),
            self::TYPE_WISHLIST_REMINDER => $profile->getWishlistReminderLastSentAt(),
            self::TYPE_PROMO_CODE_EXPIRING => $profile->getPromoCodeExpiringLastSentAt(),
            self::TYPE_PROMO_CODE_OFFER => $profile->getPromoCodeOfferLastSentAt(),
            self::TYPE_PERSONALIZED_RECOMMENDATIONS => $profile->getPersonalizedRecommendationsLastSentAt(),
            self::TYPE_REVIEW_REQUEST => $profile->getReviewRequestLastSentAt(),
            self::TYPE_INACTIVITY_REMINDER => $profile->getInactivityReminderLastSentAt(),
            self::TYPE_DEAL_STARTED => $profile->getDealStartedLastSentAt(),
            default => throw new InvalidArgumentException(sprintf('Unknown marketing email type "%s".', $type)),
        };

        if (null === $lastSentAt) {
            return true;
        }

        return $lastSentAt <= new DateTimeImmutable('-' . self::COOLDOWN_DAYS[$type] . ' days');
    }

    /**
     * Stamps the type's last-sent time with now and saves it.
     */
    public function markSent(UserProfile $profile, string $type): void
    {
        $now = new DateTimeImmutable();

        match ($type) {
            self::TYPE_CART_REMINDER => $profile->setCartReminderLastSentAt($now),
            self::TYPE_CART_PRICE_DROP => $profile->setCartPriceDropLastSentAt($now),
            self::TYPE_WISHLIST_REMINDER => $profile->setWishlistReminderLastSentAt($now),
            self::TYPE_PROMO_CODE_EXPIRING => $profile->setPromoCodeExpiringLastSentAt($now),
            self::TYPE_PROMO_CODE_OFFER => $profile->setPromoCodeOfferLastSentAt($now),
            self::TYPE_PERSONALIZED_RECOMMENDATIONS => $profile->setPersonalizedRecommendationsLastSentAt($now),
            self::TYPE_REVIEW_REQUEST => $profile->setReviewRequestLastSentAt($now),
            self::TYPE_INACTIVITY_REMINDER => $profile->setInactivityReminderLastSentAt($now),
            self::TYPE_DEAL_STARTED => $profile->setDealStartedLastSentAt($now),
            default => throw new InvalidArgumentException(sprintf('Unknown marketing email type "%s".', $type)),
        };

        $this->em->flush();
    }
}
