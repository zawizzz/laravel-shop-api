# Shop API

REST API backend for a small online store, built with Laravel 13.

Phone-number authentication, admin-managed products, stock-safe ordering, an
auditable order status workflow, and queued notifications.

The API serves JSON only — there are no web routes and no frontend build step.

## Requirements

| | |
|---|---|
| PHP | 8.3+ with `pdo_mysql`, `gd`, `zip`, `mbstring`, `fileinfo`, `openssl` |
| MySQL | 8.0+ |
| Composer | 2.x |

## Setup

```bash
git clone https://github.com/zawizzz/laravel-shop-api.git
cd laravel-shop-api

composer install
cp .env.example .env
```

Edit `.env` and set `DB_USERNAME` / `DB_PASSWORD` to match your MySQL server.
Everything else works as shipped.

```bash
php artisan key:generate
php artisan shop:create-databases   # creates shop_api and shop_api_test
php artisan migrate
php artisan storage:link            # product images are served from /storage
```

## Running

The API and the queue worker are separate processes. Notifications are queued,
so **without a worker running they are recorded but never delivered**.

```bash
php artisan serve          # http://localhost:8000
php artisan queue:work     # in a second terminal
```

Check it is alive:

```bash
curl http://localhost:8000/api/health
# {"data":{"status":"ok"}}
```

## Tests

```bash
php artisan test
```

The suite runs against MySQL (`shop_api_test`), not SQLite. That is deliberate:
order creation depends on `SELECT ... FOR UPDATE` row locking to keep stock
correct under concurrent requests, and SQLite does not implement it. Testing on
a different engine than the app runs on would make the concurrency tests
meaningless.

`php artisan shop:create-databases` creates the test database for you. The suite
never touches `shop_api` — the test database name is hard-coded in `phpunit.xml`.

## Conventions

Every response uses one of two shapes:

```jsonc
// success
{ "message": "...", "data": { } }

// failure
{ "message": "...", "errors": { "field": ["..."] } }
```

`errors` only appears when there is something field-specific to report.

Authenticated requests carry a Sanctum bearer token:

```
Authorization: Bearer <token>
Accept: application/json
```

## SMS and OTP

There is no real SMS gateway wired up. Notifications are delivered over two
channels: Laravel's `database` channel (readable through the API) and a `log`
channel that writes what would have been texted to `storage/logs/laravel.log`.

Because of that, phone-verification and password-reset codes are also returned
in the API response while `OTP_EXPOSE_IN_RESPONSE=true`. That flag is forced off
outside the `local` and `testing` environments so a stale `.env` cannot leak
codes in production.
