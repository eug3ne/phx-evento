# Evento

Evento's desktop attribution core runs on Python and SQLite from `offline_attribution/`. The Laravel application is retained as a reference scaffold and is not required for the desktop demo.

---

## Desktop attribution: Python + SQLite

The desktop demo uses Python's standard library and built-in `sqlite3` module. It needs no PHP, Composer, PostgreSQL, package installation, or Internet access.

The credit rule gives equal shares to all clicks for a visitor that occurred before an order. A late click can change the prior credit split on replay. Refunds claw credit back pro rata in exact cents, and a cancellation removes the order's remaining credit.

From the repository root, start the local browser app:

```sh
python3 -m offline_attribution.server
```

Open `http://127.0.0.1:8000` in Chrome and select “Load demo stream.” The demo sends a refund before its order, then adds a late click that takes credit from an earlier touch, then cancels another order. It also retries a duplicate click. The page shows exact-cent credit, refund and cancellation clawbacks, append order, and canonical replay JSON.

Run the deterministic tests with:

```sh
python3 -m unittest discover -s offline_attribution/tests
```

SQLite allows one writer per database file. The concurrency test starts independent writer processes with partitioned SQLite logs. Each shard is an immutable event-key map whose merge is commutative, associative, and idempotent. After each batch, the test compares incremental merged state with a full replay and requires byte-identical canonical JSON regardless of merge order. The UI stores its local event log at `offline_attribution/data/events.sqlite3`; that generated database is ignored by Git.

---

## Tech Stack

The following stack describes the optional Laravel reference scaffold. It is not required to run the desktop attribution demo.

| Layer | Technology |
| :--- | :--- |
| **Runtime** | PHP 8.3+ (`strict_types=1`) |
| **Framework** | Laravel 13 (`laravel/framework` ^13.0) |
| **Database** | PostgreSQL 15+ (`citext`, `pgcrypto`, JSONB) |
| **API Specification** | JSON:API v1.0 (`laravel-json-api/laravel` ^5.3) + REST Actions |
| **OpenAPI Documentation** | Scramble (`dedoc/scramble`, interactive docs at `/docs/api`) |
| **Authentication & RBAC** | Laravel Passport 13 (OAuth2) + Spatie Permission |
| **DTOs & Value Objects** | `spatie/laravel-data` ^4.15 + `brick/money` |
| **Attribution** | Append-only events, late-event replay, idempotent ingestion, exact minor-unit totals |
| **Calendar export** | Local iCalendar output |
| **External services** | Local defaults; provider integrations are opt-in |
| **Testing & Quality** | PHPUnit 12 (`phpunit/phpunit` ^12.0), Laravel Pint (`laravel/pint`) |

---

## Architecture & Modules

Evento is organized as a **Modular Monolith** under `app/Modules/` with shared foundational primitives in `app/Core/` and JSON:API v1 schemas in `app/JsonApi/V1/`:

```text
app/
├── Core/                  # Base repositories, DomainObjects, exact money and attribution primitives
├── JsonApi/V1/            # 21 JSON:API v1 resource schemas
├── Models/                # Eloquent models & relationships
└── Modules/
    ├── Platform/          # Health check (/api/v1/health), rate limiters, SpamGuard & JsonApi middleware
    ├── Identity/          # In-process OAuth2 token issuance, auth actions, /me profile, RBAC
    ├── Catalog/           # Events (items), categories, tags, venues, speakers, sponsors, announcements, surveys, tasks
    ├── Ticketing/         # Tickets, orders, transactional checkout, QR/PDF tickets, door check-in
    ├── Payments/          # Existing vendor, fee, payout, and transaction scaffold
    ├── Tracking/          # Append-only attribution log, deterministic replay, event statistics
    ├── Messaging/         # Organizer contact emails & local delivery statistics
    ├── Assets/            # Local media and PDF ticket asset management
    └── Webhooks/          # Inbound (Stripe, Snipcart, transactions) & outbound signed event webhooks
```

---

## Key Features

- **In-Process OAuth2 & RBAC (`Identity`)**:
  - Direct OAuth2 token issuance via Laravel Passport 13 without self-HTTP roundtrips.
  - Role and permission management (`admin`, `organizer`, `creator`, `vendor`, `speaker`, `sponsor`, `member`, `guest`) powered by `spatie/laravel-permission`.
- **Event Catalog & Public Discovery (`Catalog`)**:
  - Full CRUD and relationship management across `items`, `categories`, `tags`, `venues`, `speakers`, `sponsors`, `announcements`, `surveys`, and `tasks`.
  - Fast in-process public discovery endpoints (`/api/v1/public/items/{id}`, `/api/v1/public/items/{uuid}/calendar`, `/api/v1/public/speakers/{id}`, `/api/v1/public/sponsors/{id}`) and RFC 5545 `.ics` generation.
- **Transactional Ticketing & Door Check-In (`Ticketing`)**:
  - Atomic order checkout (`POST /api/v1/orders`) with row-level inventory locking, automatic attendee creation, and QR/PDF ticket generation.
  - Hardened door check-in (`PATCH /api/v1/check-in/{id}`) supporting `auth:api` or `X-Door-Key` authentication and strict quantity bounds validation (`0 <= checked_in_qty <= quantity`).
- **Replayable Attribution (`Tracking`)**:
  - Order, refund, and click events are append-only and idempotent by event key.
  - Late clicks and refunds are replayed in a stable timestamp/event-key order, with money stored as integer minor units.
  - Incremental ingestion rebuilds from the event log, so the canonical JSON matches a full replay.
  - Clicks can be recorded at `POST /api/v1/events/{event_id}/clicks`; retries use the `Idempotency-Key` header.
- **Event Tracking & Attribution Analytics (`Tracking`)**:
  - **Affiliates**: Case-insensitive affiliate code management, sales attribution rollups, and CSV export (`/api/v1/events/{event_id}/affiliates`).
  - **UTM & Click-ID Capture**: Order-level capture and aggregation of `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `gclid`, `fbclid`, and `referrer_url`.
  - **Rebuilt Projections**: `event_statistics` and `event_daily_statistics` are projections of the event log, not the source of truth.
  - **Tracking Pixels**: Validated Facebook Pixel, Google Analytics 4 (`G-XXXXXXXX`), Google Tag Manager (`GTM-XXXXXX` with SaaS XSS protection), and TikTok Pixel configuration.
- **Security Hardening**:
  - Named rate limiters (`auth-login`, `auth-register`, `auth-password`, `public-checkout`, `public-attendees`, `public-bookings`, `contact-organizer`, `door-checkin`) and honeypot/link-count spam protection (`SpamGuardMiddleware`).

---

## Laravel reference scaffold: prerequisites

- **PHP** >= 8.3 (with `pdo_pgsql`, `bcmath`, `mbstring`, `xml`, `gd`/`imagick` extensions)
- **Composer** 2.x
- **PostgreSQL** 15+ (with `citext` and `pgcrypto` extensions available)
- **Redis** 7+ *(optional — queues and cache default to PostgreSQL `database` driver)*

---

## Laravel reference scaffold: installation

### 1. Clone the Repository & Install Dependencies

```bash
composer install
```

### 2. Configure Environment Variables

Copy `.env.example` to `.env`, generate local application secrets, and generate the Hashids salt:

```bash
cp .env.example .env
php artisan key:generate
php artisan salt:generate
```

Configure your database in `.env` for the full Laravel scaffold:
- `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_DATABASE=evento`, `DB_USERNAME=evento`, `DB_PASSWORD=`
- `APP_SALT`: Salt used for Hashids event short codes

Attribution engine tests need no database or provider credentials. Email defaults to local logging and uploads default to local storage. Live Stripe requests require the optional Stripe SDK, `STRIPE_LIVE_ENABLED=true`, and credentials.

### 3. Run Database Migrations & Seeders

For the full Laravel scaffold, ensure the PostgreSQL database exists, then run migrations and seed initial RBAC roles and permissions:

```bash
php artisan migrate --seed
```

### 4. Generate Laravel Passport Keys

Generate the OAuth2 encryption keys required by Laravel Passport to sign and verify tokens:

```bash
php artisan passport:keys
```

### 5. Create Storage Symlink

Create the symbolic link to expose public storage uploads and ticket assets:

```bash
php artisan storage:link
```

### Quick Installation Summary

To streamline local setup and minimize onboarding time, run the consolidated sequence:

```bash
php artisan key:generate && php artisan salt:generate && php artisan migrate --seed && php artisan passport:keys && php artisan storage:link
```

---

## Laravel reference scaffold: running the application

### 1. Start the Local Server

```bash
php artisan serve
```

- **Health Check**: `GET http://localhost:8000/api/v1/health`
- **OpenAPI Documentation**: `GET http://localhost:8000/docs/api`
- **API Base**: `GET http://localhost:8000/api/v1`

### 2. Start the Queue Worker

Because background workloads (emails, webhooks, and analytics) rely on database queues (`QUEUE_CONNECTION=database`), run the queue worker in a dedicated terminal:

```bash
php artisan queue:work
```

---

## Console Commands

### `php artisan salt:generate`

Generates a cryptographically secure 32-character random salt key for Hashids encoding and automatically updates `APP_SALT` in your `.env` file.

```bash
# Generate salt and persist to .env
php artisan salt:generate

# Display generated salt without modifying .env
php artisan salt:generate --show

# Force generation in production environments
php artisan salt:generate --force
```

---

## Testing & Code Quality

Run the automated test suite (Unit, Feature, and Deviation Register Contract tests):

```bash
./vendor/bin/phpunit --testdox
```

Or via Composer:

```bash
composer test
```

Check code formatting with Laravel Pint:

```bash
composer lint
```

Automatically fix code style issues:

```bash
./vendor/bin/pint
```

---

## License

Evento is open-sourced software licensed under the [Apache License 2.0](LICENSE).

