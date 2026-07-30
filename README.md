# Shop API

REST API backend for a small online store, built with Laravel 13.

Phone-number authentication, admin-managed products, stock-safe ordering, an
auditable order status workflow, and queued notifications.

The API serves JSON only — there are no web routes and no frontend build step.

- [Requirements](#requirements)
- [Setup](#setup)
- [Running it](#running-it)
- [Tests](#tests)
- [API documentation](#api-documentation)
- [Endpoints](#endpoints)
- [Response conventions](#response-conventions)
- [How it works](#how-it-works)
- [Assumptions and decisions](#assumptions-and-decisions)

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
php artisan migrate --seed
php artisan storage:link            # product images are served from /storage
```

`--seed` creates two accounts with known credentials and a small catalogue,
including one deliberately sold-out product so the back-in-stock flow can be
tried immediately.

| Role | Phone | Password |
|---|---|---|
| Admin | `+201000000001` | `password123` |
| Customer | `+201000000002` | `password123` |

## Running it

The API and the queue worker are separate processes. Notifications are queued,
so **without a worker running they are recorded but never delivered** — that is
the point, not a limitation: the API responds before any notification is
attempted.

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

217 tests covering the main user and admin workflows: successful operations,
invalid input, access restrictions, insufficient stock, failed order creation,
simultaneous orders, status history, and notification behaviour.

The suite runs against MySQL (`shop_api_test`), not SQLite. That is deliberate:
order creation depends on `SELECT ... FOR UPDATE` row locking to keep stock
correct under concurrent requests, and SQLite does not implement it. Testing on
a different engine than the app runs on would make the concurrency tests
meaningless.

`php artisan shop:create-databases` creates the test database for you. The suite
never touches `shop_api` — the test database name is hard-coded in `phpunit.xml`.

The concurrency tests spawn real OS processes and take a few seconds. To skip
them:

```bash
php artisan test --exclude-group=concurrency
```

## API documentation

The complete contract is a Postman collection:

```
docs/postman_collection.json
```

Import it into Postman. Every endpoint documents its headers, request body, and
an example success response, plus example validation and error responses — 82
example responses in total.

Set the `base_url` variable if you are not on `http://localhost:8000`. Running
**1. Authentication → Login** captures the bearer token into a collection
variable, so every other request is authenticated without copying anything by
hand.

## Endpoints

All paths are prefixed with `/api`. "Auth" means a bearer token is required.

### Authentication

| Method | Path | Auth | Notes |
|---|---|---|---|
| POST | `/auth/register` | — | Returns a token immediately; sends a verification code |
| POST | `/auth/login` | — | Phone + password |
| GET | `/auth/me` | ✓ | The current account |
| POST | `/auth/logout` | ✓ | Revokes only the token used |
| POST | `/auth/phone/send-code` | — | Send or re-send a verification code |
| POST | `/auth/phone/verify` | — | Confirm the number |
| POST | `/auth/password/forgot` | — | Send a reset code |
| POST | `/auth/password/reset` | — | Set a new password; revokes all tokens |

### Products

| Method | Path | Auth | Notes |
|---|---|---|---|
| GET | `/products` | ✓ | Search, price range, availability, sort, paginate |
| GET | `/products/{id}` | ✓ | |
| POST | `/products` | admin | `multipart/form-data`; notifies all users |
| PUT | `/products/{id}` | admin | Partial; send as POST with `_method=PUT` for uploads |
| DELETE | `/products/{id}` | admin | Soft delete |

### Back-in-stock requests

| Method | Path | Auth | Notes |
|---|---|---|---|
| POST | `/products/{id}/stock-notification` | ✓ | Only while out of stock |
| DELETE | `/products/{id}/stock-notification` | ✓ | |
| GET | `/stock-notifications` | ✓ | The caller's own subscriptions |

### Orders

| Method | Path | Auth | Notes |
|---|---|---|---|
| POST | `/orders` | ✓ | Optional `Idempotency-Key` header |
| GET | `/orders` | ✓ | Own orders; all orders for an admin |
| GET | `/orders/{id}` | ✓ | |
| GET | `/orders/{id}/history` | ✓ | Owner or admin |
| PATCH | `/orders/{id}/status` | admin | Validated transitions only |

### Notifications

| Method | Path | Auth | Notes |
|---|---|---|---|
| GET | `/notifications` | ✓ | `?unread=1` to filter |
| GET | `/notifications/unread-count` | ✓ | |
| POST | `/notifications/{id}/read` | ✓ | |
| POST | `/notifications/read-all` | ✓ | |

## Response conventions

```jsonc
// success
{ "message": "...", "data": { } }

// failure
{ "message": "...", "errors": { "field": ["..."] } }
```

`errors` only appears when there is something field-specific to report. List
endpoints add Laravel's standard `links` and `meta` pagination blocks alongside
`data`.

Authenticated requests carry a Sanctum bearer token:

```
Authorization: Bearer <token>
Accept: application/json
```

Money is serialised as a **string** (`"349.99"`), so a client parsing JSON
numbers as floats cannot turn 19.99 into 19.989999999999998.

**Records that exist but are not yours return 404, not 403.** A 403 confirms the
record exists, which is itself a leak. An order belonging to someone else and an
order that was never placed return byte-identical responses. Admin-only actions
do return 403, because that denial applies to every record and therefore reveals
nothing about any particular one.

## How it works

### Stock integrity

An order is created only when every requested quantity is available. The order,
its lines and the stock deductions all happen inside one transaction, so a
refused order leaves nothing behind — no order row, and no stock taken for the
lines that did fit.

Correctness under simultaneous orders comes from `SELECT ... FOR UPDATE` on the
product rows (`OrderService::lockProducts`), taken in primary-key order so two
customers buying the same pair of products cannot deadlock each other.

This is tested with real concurrency. `tests/Feature/Order/ConcurrentOrderTest`
spawns one OS process per buyer and releases them on a shared barrier — inside a
single PHP process transactions are serial by construction, and the test would
pass with the locking removed. Twelve buyers against five units produce exactly
five orders and seven refusals, and what was sold plus what remains always
equals what there was.

### Events, listeners and observers

`ProductObserver` watches the catalogue and turns model changes into domain
events — `ProductCreated`, and `ProductRestocked` on the specific zero-to-
positive stock edge. It does no work itself: deciding who cares is the
listeners' problem. Putting it in an observer rather than the controller means a
product created by a seeder, a console command or a test announces itself
exactly as one created over HTTP does.

Listeners are queued, so the API responds before any notification is attempted,
and implement `ShouldHandleEventsAfterCommit`, so nothing is announced until the
change is real.

| Event | Listener | Who is notified |
|---|---|---|
| `ProductCreated` | `NotifyUsersOfNewProduct` | Every user except whoever added it |
| `ProductRestocked` | `NotifySubscribersOfRestock` | Only users who subscribed |
| `OrderStatusChanged` | `NotifyCustomerOfOrderStatus` | The order's owner |

### Notifications are sent at most once

A queued job that fails half way through is retried from the top, which would
re-notify everyone the first attempt had already reached.
`NotificationDispatcher` claims each (notification, recipient) pair in the
`notification_deliveries` table before sending, with a unique index enforcing
it, so a retry resumes rather than repeats.

Claiming *before* sending makes delivery at-most-once: a crash in the gap loses
one notification rather than sending it twice. For "your order shipped", late is
better than twice.

The de-duplication keys are chosen so that genuine repeats still get through:

| Notification | Key |
|---|---|
| New product | product id + user id |
| Back in stock | subscription id + cycle number |
| Order status | status-history row id |

A back-in-stock subscription carries a cycle counter that increments when a user
re-subscribes after being notified, so the second promise is not mistaken for a
retry of the first. An order status notification is keyed to its history row,
and re-submitting a status the order already has writes no history row — so
"no duplicate notification" falls out of the design rather than being
special-cased.

### Order status workflow

```
pending ──▶ confirmed ──▶ processing ──▶ shipped ──▶ delivered
   │            │              │
   └────────────┴──────────────┴──▶ cancelled
```

`delivered` and `cancelled` are final. Whether a move is legal depends on where
the order currently is, so it is decided under a row lock rather than from the
model the controller resolved — two admins clicking at the same moment would
otherwise both see "pending" and both record a transition starting from it.

Every real change appends to `order_status_histories` with the previous status,
the new status, who made it and when. The table is append-only. Placement opens
the trail with a null previous status, since nothing came before it.

### SMS and OTP

There is no real SMS gateway. Notifications go to two channels: Laravel's
`database` channel (readable through `/api/notifications`) and a custom `sms`
channel that writes what would have been texted to `storage/logs/sms.log`.
Swapping in Twilio, Vonage or a local aggregator means replacing the body of
`SmsChannel::send()`; the notifications and their `toSms()` contract do not
change.

Because of that, phone-verification and password-reset codes are also returned
in the API response as `data.otp_code` while `OTP_EXPOSE_IN_RESPONSE=true`. That
flag is forced off outside the `local` and `testing` environments, so a stale
`.env` cannot leak codes in production.

Codes are stored only as hashes, are single-use, expire after `OTP_TTL_MINUTES`,
are burned after five wrong guesses, and are scoped to a purpose — a
password-reset code cannot verify a phone, and vice versa. Issuing a new code
retires any earlier one, so a resend replaces rather than widens the guessing
surface.

## Assumptions and decisions

Things the brief left open, and what was chosen:

- **Cancelling an order returns its stock.** Not asked for, but an order
  cancelled while still holding its units leaves the store unable to sell goods
  it has. Because the return can take a product from zero back to positive, it
  also notifies that product's waiting list.
- **Phone verification is not a gate.** Users can verify their number, and the
  status is exposed, but nothing is blocked on it — the brief asks for the
  ability to verify, not for verification to be mandatory.
- **Products are soft deleted.** Orders reference them; a hard delete would
  either break historical orders or cascade them away. Order lines additionally
  snapshot the product's title and price, so repricing or removing a product
  later cannot rewrite what a customer was charged.
- **Deleting a product with orders still in flight is a supported case.** The
  product leaves the catalogue — it cannot be browsed, ordered or subscribed to
  — while existing orders stay readable and can still be advanced or cancelled.
  Cancelling returns the units to the delisted product, because they are
  physically back whether or not it is still for sale; but no back-in-stock
  notification goes out, since the waiting list could only be sent to a 404.
  See `tests/Feature/Product/DeletedProductTest.php`.
- **Browsing requires authentication.** There is no anonymous catalogue. Every
  route except `/health` and the auth endpoints needs a token.
- **One role flag, not a roles table.** The store has two roles. A full RBAC
  system would be scaffolding without a second use.
- **Idempotency is opt-in.** Clients that send an `Idempotency-Key` get
  duplicate protection; clients that do not are unaffected.
- **The admin who adds a product is not notified about it.** Everyone else is,
  including other admins — only the person who performed the action is skipped,
  not staff as a class. A product created by a seeder or console command has no
  actor, so it reaches everyone.

### Bonus requirements

Both optional items are implemented: filtering, sorting and pagination on the
product and order lists, and duplicate-submission handling for orders via the
`Idempotency-Key` header.
