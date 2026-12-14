# Marketing Email Triggers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fire the 9 already-templated marketing emails (`cartReminder`, `cartPriceDrop`, `wishlistReminder`, `promoCodeExpiring`, `promoCodeOffer`, `personalizedRecommendations`, `reviewRequest`, `inactivityReminder`, `dealStarted`) from cron, each gated by its `UserProfile` opt-in flag and a new per-type last-sent cooldown.

**Architecture:** One console command per type does the DB query + cooldown check, then dispatches one Messenger message per eligible recipient onto `async_priority_low`; a handler extending the existing `MessageHandlerParentClass` renders the template and sends through `BrevoEmailService`, exactly like every other transactional email in the app.

**Tech Stack:** Symfony 8.1, Doctrine ORM, Symfony Messenger (Redis streams in prod, `in-memory://` in tests per `phpunit.dist.xml`), Brevo via `BrevoEmailService`, PHPUnit `KernelTestCase` + `SchemaTool` (sqlite test DB).

**Spec:** `docs/superpowers/specs/2026-12-12-marketing-emails-design.md`

## Global Constraints

- Never send a type the recipient's `UserProfile` boolean has off.
- Never send a type twice inside its cooldown: cartReminder 3d, cartPriceDrop 3d, wishlistReminder 7d, promoCodeExpiring 3d, promoCodeOffer 3d, personalizedRecommendations 14d, reviewRequest 7d, inactivityReminder 30d, dealStarted 1d.
- No promo-code creation anywhere in this work — `promoCodeExpiring`/`promoCodeOffer`/`inactivityReminder`'s discount code only ever comes from an existing personal (`PromoCode.user !== null`) code; general/shared codes are out of scope (handled elsewhere already).
- Messages carry only scalars/arrays (no Doctrine entities), matching `OrderShippedMessage`'s convention — the command precomputes everything the template needs.
- New messages route to `async_priority_low` in `config/packages/messenger.yaml`.
- `UserProfile`'s 9 new `*LastSentAt` columns carry no `#[Groups]` — internal bookkeeping only.
- Schema change is additive (nullable columns only); ships via `doctrine:schema:update --force` on deploy, same as any other entity change — call this out, no drop/rename involved.

## Review Focus

- **Guest/anonymous baskets:** `Basket.user` is nullable. `cart-reminder` and `cart-price-drop` must skip baskets with no `user` (no `UserProfile` to check or cooldown to stamp) rather than erroring. Task 3/4 tests cover a guest basket alongside a real one.
- **User with no `UserProfile` row:** every registered user is supposed to get one at creation, but a stale/pre-existing account without one must not crash a command — skip it. Covered in Task 3's test.
- **Opted-out user who otherwise matches the condition:** must receive nothing. Covered in every per-type task's test.
- **Second run inside the cooldown window:** must not re-dispatch or re-stamp. Covered in every per-type task's test.
- **`personalized-recommendations` with nothing to recommend** (no order/wishlist history, or `ProductSearchService::similar()` throws because Elasticsearch is unavailable): must skip that user silently, not fail the whole batch. Covered in Task 9's test.

---

## File Structure

- Modify `src/Entity/UserProfile.php` — 9 new nullable `?DateTimeImmutable` columns + getters/setters.
- Create `src/Service/MarketingEmailService.php` — type constants, cooldown map, `canSend()`/`markSent()`.
- Per type (9×): one `src/Message/*Message.php`, one `src/MessageHandler/*MessageHandler.php`, one `src/Command/*Command.php`, plus the repository method(s) it needs.
- Modify `config/packages/messenger.yaml` — 9 new routing lines to `async_priority_low`.
- Modify `AGENTS.md` — add the 9 commands to the commands table with suggested cron cadence.

---

### Task 1: `UserProfile` cooldown columns

**Files:**
- Modify: `src/Entity/UserProfile.php`
- Test: `tests/Entity/UserProfileTest.php` (new)

**Interfaces:**
- Produces: `UserProfile::get{Type}LastSentAt(): ?DateTimeImmutable` / `set{Type}LastSentAt(?DateTimeImmutable): static` for each of the 9 types (`CartReminder`, `CartPriceDrop`, `WishlistReminder`, `PromoCodeExpiring`, `PromoCodeOffer`, `PersonalizedRecommendations`, `ReviewRequest`, `InactivityReminder`, `DealStarted`).

- [ ] **Step 1: Write the failing test**

```php
// tests/Entity/UserProfileTest.php
public function testLastSentAtDefaultsToNullAndRoundTripsThroughTheSetter(): void
{
    $profile = new UserProfile();
    self::assertNull($profile->getCartReminderLastSentAt());
    $now = new DateTimeImmutable('2026-01-01 10:00:00');
    $profile->setCartReminderLastSentAt($now);
    self::assertSame($now, $profile->getCartReminderLastSentAt());
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/Entity/UserProfileTest.php`
Expected: FAIL with "Call to undefined method ... getCartReminderLastSentAt()"

- [ ] **Step 3: Add the 9 columns to `UserProfile`**

For each of the 9 type names above, add `#[ORM\Column(nullable: true)] private ?DateTimeImmutable ${type}LastSentAt = null;` plus its getter/setter pair, following the file's existing style (see `isCartReminder()`/`setCartReminder()` for placement next to the matching boolean). No `#[Groups]` attribute.

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/Entity/UserProfileTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add src/Entity/UserProfile.php tests/Entity/UserProfileTest.php
git commit -m "feat: add per-type last-sent cooldown columns to UserProfile"
```

---

### Task 2: `MarketingEmailService`

**Files:**
- Create: `src/Service/MarketingEmailService.php`
- Test: `tests/Service/MarketingEmailServiceTest.php`

**Interfaces:**
- Consumes: `UserProfile` getters/setters from Task 1.
- Produces: `MarketingEmailService::TYPE_CART_REMINDER` … `TYPE_DEAL_STARTED` (string constants, values matching the camelCase type names used throughout, e.g. `'cartReminder'`); `canSend(UserProfile $profile, string $type): bool`; `markSent(UserProfile $profile, string $type): void`.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Service/MarketingEmailServiceTest.php
public function testCanSendWhenNeverSent(): void
{
    $service = new MarketingEmailService($this->em);
    self::assertTrue($service->canSend(new UserProfile(), MarketingEmailService::TYPE_CART_REMINDER));
}

public function testCannotSendInsideCooldownThenCanAfterItPasses(): void
{
    $profile = new UserProfile();
    $service = new MarketingEmailService($this->em);
    $profile->setCartReminderLastSentAt(new DateTimeImmutable('-1 day'));
    self::assertFalse($service->canSend($profile, MarketingEmailService::TYPE_CART_REMINDER)); // 3d cooldown
    $profile->setCartReminderLastSentAt(new DateTimeImmutable('-4 days'));
    self::assertTrue($service->canSend($profile, MarketingEmailService::TYPE_CART_REMINDER));
}

public function testMarkSentStampsNow(): void
{
    // persist a User+UserProfile via $this->em, call markSent(), reload, assert the
    // right column is close to now() and the other 8 stay null.
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/Service/MarketingEmailServiceTest.php`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `MarketingEmailService`**

```php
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

    public function __construct(private EntityManagerInterface $em) {}

    public function canSend(UserProfile $profile, string $type): bool { /* match($type) over getters, compare to now()-COOLDOWN_DAYS[$type] */ }

    public function markSent(UserProfile $profile, string $type): void { /* match($type) over setters, set to new DateTimeImmutable(), flush */ }
}
```

Write `canSend`/`markSent` bodies as a `match ($type)` over the 9 getters/setters from Task 1 (explicit, not dynamic method names — keeps PHPStan level 5 clean). `canSend` returns `true` when the getter is `null`, else `$lastSentAt <= new DateTimeImmutable('-' . self::COOLDOWN_DAYS[$type] . ' days')`.

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/Service/MarketingEmailServiceTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add src/Service/MarketingEmailService.php tests/Service/MarketingEmailServiceTest.php
git commit -m "feat: add MarketingEmailService for per-type send cooldowns"
```

---

### Task 3: Cart reminder

**Files:**
- Modify: `src/Repository/BasketItemRepository.php`
- Create: `src/Message/CartReminderMessage.php`
- Create: `src/MessageHandler/CartReminderMessageHandler.php`
- Create: `src/Command/CartReminderCommand.php`
- Modify: `config/packages/messenger.yaml`
- Test: `tests/Repository/BasketItemRepositoryTest.php` (new), `tests/Command/CartReminderCommandTest.php` (new)

**Interfaces:**
- Consumes: `MarketingEmailService::TYPE_CART_REMINDER`, `canSend()`, `markSent()` (Task 2).
- Produces: `BasketItemRepository::findAbandonedSince(DateTimeInterface $before): list<BasketItem>` — items with `createdAt <= $before`, whose basket has a non-null `user`, and for which that user placed no `Order` with `createdAt > $item->getCreatedAt()`. Used by Task 4 as the base for the price-drop query's "has a real owner" filter pattern.

- [ ] **Step 1: Write the failing repository test**

```php
// tests/Repository/BasketItemRepositoryTest.php
public function testFindAbandonedSinceExcludesGuestCartsAndConvertedOnes(): void
{
    // Build: $owned (user U1, createdAt -2d) -> included
    //        $recent (user U2, createdAt -1h) -> excluded (too recent)
    //        $guest (basket.user = null, createdAt -2d) -> excluded
    //        $converted (user U3, createdAt -2d, U3 has an Order created -1d, i.e. after) -> excluded
    self::assertSame(['owned'], array_map(fn ($i) => $i->getProduct()->getUid(), $repo->findAbandonedSince(new DateTimeImmutable('-24 hours'))));
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/Repository/BasketItemRepositoryTest.php`
Expected: FAIL — method not found.

- [ ] **Step 3: Implement `findAbandonedSince`**

```php
public function findAbandonedSince(DateTimeInterface $before): array
{
    $qb = $this->createQueryBuilder('bi')->join('bi.basket', 'b');
    return $qb
        ->andWhere('bi.createdAt <= :before')
        ->andWhere('b.user IS NOT NULL')
        ->andWhere($qb->expr()->not($qb->expr()->exists(
            'SELECT 1 FROM App\Entity\Order o WHERE o.customer = b.user AND o.createdAt > bi.createdAt'
        )))
        ->setParameter('before', $before)
        ->getQuery()
        ->getResult();
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/Repository/BasketItemRepositoryTest.php`
Expected: PASS

- [ ] **Step 5: Create `CartReminderMessage`**

```php
final class CartReminderMessage
{
    /** @param list<array{title:string,image:?string,price:float,quantity:int,variant:?string}> $items */
    public function __construct(
        public readonly string $email,
        public readonly string $fullName,
        public readonly array $items,
        public readonly float $subtotal,
    ) {}
}
```

- [ ] **Step 6: Create `CartReminderMessageHandler`**

Extend `MessageHandlerParentClass` exactly like `SendOrderShippedMessageHandler` (same constructor, calling `parent::__construct(...)` with all 17 params — copy that file's constructor verbatim). In `__invoke(CartReminderMessage $message)`, build `$params` mapping to `templates/email/cart_reminder.html.twig`'s contract: `FULL_NAME`, `STORE_NAME` (`$this->websiteName`), `ITEMS` (map each item array to `['TITLE'=>...,'IMAGE'=>...,'PRICE'=>...,'QUANTITY'=>...,'VARIANT'=>...]`), `ITEMS_COUNT` (`count($message->items)`), `SUBTOTAL`, `CURRENCY` (`$this->currency`), `CART_URL` (`$this->frontendURL . '/cart'`), `STORE_TAGLINE`, `COMPANY_ADDRESS`, `PRIVACY_URL`, `TERMS_URL`, `CONTACT_URL`, `social_instagram`/`social_facebook`/`social_twitter`/`social_tiktok` (all from `$this->*`, same pattern as `SendOrderShippedMessageHandler`). Call `$this->brevoMailer->sendLocalTemplateEmail($message->email, 'Vous avez oublié quelque chose dans votre panier', 'email/cart_reminder.html.twig', ['params' => $params]);`

- [ ] **Step 7: Add the messenger routing section and this type's line**

In `config/packages/messenger.yaml`, under the existing `routing:` key, add a comment
`# Marketing emails (see docs/superpowers/specs/2026-12-12-marketing-emails-design.md)` as a
landing spot — each later task appends its own line directly under it — then add
`'App\Message\CartReminderMessage': async_priority_low`.

- [ ] **Step 8: Create `CartReminderCommand`**

```php
#[AsCommand(name: 'app:marketing:cart-reminder', description: 'Email users with an abandoned basket')]
final class CartReminderCommand extends Command
{
    public function __construct(
        private readonly BasketItemRepository $basketItemRepository,
        private readonly MarketingEmailService $marketingEmailService,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
    ) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // group findAbandonedSince(now - 24h) by $item->getBasket()->getUser()
        // for each user: skip if no UserProfile, skip if !isCartReminder(), skip if !canSend(profile, TYPE_CART_REMINDER)
        // else dispatch CartReminderMessage(...), markSent(profile, TYPE_CART_REMINDER), count++
        // io->success("$count cart reminder(s) queued.")
    }
}
```

Write the body: group the repository's flat `list<BasketItem>` by `$item->getBasket()->getUser()->getId()` (keep the `User` object from the first item per group), build the `items`/`subtotal` arrays from the group, and skip per the three guards above.

- [ ] **Step 9: Write the failing command test**

```php
// tests/Command/CartReminderCommandTest.php
public function testQueuesOneEmailPerAbandonedCartAndRespectsOptOutAndCooldown(): void
{
    // user A: abandoned item -24h ago, cartReminder=true -> queued, lastSentAt stamped
    // user B: same, but userProfile->setCartReminder(false) -> not queued
    // user C: same, but already has cartReminderLastSentAt = -1 day -> not queued (3d cooldown)
    // a 4th user with no UserProfile row at all -> not queued, no error
    $tester->execute([]);
    $transport = static::getContainer()->get('messenger.transport.async_priority_low');
    self::assertCount(1, $transport->getSent());
}
```

- [ ] **Step 10: Run test to verify it fails, then implement until it passes**

Run: `vendor/bin/phpunit tests/Command/CartReminderCommandTest.php`

- [ ] **Step 11: Commit**

```bash
git add src/Repository/BasketItemRepository.php src/Message/CartReminderMessage.php src/MessageHandler/CartReminderMessageHandler.php src/Command/CartReminderCommand.php config/packages/messenger.yaml tests/Repository/BasketItemRepositoryTest.php tests/Command/CartReminderCommandTest.php
git commit -m "feat: send cart reminder emails via app:marketing:cart-reminder"
```

---

### Task 4: Cart price drop

Same shape as Task 3 (repository method → message → handler → command → routing line → test), applied to `templates/email/cart_price_drop.html.twig`.

**Files:** modify `src/Repository/BasketItemRepository.php`; create `src/Message/CartPriceDropMessage.php`, `src/MessageHandler/CartPriceDropMessageHandler.php`, `src/Command/CartPriceDropCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/CartPriceDropCommandTest.php`.

- **Repository:** `findWithUnnotifiedPriceDrop(): list<BasketItem>` — `join('bi.basket','b')`, `join('bi.product','p')`, `andWhere('b.user IS NOT NULL')`, `andWhere('p.latestPrice IS NOT NULL AND p.latestPrice < bi.priceAtAdd')`, `andWhere('bi.priceDropNotifiedAt <= bi.createdAt')` (never bumped past its construction-time stamp — robust to the microsecond gap between the two `new DateTime()` calls in `BasketItem::__construct()`; do **not** use strict `=`). My call, matches variant-free pricing only (ignores per-variant price overrides — out of scope here).
- **Message fields:** `email`, `fullName`, `items: list<array{title,image,oldPrice,newPrice,discountPercent,variant}>`, `maxDiscountPercent: int`.
- **Handler → template params:** `FULL_NAME`, `ITEMS` (`OLD_PRICE`/`NEW_PRICE`/`DISCOUNT_PERCENT`/`TITLE`/`IMAGE`/`VARIANT`), `ITEMS_COUNT`, `MAX_DISCOUNT_PERCENT`, `CART_URL`, `CURRENCY`, plus the same footer block as Task 3.
- **Command:** group by user exactly like Task 3; guard on `UserProfile::isCartPriceDrop()` and `canSend(..., TYPE_CART_PRICE_DROP)`; after building the message, **for every `BasketItem` included**, call `$item->setPriceDropNotifiedAt(new DateTime())` (note: `BasketItem::setPriceDropNotifiedAt()` takes `?DateTime`, not `?DateTimeImmutable` — match its existing fields) (per-item dedup) in addition to `markSent()` (per-user cooldown) — both stamps happen together, per the spec's "Design" table row for this type.
- **Test:** mirrors Task 3's four cases (normal, opted-out, cooldown, no-profile) plus one proving a `BasketItem` already past its own `priceDropNotifiedAt` (simulate a prior send by setting it after `createdAt`) is excluded even when the per-user cooldown has lapsed.

- [ ] Steps 1–10: same TDD cycle as Task 3 (failing repo test → implement → failing command test → implement → commit). Commit message: `feat: send cart price-drop emails via app:marketing:cart-price-drop`.

---

### Task 5: Wishlist reminder

**Files:** modify `src/Repository/WishlistRepository.php`; create `src/Message/WishlistReminderMessage.php`, `src/MessageHandler/WishlistReminderMessageHandler.php`, `src/Command/WishlistReminderCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/WishlistReminderCommandTest.php`.

- **Repository:** `findStaleSince(DateTimeInterface $before): list<Wishlist>` — `w.createdAt <= :before AND w.product.isAvailable = true` (join product).
- **Message fields:** `email`, `fullName`, `items: list<array{title,image,price,variant}>`.
- **Handler → params:** `FULL_NAME`, `ITEMS`, `ITEMS_COUNT`, `WISHLIST_URL` (`$this->frontendURL . '/wishlist'`), `CURRENCY`, footer block.
- **Command:** group `Wishlist` rows by `getUser()`; guard `isWishlistReminder()` + `canSend(..., TYPE_WISHLIST_REMINDER)`; cutoff `now() - 7 days`.
- **Test:** same four cases as Task 3.

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send wishlist reminder emails via app:marketing:wishlist-reminder`.

---

### Task 6: Promo code expiring

**Files:** modify `src/Repository/PromoCodeRepository.php`; create `src/Message/PromoCodeExpiringMessage.php`, `src/MessageHandler/PromoCodeExpiringMessageHandler.php`, `src/Command/PromoCodeExpiringCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/PromoCodeExpiringCommandTest.php`.

**Interfaces:**
- Consumes: `PromoCodeUsageRepository::hasUserUsedPromoCode($user, $promoCode): bool` (existing).
- Produces: `PromoCodeRepository::findPersonalExpiringSoon(DateTimeInterface $now, DateTimeInterface $before): list<PromoCode>` — `p.user IS NOT NULL AND p.isActive = true AND p.expiresAt IS NOT NULL AND p.expiresAt > :now AND p.expiresAt <= :before AND SIZE(p.usages) = 0`.

- **Message fields:** `email`, `fullName`, `code`, `discountPercent`, `expiresAt` (string, pre-formatted).
- **Handler → params:** `FULL_NAME`, `CODE`, `DISCOUNT_PERCENT`, `EXPIRES_AT`, `SHOP_URL` (`$this->frontendURL`), footer block (no `ITEMS`/`CURRENCY` — this template has neither).
- **Command:** one `PromoCode` per user already (`user` is a to-one relation); window is `now()` to `now() + 3 days`; guard `isPromoCodeExpiring()` + `canSend(..., TYPE_PROMO_CODE_EXPIRING)`.
- **Test:** four cases as Task 3, substituting "has a personal code expiring in 2 days" for the condition, plus one proving a code with an existing `PromoCodeUsage` is excluded.

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send promo code expiring emails via app:marketing:promo-code-expiring`.

---

### Task 7: Promo code offer

**Files:** modify `src/Repository/PromoCodeRepository.php`; create `src/Message/PromoCodeOfferMessage.php`, `src/MessageHandler/PromoCodeOfferMessageHandler.php`, `src/Command/PromoCodeOfferCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/PromoCodeOfferCommandTest.php`.

- **Repository:** `findPersonalRecentlyCreated(DateTimeInterface $since): list<PromoCode>` — `p.user IS NOT NULL AND p.createdAt >= :since AND SIZE(p.usages) = 0`.
- **Message fields:** `email`, `fullName`, `code`, `discountPercent`, `expiresAt` (nullable string), `minOrderAmount` (nullable float), `currency`.
- **Handler → params:** `FULL_NAME`, `CODE`, `DISCOUNT_PERCENT`, `EXPIRES_AT`, `MIN_ORDER_AMOUNT` (template guards `{% if params.MIN_ORDER_AMOUNT %}`, so pass `null` when the code has no `minSpend`), `CURRENCY`, `SHOP_URL`, footer block.
- **Command:** window `now() - 24 hours` to `now()`; guard `isPromoCodeOffer()` + `canSend(..., TYPE_PROMO_CODE_OFFER)`.
- **Test:** four cases as Task 3.

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send promo code offer emails via app:marketing:promo-code-offer`.

---

### Task 8: Review request

**Files:** modify `src/Repository/OrderRepository.php`, `src/Repository/RatingRepository.php`; create `src/Message/ReviewRequestMessage.php`, `src/MessageHandler/ReviewRequestMessageHandler.php`, `src/Command/ReviewRequestCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/ReviewRequestCommandTest.php`.

**Interfaces:**
- Produces: `OrderRepository::findDeliveredBefore(DateTimeInterface $before): list<Order>` — `o.deliveredAt IS NOT NULL AND o.deliveredAt <= :before`.
- Produces: `RatingRepository::isRatedByCustomer(Order $order, Product $product, User $ratedBy): bool` — exists-style query on `currentOrder`, `product`, `ratedBy`.

- **Message fields:** `email`, `fullName`, `orderRef`, `items: list<array{title,image,reviewUrl}>`.
- **Handler → params:** `FULL_NAME`, `ORDER_REF`, `ITEMS` (`TITLE`/`IMAGE`/`REVIEW_URL`, url = `$this->frontendURL . '/user/orders/' . $orderRef . '/review?product=' . $productId`), footer block.
- **Command:** for each `Order` from `findDeliveredBefore(now() - 5 days)`, group by `o->getCustomer()`; **one order per user per run** — if a user has more than one qualifying order, take the oldest `deliveredAt` only (my call, documented: the per-user cooldown means only one review-request email fits per window regardless, and the template's single `ORDER_REF` only fits one order per email); for that order, build `items` from its `OrderItem`s whose `product` has `!isRatedByCustomer($order, $product, $customer)`; skip the order entirely if that list is empty; guard `isReviewRequest()` + `canSend(..., TYPE_REVIEW_REQUEST)`.
- **Test:** four cases as Task 3, plus one order whose single item is already rated (excluded) and one user with two qualifying orders (only the older one's items appear).

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send review request emails via app:marketing:review-request`.

---

### Task 9: Personalized recommendations

**Files:** modify `src/Repository/UserRepository.php`, `src/Repository/OrderRepository.php`, `src/Repository/WishlistRepository.php`; create `src/Message/PersonalizedRecommendationsMessage.php`, `src/MessageHandler/PersonalizedRecommendationsMessageHandler.php`, `src/Command/PersonalizedRecommendationsCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/PersonalizedRecommendationsCommandTest.php`.

**Interfaces:**
- Consumes: `ProductSearchService::similar(int $productId, array $keywords, int $page = 1, int $itemsPerPage = ...): array{totalItems:int, member:list<array>}` (existing; throws/returns empty when Elasticsearch is down — catch and skip, do not fail the batch).
- Produces: `UserRepository::findActiveSince(DateTimeInterface $after): list<User>` — `(u.lastLoginAt IS NOT NULL AND u.lastLoginAt > :after)`.
- Produces: `OrderRepository::findMostRecentItem(User $user): ?OrderItem` — join `currentOrder`, `currentOrder.customer = :user`, order by `currentOrder.createdAt` DESC, limit 1.
- Produces: `WishlistRepository::findMostRecent(User $user): ?Wishlist` — `w.user = :user` order by `createdAt` DESC, limit 1.

- **Message fields:** `email`, `fullName`, `items: list<array{title,image,price,variant}>`.
- **Handler → params:** `FULL_NAME`, `ITEMS`, `RECOMMENDATIONS_URL` (`$this->frontendURL . '/products'`), `CURRENCY`, footer block.
- **Command:** for each user from `findActiveSince(now() - 30 days)`: guard `isPersonalizedRecommendations()` + `canSend(..., TYPE_PERSONALIZED_RECOMMENDATIONS)`; pick the seed product as whichever of `findMostRecentItem()->getProduct()` / `findMostRecent()->getProduct()` has the newer timestamp (compare the `OrderItem`'s order `createdAt` vs the `Wishlist`'s `createdAt`); if neither exists, skip; call `$this->productSearchService->similar($seed->getId(), $seed->getKeywords() ?? [])` inside a `try/catch (\Throwable)` — on empty result or exception, skip this user (log at `debug`, don't throw); else take up to 4 of `member`, map to `items`, dispatch.
- **Test:** the four Task-3-style cases, plus: a user with only wishlist history (seed = wishlist product), a user with both (seed = the newer one), and a user where `similar()` returns no results (not queued, command still exits 0 and continues to the next user).

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send personalized recommendation emails via app:marketing:personalized-recommendations`.

---

### Task 10: Inactivity reminder

**Files:** modify `src/Repository/UserRepository.php`, `src/Repository/PromoCodeRepository.php`; create `src/Message/InactivityReminderMessage.php`, `src/MessageHandler/InactivityReminderMessageHandler.php`, `src/Command/InactivityReminderCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/InactivityReminderCommandTest.php`.

**Interfaces:**
- Produces: `UserRepository::findInactiveSince(DateTimeInterface $before): list<User>` — `(u.lastLoginAt IS NOT NULL AND u.lastLoginAt <= :before) OR (u.lastLoginAt IS NULL AND u.createdAt <= :before)`.
- Produces: `PromoCodeRepository::findUnusedPersonalFor(User $user, DateTimeInterface $now): ?PromoCode` — `p.user = :user AND p.isActive = true AND SIZE(p.usages) = 0 AND (p.expiresAt IS NULL OR p.expiresAt > :now)`, order by `expiresAt` ASC, `setMaxResults(1)`.

- **Message fields:** `email`, `fullName`, `daysInactive: int`, `discountCode: ?string`, `discountPercent: ?int`, `discountExpiresAt: ?string`.
- **Handler → params:** `FULL_NAME`, `DAYS_INACTIVE`, `DISCOUNT_CODE`/`DISCOUNT_PERCENT`/`DISCOUNT_EXPIRATION_DATE` (all `null` when the user has no personal code — template already guards `{% if params.DISCOUNT_CODE %}`), `WEBSITE_URL` (`$this->frontendURL`), `CURRENCY`, footer block. Confirmed in `templates/email/inactivity_reminder.html.twig:161`: its `ITEMS` loop is itself wrapped in `{% if params.ITEMS %}`, so omit the `ITEMS` key entirely — this command has no product list to show.
- **Command:** cutoff `now() - 30 days`; guard `isInactivityReminder()` + `canSend(..., TYPE_INACTIVITY_REMINDER)`; `daysInactive` = days since `lastLoginAt` (or `createdAt` if null); look up `findUnusedPersonalFor($user, now())`, pass its code/percent/expiry or all-`null` if none.
- **Test:** four cases as Task 3, plus one inactive user with an unused personal code (fields populated) and one without (fields null, email still sent).

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send inactivity reminder emails via app:marketing:inactivity-reminder`.

---

### Task 11: Deal started

**Files:** modify `src/Repository/BasketItemRepository.php`, `src/Repository/WishlistRepository.php`; create `src/Message/DealStartedMessage.php`, `src/MessageHandler/DealStartedMessageHandler.php`, `src/Command/DealStartedCommand.php`; modify `config/packages/messenger.yaml`; test `tests/Command/DealStartedCommandTest.php`.

**Interfaces:**
- Consumes: `DealCampaignRepository::findWithBoundaryBetween(DateTimeInterface $from, DateTimeInterface $to): list<DealCampaign>` (existing — also matches campaigns that just *ended*; filter to `getStartsAt() > $from && getStartsAt() <= $to` in the command).
- Produces: `BasketItemRepository::findUsersWithProductInBasket(Product $product): list<User>` — distinct `b.user` where `bi.product = :product AND b.user IS NOT NULL`.
- Produces: `WishlistRepository::findUsersWithProduct(Product $product): list<User>` — distinct `w.user` where `w.product = :product`.

- **Message fields:** `email`, `fullName`, `productTitle`, `productImage`, `oldPrice`, `newPrice`, `discountPercent`, `dealEndsAt` (`?string` — `DealCampaign::getEndsAt()` is nullable; command formats it as `$campaign->getEndsAt()?->format('d/m/Y') ?? null`), `dealUrl`, `sourceLabel` (`'wishlist'` or `'cart'`, for the template's `SOURCE_LABEL`).
- **Handler → params:** maps 1:1 to the message fields plus `CURRENCY`, footer block.
- **Command:** `findWithBoundaryBetween(now() - 15 minutes, now())`, filtered to just-started ones; for each `DealItem` in each such campaign, union the users from `findUsersWithProductInBasket()` and `findUsersWithProduct()` (wishlist), tagging each with which source matched first (basket wins if both); guard `isDealStarted()` + `canSend(..., TYPE_DEAL_STARTED)`; if a user matches more than one `DealItem` in the same run, send one email per matching product (the template is single-product, no loop) — do not collapse them.
- **Test:** four cases as Task 3 (basket match / opted-out / cooldown / no-profile), plus a wishlist-only match and a campaign that only just *ended* (not started) being correctly excluded.

- [ ] Steps 1–10: same TDD cycle. Commit message: `feat: send deal-started emails via app:marketing:deal-started`.

---

### Task 12: Documentation and full verification

**Files:**
- Modify: `AGENTS.md`

- [ ] **Step 1: Add the 9 commands to `AGENTS.md`'s commands block**

Add one line per command to the fenced command list (same style as the existing `app:deals:sync-index` line), each with its suggested cron cadence from the spec: cart-reminder/cart-price-drop/wishlist-reminder hourly, review-request every 6h, deal-started every 15 min, promo-code-expiring/promo-code-offer/personalized-recommendations/inactivity-reminder daily.

- [ ] **Step 2: Run the full test suite**

Run: `vendor/bin/phpunit`
Expected: all green, including the 9 new command tests and Tasks 1–2's unit tests.

- [ ] **Step 3: Run static analysis and style checks**

Run: `vendor/bin/phpstan analyse --memory-limit=1G` then `vendor/bin/php-cs-fixer fix --dry-run --diff`
Expected: no new errors; no diff (or apply `php-cs-fixer fix` without `--dry-run` if it finds formatting to fix, then re-run tests).

- [ ] **Step 4: Commit**

```bash
git add AGENTS.md
git commit -m "docs: document the 9 marketing email cron commands"
```
