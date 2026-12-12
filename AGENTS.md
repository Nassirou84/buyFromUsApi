# AGENTS.md — buyFromUs API

Shared project guide for AI coding agents (Claude Code, Codex, Cursor, etc.). Facts here were verified against the repo; if something drifts, fix this file.

## What this project is

**buyFromUs** is an e-commerce backend: a Symfony 8.1 + API Platform 4.3 JSON API (PHP >= 8.2). The storefront/admin frontend is a **separate repository** (reached through `FRONTEND_URL` / CORS); this repo is API only.

Business model: an admin picks products from third-party retailers (Amazon, Walmart, Best Buy, ...), publishes them in the catalog with a margin, and customers buy through buyFromUs. Prices are held in USD (`usdPrice`) and converted to `TARGET_CURRENCY`.

## Two projects, one system

| | **buyFromUs** (this repo) | **scrapper** (microservice) |
|---|---|---|
| Path | `~/Desktop/buyFromUs` | `~/Desktop/scrapper` (separate git repo, outside this one) |
| Role | Public API, catalog, orders, auth | Scrapes retailer product pages, normalizes them, stores results |
| Stack | Symfony 8.1, API Platform, MySQL (prod on Hostinger) | Symfony 8.1, PHP >= 8.4, Doctrine, PostgreSQL (`compose.yaml`) |
| Deploy | GitHub Actions on push to `main` | Run locally / not in this repo's pipeline |

They communicate **only through RabbitMQ** (php-amqplib, *not* Symfony Messenger) and share no database.

### RabbitMQ contract (must match on both sides)

- Exchange `product_exchange` (type `direct`, durable), queue `add_new_product_queue` (durable), routing key `product.routing`.
- Payload: a JSON-encoded normalized `Product`, persistent delivery (`delivery_mode` 2).
- Connection env vars on both sides: `RABBITMQ_HOST`, `RABBITMQ_PORT`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD`, `RABBITMQ_VHOST`.
- Local broker: `docker compose up -d` in this repo starts RabbitMQ 3.13 (AMQP `5672`, management UI `http://localhost:15672`).

Flow when an admin publishes a product that has a `scrappingUrl`:

1. `POST /api/product/publish-product` ([ProductController](src/Controller/ProductController.php)) — `ROLE_ADMIN` only. Saves the `Product`, uploads images to Google Cloud Storage, creates `Photo`s.
2. It dispatches `NewProductAddedMessage(uid)` on Symfony Messenger (queue `async_priority_high`).
3. [NewProductAddedMessageHandler](src/MessageHandler/NewProductAddedMessageHandler.php) normalizes the product (groups `product:read`, `product:read:details`, `product:read:admin`), publishes it through [RabbitMqMessengerService](src/Service/RabbitMqMessengerService.php) to `product_exchange`, and emails `ADMIN_EMAIL` via Brevo.
4. The scrapper's `app:new-products:consume` reads the queue and calls its `ProductService::addNewProduct()` (`Product::hydrate()` + `isGoodForAdd()`). On any failure it stores a `ProductFailure` row (error + payload) and `nack`s **without requeue**.

The scrapper also exposes on-demand endpoints: `GET /api/scrapper?url=` (single product, 2h cache) and `GET /api/batch?urls[]=`. Scraping goes through Bright Data; `DataSyncService` maps Amazon / Best Buy / Walmart responses to one common `Product` shape. Bright Data dataset IDs are chosen by hostname prefix (`amazon.`, `ebay.`, `walmart.`, `bestbuy.`, `nike.`, `adidas.`, `macys.`).

When changing the exchange/queue/routing key, the payload shape, or the `Product` fields/serialization groups, **update both projects together**. Never rename the queue in one repo only.

## Stack and integrations (this repo)

- **API**: API Platform (Doctrine ORM) for resources on entities; custom operations in `src/Controller`, state processors in `src/State`, providers in `src/DataProvider`.
- **Auth**: Lexik JWT + Gesdinet refresh tokens (cookie via `RefreshTokenCookieFactory`), Scheb TOTP 2FA, Google OAuth (`src/Security/GoogleAuthenticator.php`), trusted devices.
- **Email**: Brevo (`BrevoEmailService`) through Messenger messages (`WelcomeMessage`, `OrderConfirmationMessage`, `ResetEmailMessage`, `TwoFactorCodeMessage`) and a DB-backed `EmailQueue` drained by `app:process-email-queue`. Handlers extend `MessageHandlerParentClass`, which receives shared template/site parameters from `config/services.yaml`.
- **Messenger transports**: `async_priority_high|default|low` (DSN `MESSENGER_TRANSPORT_DSN`, queues `high`/`default`/`low`) and a Doctrine `failed` transport.
- **AI**: Gemini via `symfony/ai-bundle` — `GeminiService` (translate content, generate product content from scraped data or from a title). `GeminiAiController`, `app:gemini-test`.
- **Storage**: Google Cloud Storage (`GcsUploaderService`: upload, `uploadDataUri`, `deleteByUrl`; `PhotoService`). Key file path from `GCP_KEY_FILE_PATH`.
- **Scraping inside this repo**: `BrightDataAmazonScraper` (older in-app scraper; the microservice is the direction of travel).
- **Currency/pricing**: `CurrencyConverter`, `ExchangeRateApiService`, `PriceCalculator`, `ProductService::updateLatestPrice()`; `app:currency-rate-update` writes `public/data/currency_rate.json`, then runs `app:elasticsearch:reindex` itself so every product's (and variant's) price in the search documents follows the new rate; a reindex failure is logged as a warning but does not fail the command.
- **Search index**: Elasticsearch (REST via Symfony HttpClient, no client library). `ProductSearchIndexListener` (Doctrine onFlush/postFlush) queues `IndexProductMessage` / `RemoveProductFromIndexMessage` (Messenger, `async_default`) when a product, its photos, car compatibilities or its category/subcategory title change; handlers send the document built by `ProductSearchDocumentBuilder` (document id = product `uid`, strict French-analyzed mapping) through `ElasticsearchService`. Disabled while `ELASTICSEARCH_URL` is empty. Reads: public `GET /api/search/products` (`ProductSearchController` + `ProductSearchService`; 503 `search_unavailable` when off/down, and the storefront listing then falls back to `GET /api/products`); every response also carries `filters` (faceted: each filter's accepted values counted under the other active filters, see `ProductSearchService::FILTERS`; the condition filter comes first with `essential: true` when the results hold a category of `search_condition_categories` in `services.yaml`, Electronique / Ordinateur) and `keywords` (product keywords of the hits, those matching the query first), which drive the storefront's dynamic sidebar, and the search-box suggestions (`ProductSearchSuggestionService`, database fallback). The product page's recommendations come from public `GET /api/search/products/{id}/similar` (`ProductSimilarSearchController` + `ProductSearchService::similar()`): available products sharing the product's keywords, the most in common first; same 503 and storefront fallback (products of the same category). Adding a field to the document means adding it to `MAPPINGS` (and `INDEXED_FIELDS` if it is a Product column), then `app:elasticsearch:reindex --recreate`.
- **Deals**: `DealCampaign` (title, dates, image, color, active; never deleted) holds `DealItem`s (product, percentage 1-90, optional quantity limit, units sold). `actualPrice` always stays the normal price: `Product::getDealPrice()` / `getDeal()` give the deal, `BasketItem::getUnitPrice()` (and so `Basket::getTotalAmount()` and checkout) charge it, `OrderItem` keeps the deal and its percentage, and `OrderService::confirmOrderAsPaid()` counts the units sold (`DealService::recordSale`). Promo codes never discount deal lines (`Basket::getPromoEligibleAmount()`). One active deal per product at a time; a discount below cost (`PriceCalculator::maxDiscountWithoutLoss`) needs `allowLoss`. Admin: `/api/admin/deals` (+ `/{id}/products`); public: `GET /api/deals`, `/api/deals/{slug}` (live only), products via `GET /api/search/products?deal={slug}` or `onDeal=true`. The search document holds `dealPrice`, `effectivePrice` (price filters/sort), `onDeal`, `dealPercent`, `dealEndsAt`, `dealCampaign`; saving a deal queues delayed re-indexes at its start and end, and `app:deals:sync-index` (cron every 5 min) catches up any lost. `app:deals:deactivate-ended` (cron every 15 min) flips `isActive` to false once `endsAt` passes; `getStatus()`/`isLiveAt()` already read "ended" from the dates alone, so this is only bookkeeping for the admin list. Statistics: `DealCampaign.clickCount` (public `POST /api/deals/{slug}/click`), and per `DealItem` `basketAddCount` / `basketAddQuantity` (`DealService::recordBasketAdd`, called by `BasketService` and `GuestBasketService` on add and quantity increase while the deal prices the line) and `purchaseCount` + `soldQuantity` (`recordSale`); all written with single SQL `UPDATE`s, never through the ORM.
- **Collections**: `ProductCollection` (admin `/api/admin/collections`, products via `/{id}/products`); public `GET /api/collections`, `/api/collections/homepage` (active + `displayOnHomePage`), `/api/collections/{id}`, and `POST /api/collections/{id}/click` (`clickCount`). Clicks count once per client IP per 30 min (`RequestThrottleService`, Redis cache).
- **Product views**: `Product::viewCount`. `GET /products/get-one-product?slug=` (the storefront's fetch-by-slug, used by both the product page and the cart/wishlist live-pricing refresh) is decorated by `ProductBySlugProvider`, which runs the normal query then calls `ProductViewService::recordView($slug)` — an `INCR` in Redis, no DB write. `app:product-views:sync` (cron every 5 min) pops the pending slugs and flushes each into `product.view_count` with one `UPDATE ... SET view_count = view_count + :n`, never through the ORM, like the deal/promo counters above.
- **Other**: Mercure (real-time), Doctrine field encryption (`DOCTRINE_ENCRYPTION_ENCRYPT_KEY`), `translator` via Google Translate lib.

Domain map: Catalog (`Product`, `Category`, `Subcategory`, `Photo`, `Banner`) · Shopping (`Basket`, `BasketItem`, `Wishlist`, `ShoppingRequest`) · Checkout (`Order`, `OrderItem`, `Payment`, `PaymentMethod`, `PromoCode`, `PromoCodeUsage`) · Users (`User`, `TrustedDevice`, `RefreshToken`) · Misc (`EmailQueue`, `Setting`).

## Commands

```bash
composer install
docker compose up -d                       # RabbitMQ + Redis + Elasticsearch (DB is configured via DATABASE_URL)
php bin/console doctrine:migrations:migrate
symfony server:start                       # or: php -S 127.0.0.1:8000 -t public

php bin/console messenger:consume async_priority_high async_default async_priority_low -vv
php bin/console app:process-email-queue
php bin/console app:currency-rate-update   # also runs app:elasticsearch:reindex itself afterwards (non-fatal if it fails): prices live in the documents
php bin/console app:refund:sync-status      # polls Paystack for unresolved refunds; must run via cron in prod
php bin/console app:fill-products-uid
php bin/console app:rabbit-mq-test         # publishes one product to product_exchange
php bin/console app:elasticsearch:reindex  # (re)index every product; --recreate drops the index first. Also run on its own after a mapping change
php bin/console app:deals:sync-index      # cron every 5 min: re-index products of deals that just started/ended (safety net)
php bin/console app:deals:deactivate-ended         # cron every 15 min: isActive=false on campaigns past endsAt (bookkeeping; pricing already ignores them by date)
php bin/console app:promo-codes:deactivate-expired # cron every 15 min: isActive=false on codes past expiresAt (bookkeeping; checkout already rejects them by date)
php bin/console app:product-views:sync    # cron every 5 min: flush Redis product-view counters (ProductBySlugProvider) into Product.viewCount
php bin/console app:marketing:cart-reminder                  # cron hourly: email users with an abandoned basket (opt-in, 3d cooldown)
php bin/console app:marketing:cart-price-drop                # cron hourly: email users whose basket item's price dropped (opt-in, 3d cooldown)
php bin/console app:marketing:wishlist-reminder               # cron hourly: email users with a stale available wishlist item (opt-in, 7d cooldown)
php bin/console app:marketing:review-request                  # cron every 6h: ask customers to review delivered, unrated order items (opt-in, 7d cooldown)
php bin/console app:marketing:deal-started                    # cron every 15 min: email users whose basket/wishlist product just went on deal (opt-in, 1d cooldown)
php bin/console app:marketing:promo-code-expiring              # cron daily: email users with a personal promo code expiring soon (opt-in, 3d cooldown)
php bin/console app:marketing:promo-code-offer                 # cron daily: email users with a newly-issued unused personal promo code (opt-in, 3d cooldown)
php bin/console app:marketing:personalized-recommendations     # cron daily: email active users product recommendations from their order/wishlist history (opt-in, 14d cooldown)
php bin/console app:marketing:inactivity-reminder               # cron daily: email users inactive 30+ days, with a personal promo code if they have one (opt-in, 30d cooldown)

vendor/bin/phpunit                          # tests/Security/AuthorizationRegressionTest.php
vendor/bin/phpstan analyse --memory-limit=1G  # level 5, src/ (or: composer phpstan); the default 128M crashes on a cold cache
vendor/bin/php-cs-fixer fix --dry-run --diff
```

Scrapper side (from `~/Desktop/scrapper`): `php bin/console app:new-products:consume` (the real consumer). `app:rabbitmq:consume` is a debug consumer on the **same queue** — don't run both, they would compete for messages.

## Conventions

- Follow `.editorconfig` (4 spaces, LF) and `.php-cs-fixer.dist.php` (`@Symfony` + risky, strict types, short arrays, trailing commas). New files: `declare(strict_types=1);`. A few older files (RabbitMQ service, some handlers/messages) use 2-space indentation; match the file you are editing, don't reformat unrelated code.
- Services in `src/Service` are autowired and public; bind env values in `config/services.yaml`, never read `$_ENV` inside classes.
- Serialization groups drive both the API and the RabbitMQ payload (`product:read`, `product:read:details`, `product:read:admin`). Adding a field to `Product` means deciding which groups expose it and whether the scrapper's `Product` entity needs it.
- Authorization: `security.yaml` leaves `^/api` as `PUBLIC_ACCESS`, so protection is **per operation** (`security:` on `#[ApiResource]` operations, or explicit `ROLE_ADMIN` checks in controllers). Every new endpoint must state its access rule explicitly. `tests/Security/AuthorizationRegressionTest.php` guards against regressions here — extend it when adding sensitive endpoints.
- Roles: `ROLE_USER` (implicit) and `ROLE_ADMIN`. Registration must ignore client-supplied roles.

## Gotchas

- **Deploy uses `doctrine:schema:update --force`** (`.github/workflows/deploy.yml`), not migrations, and `migrations/` is empty. Schema changes ship straight to production on merge to `main` — review entity changes for destructive diffs (dropped/renamed columns) first.
- Deployment: push to `main` → SSH to Hostinger (`apikariaire.in`) → `git reset --hard origin/main`, `composer install --no-dev`, `dump-env prod`, schema update, cache clear/warmup. Work happens on `dev`; do not push to `main` without being asked.
- `.env` is tracked in git and must contain **no real secrets** (currently all empty). Put real values in `.env.local` (ignored). Never commit GCP key files, JWT `.pem` files, or API keys.
- README mentions PostgreSQL in one place and MySQL elsewhere; production is MySQL. `docker-compose.yml` here starts only RabbitMQ.
- Stray duplicate files (`src/Controller/ProductController 2.php`, `src/Service/OrderService 2.php`, `src/Service/UserService 2.php`) look like accidental Finder copies. Don't edit or depend on them; ask before deleting.
- **Adminer** (`public/database-adminer/index.php`, vendored single file, v6.2.0) serves `/database-adminer`. It is outside the Symfony kernel, so `security.yaml` does not protect it: the Caddy proxy gates it with basic auth (`ADMINER_BASIC_AUTH_USER` / `ADMINER_BASIC_AUTH_HASH`, locked when unset; see `docker/Caddyfile`). Any other deployment (e.g. the Hostinger one, no Caddy) has only Adminer's own MySQL login in front of it. Upgrade by replacing the file, never edit it.
- **Tests and the stateless `/api` firewall**: `loginUser()` alone would only last one request. In the test env (`when@test` in `config/services.yaml`, classes in `tests/Support/`) the login and the `rate_limiter.cache` pool (nonces, throttles, attempt counters; an array that is otherwise emptied between requests) are kept for a client's requests and cleared by each new `createClient()` and before each test. JWT in tests uses a throwaway key pair that `tests/bootstrap.php` generates under `var/jwt-test/` (`.env.test`).
- Explicit service definitions in `config/services.yaml` must come *after* the `App\` / `App\Service\` resource blocks, or those blocks replace them with plain autowiring.
- Messenger handlers run in a separate worker process: after changing handler code, restart `messenger:consume`.
- The scrapper has no tests and no README, and its `.env` defaults are blank — check `RABBITMQ_*` and `DATABASE_URL` before debugging "nothing consumed".
