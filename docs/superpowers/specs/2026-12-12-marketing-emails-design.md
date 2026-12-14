# Marketing email triggers — design

## Intent / why

`UserProfile` already has 9 opt-in booleans (`cartReminder`, `cartPriceDrop`, `wishlistReminder`,
`promoCodeExpiring`, `promoCodeOffer`, `personalizedRecommendations`, `reviewRequest`,
`inactivityReminder`, `dealStarted`), each documented against a ready Twig template in
`templates/email/`, but none of them is wired to anything that sends. This finishes that
scaffolded feature: a cron command per type that checks the business condition, respects a
per-user per-type cooldown so nobody gets spammed, and queues the email.

## Goals

- One console command per email type, safe to run repeatedly from cron (re-running inside the
  cooldown window sends nothing new).
- A `{type}LastSentAt` timestamp per type, per user, that is the single source of truth for "did
  we already nag this person about this."
- Use the async_priority_low queue from the messenger configuration

## Non-goals / anti-goals

- No promo-code creation or management. Personal codes are created elsewhere; general/shared
  codes have their own notification path already — this work only *reads* existing personal
  (`PromoCode.user !== null`) codes, never mints one.
- No admin UI for tuning thresholds/cooldowns — they're class constants, easy to change later,
  not configuration that was asked for.
- No event-driven push (e.g. deal-started firing off `DealService` directly) — a periodic sweep,
  same style as the other cron commands in `src/Command`.
- Transactional/security emails (order, password, 2FA...) are untouched.

## Constraints

- Must never send a type the user's `UserProfile` boolean has off.
- Must never send a type twice inside its cooldown window, enforced by the new timestamp.
- Must match each template's existing variable contract exactly (reverse-engineered from the
  `.twig` files; listed per type below).
- Adds 9 nullable `?DateTimeImmutable` columns to `UserProfile` — additive, no drop/rename;
  ships live via `doctrine:schema:update --force` on merge to `main` like any other entity change.

## Approaches considered

1. **Messenger message + handler per type, routed to `async_priority_low` (chosen).** Mirrors the
   existing transactional-email pattern (`OrderShippedMessage` etc) exactly: each command does the
   narrow DB query + cooldown check, then dispatches one message per eligible user; a handler
   extending `MessageHandlerParentClass` builds the template params and sends via
   `BrevoEmailService`, same as every other email in the app. Messenger's own `failure_transport`
   (the existing `failed` Doctrine transport, see `config/packages/messenger.yaml`) already retries
   failed sends with backoff before parking them — no separate retry mechanism needed. Routing
   these 9 new message classes to `async_priority_low` (not `_high`/`_default`) keeps a marketing
   blast from queuing behind, or delaying, transactional mail on the same stream.
2. **Call Brevo directly in the cron loop.** Simplest, but one bad request loses that email with
   no retry, and a big user base blocks the console command for a long time. Rejected.
3. **`EmailQueueService::addToQueue()` from each command.** Also durable/retried, and is the
   existing path for the admin-triggered/ad-hoc emails it was built for. Rejected here in favor of
   (1): it would mean every marketing send has its own bookkeeping (the `EmailQueue` table) on top
   of the per-type cooldown bookkeeping already being added, instead of reusing the one delivery
   path (Messenger) the rest of the app's emails already go through.

## Design

### Schema

9 new nullable `?DateTimeImmutable` columns on `UserProfile`, one per type, e.g.
`cartReminderLastSentAt` … `dealStartedLastSentAt`. Plain getter/setter, no `#[Groups]` — internal
bookkeeping, not part of the `user:read`/`user:edit` API surface.

### Shared pieces

- `MarketingEmailService::canSend(UserProfile $profile, string $type): bool` — the one place that
  knows the 9 cooldowns and reads/compares the right `*LastSentAt` getter.
- `MarketingEmailService::markSent(UserProfile $profile, string $type): void` — sets the
  timestamp and flushes.
- 9 new `App\Message\*` classes (e.g. `CartReminderMessage`, carrying only the recipient's id/email
  and whatever per-user data the handler needs — items, product, discount code), each routed to
  `async_priority_low` in `config/packages/messenger.yaml`.
- 9 new `App\MessageHandler\*` classes, each extending `MessageHandlerParentClass` exactly like
  `SendOrderShippedMessageHandler` does — the footer/legal params (`STORE_NAME`, `PRIVACY_URL`,
  `social_*`, ...) come from that base class's constructor for free, no new shared-params helper
  needed.
- Each command: query candidates → skip if `!canSend()` → `$bus->dispatch(new XMessage(...))` →
  `markSent()`. The handler is where the Twig `params` array and the `BrevoEmailService::
  sendLocalTemplateEmail()` call live, matching every other email in the app.

### Commands, conditions, cooldowns

| Command | Condition | Cooldown |
|---|---|---|
| `app:marketing:cart-reminder` | `BasketItem.createdAt` ≤ now-24h, basket still has it, no `Order` placed by the user since **that item's `createdAt`** (my call: scoped to the item, not "ever" — otherwise a returning customer with any order history would never get a cart reminder again, which defeats the point) | 3d |
| `app:marketing:cart-price-drop` | current product/variant price < `BasketItem.priceAtAdd`, and `priceDropNotifiedAt` still equals its creation-time value (never notified) | 3d, and the existing per-item `priceDropNotifiedAt` is stamped too so the same drop is never re-sent even after the profile-level cooldown lapses |
| `app:marketing:wishlist-reminder` | `Wishlist.createdAt` ≤ now-7d, `Product.isAvailable` true | 7d |
| `app:marketing:promo-code-expiring` | personal `PromoCode` (`user` = the recipient), `isActive`, `expiresAt` within the next 3 days, unused (`PromoCodeUsageRepository::hasUserUsedPromoCode`) | 3d |
| `app:marketing:promo-code-offer` | personal `PromoCode` (`user` = the recipient) created in the last 24h, unused | 3d |
| `app:marketing:personalized-recommendations` | user logged in within 30d (excludes inactivity-reminder territory); recommendations come from `ProductSearchService::similar()` seeded by **whichever of their most recent order item or most recent wishlist item is newer by date** (my call — a tie-break, not a business rule); skipped if there's nothing to recommend | 14d |
| `app:marketing:review-request` | `Order.deliveredAt` ≤ now-5d, has an `OrderItem` whose product has no matching `Rating` (`product` + `currentOrder` + `ratedBy`) | 7d |
| `app:marketing:inactivity-reminder` | `User.lastLoginAt` ≤ now-30d | 30d; `DISCOUNT_CODE` filled only if the user happens to have an unused personal `PromoCode` (template already renders that block conditionally) |
| `app:marketing:deal-started` | `DealCampaign.startsAt` in the last 15 minutes, and a `DealItem.product` in that campaign is in the recipient's basket or wishlist | 1d (mostly dedup against overlapping sweeps) |

Suggested cron cadence: cart/wishlist/price-drop hourly, review-request every 6h, deal-started
every 15 min, the rest daily — documented in `AGENTS.md`'s commands table once built.

### What's left to the builder

- Exact Doctrine query shape per repository method (straightforward given the fields above).
- Subject lines per template (French, matching the site's existing tone).
- Whether `cart-reminder`/`cart-price-drop`/`wishlist-reminder` batch all qualifying items for a
  user into one email (template `ITEMS` loops support it) rather than one email per item — yes,
  batch per user, one email.
