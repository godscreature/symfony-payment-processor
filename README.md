[![CI](https://github.com/godscreature/symfony-payment-processor/actions/workflows/ci.yml/badge.svg)](https://github.com/godscreature/symfony-payment-processor/actions/workflows/ci.yml)

# SPS — Order & Payment Processing Service

A REST API for creating and paying orders, built to stay correct under concurrent and repeated requests:
pessimistic and optimistic locking, Redis-backed idempotency, a cache decorator with safe invalidation,
and asynchronous processing through isolated RabbitMQ queues.

**Stack:** PHP 8.5 · Symfony 7.4 LTS · PostgreSQL 16 · Doctrine ORM · Redis · RabbitMQ (Symfony Messenger) ·
Docker Compose · PHPUnit · PHPStan level 8 · PHP-CS-Fixer · PHP_CodeSniffer · GitHub Actions

The payment providers (Monobank, Stripe) are simulated: the adapters build real-looking requests and parse
real-looking responses, but no network call is made.

---

## Contents

- [Quick start](#quick-start)
- [API](#api)
- [Architecture](#architecture) — components, payment flow, [database schema](#database-schema)
- [Engineering decisions](#engineering-decisions) — including [why RabbitMQ](#why-rabbitmq)
- [Project structure](#project-structure)
- [Quality and CI](#quality-and-ci)
- [Known limitations](#known-limitations)

---

## Quick start

Requirements: Docker with Compose and `make`. PHP and Composer run only inside the containers.

```bash
git clone https://github.com/godscreature/symfony-payment-processor.git sps && cd sps
make init        # build the image, start all containers, composer install, run migrations
```

| Service | Address |
|---|---|
| API | http://localhost:8080/api/v1 |
| Swagger UI | http://localhost:8080/api/doc |
| RabbitMQ UI | http://localhost:15672 (guest / guest) |
| PostgreSQL | localhost:5432 (app / app, databases `app` and `app_test`) |
| Redis | localhost:6379 |

The `worker` container starts with the others and consumes both queues.

| Command | What it does |
|---|---|
| `make up` / `make stop` | Start / stop the containers |
| `make down` | Stop and remove the containers (data volumes are kept) |
| `make test` | PHPUnit (creates and migrates the test database first) |
| `make stan` | PHPStan level 8 |
| `make cs-fix` / `make cs-check` | Fix / check code style (PHP-CS-Fixer + PHP_CodeSniffer) |
| `make check` | cs-check + stan + test |
| `make worker-logs` | Follow what the worker processes |
| `make messenger-failed` / `make messenger-retry` | Inspect / retry messages in the dead letter queue |
| `make help` | Every command |

---

## API

All endpoints live under `/api/v1`. The caller identifies itself with an `X-User-Id` header (a UUID,
standing in for an API token); a customer can only see and pay their own orders.
Errors are always `application/problem+json`:

```json
{ "status": 422, "title": "Validation Failed", "detail": "The request contains invalid data.",
  "violations": [{ "propertyPath": "items[0].quantity", "message": "This value should be positive." }] }
```

| Method | Path | Purpose | Notes |
|---|---|---|---|
| `POST` | `/orders` | Create an order | Rate limit 20/min |
| `GET` | `/orders` | The caller's orders | `?status=&page=&limit=` (limit ≤ 100) |
| `GET` | `/orders/{id}` | Order details | Cached in Redis |
| `POST` | `/orders/{id}/pay` | Pay an order | `Idempotency-Key` required, rate limit 10/min |
| `POST` | `/orders/{id}/report` | Queue a financial report | `202 Accepted`, rate limit 10/min |

Money is always an integer in minor units: `1999` means 19.99.

### curl examples

```bash
API=http://localhost:8080/api/v1
USER_ID=0190f7d2-1a2b-7c3d-8e4f-5a6b7c8d9e0f

# Create an order (201)
ORDER_ID=$(curl -s -X POST $API/orders -H 'Content-Type: application/json' -d '{
  "customerId": "'$USER_ID'",
  "currency": "UAH",
  "items": [
    { "productId": "0190f7d2-7c4e-7a3b-9f1e-2d4c5b6a7e8f", "quantity": 2, "unitPrice": 1999 },
    { "productId": "0190f7d2-7c4e-7a3b-9f1e-2d4c5b6a7e90", "quantity": 1, "unitPrice": 500 }
  ]
}' | jq -r .id)

# Order details (200); another X-User-Id gets 403, none gets 401
curl -s $API/orders/$ORDER_ID -H "X-User-Id: $USER_ID" | jq

# The caller's orders, newest first
curl -s "$API/orders?status=NEW&page=1&limit=20" -H "X-User-Id: $USER_ID" | jq

# Pay (200, Idempotent-Replayed: false)
KEY=$(uuidgen)
curl -si -X POST $API/orders/$ORDER_ID/pay -H "X-User-Id: $USER_ID" -H "Idempotency-Key: $KEY"

# Same request again: the stored response is replayed, nothing is charged (200, Idempotent-Replayed: true)
curl -si -X POST $API/orders/$ORDER_ID/pay -H "X-User-Id: $USER_ID" -H "Idempotency-Key: $KEY"

# A new key for an order that is already paid: 409 Conflict
curl -s -X POST $API/orders/$ORDER_ID/pay -H "X-User-Id: $USER_ID" -H "Idempotency-Key: $(uuidgen)" | jq

# Queue a report (202); the worker generates it in the background
curl -s -X POST $API/orders/$ORDER_ID/report -H "X-User-Id: $USER_ID" | jq
make worker-logs   # "Payment receipt sent ..." and "Report generated ..."
```

---

## Architecture

```mermaid
flowchart LR
    client([Client]) -->|HTTP + X-User-Id| nginx[nginx]
    nginx --> api

    subgraph api[Symfony API — php-fpm]
        direction TB
        ctrl[Thin controllers<br/>DTO validation · rate limit · OrderVoter]
        svc[OrderService<br/>transactions]
        pay[PaymentProcessor<br/>strategy]
        gw[Monobank / Stripe<br/>adapters]
        repo[CachedOrderRepository<br/>decorator]
        ctrl --> svc --> pay --> gw
        ctrl --> repo
        svc --> repo
    end

    api -->|SELECT … FOR UPDATE| pg[(PostgreSQL)]
    api -->|idempotency keys · cache · rate limits| redis[(Redis)]
    api -->|OrderPaidMessage| q1[[orders_high_priority]]
    api -->|GenerateOrderReportMessage| q2[[reports_low_priority]]

    subgraph rabbit[RabbitMQ]
        q1
        q2
    end

    q1 --> worker[worker<br/>messenger:consume]
    q2 --> worker
    worker -->|after 3 retries: 1 s · 2 s · 4 s| dlq[(failed — PostgreSQL)]
```

### Payment flow

```mermaid
sequenceDiagram
    autonumber
    participant C as Client
    participant A as PayOrderController
    participant R as Redis
    participant S as OrderService
    participant DB as PostgreSQL
    participant G as Gateway
    participant Q as orders_high_priority

    C->>A: POST /orders/{id}/pay, Idempotency-Key
    A->>A: auth (X-User-Id) · OrderVoter ORDER_PAY
    A->>R: SET idempotency:{key} IN_PROGRESS NX EX 30
    alt key already COMPLETED for this user and order
        R-->>A: stored response
        A-->>C: 200, Idempotent-Replayed: true
    else key IN_PROGRESS
        A-->>C: 409 Conflict
    else key acquired
        A->>S: pay(orderId)
        S->>DB: BEGIN · SELECT … FOR UPDATE (refresh)
        alt status is not NEW
            S-->>A: OrderNotPayableException
            A->>R: release key
            A-->>C: 409 Conflict
        else status NEW
            S->>G: charge(order)
            G-->>S: transactionId
            S->>DB: status = PAID · COMMIT
            S->>R: drop cached order
            S->>Q: OrderPaidMessage
            S-->>A: paid order
            A->>R: SET idempotency:{key} COMPLETED EX 24h
            A-->>C: 200, Idempotent-Replayed: false
        end
    end
```

### Database schema

```mermaid
erDiagram
    orders ||--|{ order_items : "has lines"

    orders {
        uuid id PK "UUID v7, time-ordered"
        uuid customer_id "indexed"
        varchar status "NEW, PAID or CANCELLED; indexed"
        varchar currency "UAH, USD or EUR"
        bigint total_amount "minor units"
        int version "optimistic lock"
        varchar payment_gateway "monobank or stripe; null until paid"
        varchar payment_transaction_id "provider id; null until paid"
        timestamp paid_at "null until paid"
        timestamp created_at "indexed"
        timestamp updated_at
    }

    order_items {
        uuid id PK "UUID v7"
        uuid order_id FK "ON DELETE CASCADE; indexed"
        uuid product_id
        int quantity
        int unit_price "minor units"
    }

    messenger_messages {
        bigint id PK
        varchar queue_name "failed"
        text body "serialized message"
        text headers
        timestamp created_at
        timestamp available_at
        timestamp delivered_at
    }
```

| Index | Serves |
|---|---|
| `orders (customer_id)` | `GET /orders`: a customer's own orders |
| `orders (status)` | the `?status=` filter |
| `orders (created_at)` | newest-first ordering, reports by period |
| `order_items (order_id)` | loading an order's lines; backs the foreign key |
| `messenger_messages (queue_name, available_at, delivered_at, id)` | Messenger fetching the next failed message |

- **UUID v7 keys** are generated in PHP, so an order has its id before the insert, and they are ordered by time,
  so inserts append to the primary-key index instead of scattering across it like random UUIDs.
- **Money columns are integers** (`bigint` for the total) in minor units: exact arithmetic, no rounding.
- **`orders` is the table name** because `order` is a reserved word in SQL.
- `messenger_messages` holds only the dead letter queue; live messages travel through RabbitMQ.
- The list query filters by customer and sorts by date. Single-column indexes are what the specification asks
  for; at scale a composite `(customer_id, created_at)` index would serve it better
  ([docs/tech_debt/README.md](docs/tech_debt/README.md)).

---

## Engineering decisions

The full reasoning for each decision is in [docs/decisions/README.md](docs/decisions/README.md).

### Layered Symfony architecture, not DDD

The service has one bounded context and a handful of use cases. A classic Symfony layout (controllers,
DTOs, services, repositories, entities) keeps every rule in one obvious place, while SOLID boundaries and a
few deliberate patterns cover the parts that need them. A hexagonal/DDD split would add mapping layers
without adding safety at this size.

### Concurrency control

- **Pessimistic locking for payment.** The order row is locked with `SELECT … FOR UPDATE` from the status
  check to the commit, so two parallel payments run one after another and the second sees `PAID`.
  The locked query also *refreshes* an entity Doctrine already holds in memory; a plain locked `find()`
  would lock the row but keep stale data and could charge twice
  ([ADR 003](docs/decisions/003_refresh_row_under_pessimistic_lock.md)).
- **Optimistic locking** (`#[ORM\Version]`) on `Order` rejects any other stale write.
- Verified with real parallel requests: five payments of one order with different keys → one `200`, four `409`.

### Idempotency

`Idempotency-Key` is stored in Redis as `idempotency:{key}`:

- `SET NX` makes the first request the only one that runs; a parallel duplicate gets `409`.
- `IN_PROGRESS` expires after 30 s, so a crashed request does not block the key forever.
- `COMPLETED` keeps the status and body for 24 h; a retry gets the same answer with `Idempotent-Replayed: true`.
- The key is scoped to *user and order*: reusing it elsewhere is `422`, never someone else's response
  ([ADR 002](docs/decisions/002_idempotency_key_scoped_to_user_and_order.md)).
- The response is stored only *after* the database commit, so Redis never claims a payment the database
  does not have ([ADR 001](docs/decisions/001_idempotency_saved_after_commit.md)).
- Failed requests release the key (a Lua compare-and-delete) so the client can retry.

### Strategy + Adapter for payment providers

`PaymentGatewayInterface` is auto-tagged; `PaymentProcessor` receives all gateways through
`#[AutowireIterator]` and picks the one that supports the order's currency (Monobank: UAH, Stripe: USD, EUR).
Each gateway is an adapter: it translates the order into the provider's format (kopecks and ISO 4217 code
`980` for Monobank, cents and a lowercase code for Stripe) and the provider's response into `PaymentResultDto`.
A new provider is one new class.

### Decorator cache

`CachedOrderRepository` decorates `OrderRepositoryInterface` (`#[AsDecorator]`) and serves `GET /orders/{id}`
from a tag-aware Redis pool. A Doctrine listener drops the entry on every update; `OrderService::pay()` drops
it again after commit, closing the window in which a parallel read could re-cache the old row
([ADR 004](docs/decisions/004_order_cache_invalidated_twice.md)). Locked reads and lists bypass the cache.

### Why RabbitMQ

Receipts and reports must survive crashes and must not slow down the API, so they go through a message broker
rather than being done inside the HTTP request.

- **Delivery guarantees.** Queues and exchanges are durable and messages are published as persistent, so they
  survive a broker restart. A message is acknowledged only after its handler succeeds; if a worker dies mid-way,
  RabbitMQ hands the message to another worker.
- **Isolation by routing.** Each workload gets its own exchange and queue (see Bulkhead below), and each queue
  can get its own number of workers, without any code in the application.
- **Retries without sleeping workers.** A failed message waits in a delay queue with a TTL and is dead-lettered
  back to its exchange when the TTL expires; the worker is free to process other messages meanwhile.
- **Visibility.** The management UI (port 15672) shows queue depth, rates and consumers.

Alternatives considered:
- **Redis** (lists or streams) is already here, but as a cache and for short-lived keys. Putting durable jobs
  next to cache entries would tie their safety to cache settings such as eviction and persistence.
- **A PostgreSQL table** (Symfony's Doctrine transport) needs no extra service, but workers poll it, and the load
  lands on the same database that handles payments. It is used here only for the dead letter queue, which is
  tiny and has to be listable.
- **Kafka** is a distributed log for event streaming and replay; for a work queue of this size it adds
  operational weight without a matching benefit.

### Bulkhead queues

Receipts (`OrderPaidMessage`) and reports (`GenerateOrderReportMessage`) go to separate exchanges and queues,
`orders_high_priority` and `reports_low_priority`, so a burst of slow reports can never delay payment
notifications. Both use exponential backoff: 3 retries after about 1 s, 2 s and 4 s, with ±10 % random jitter
so messages that failed together do not all retry at the same moment. Messages that still fail land in the
`failed` transport in PostgreSQL, where `make messenger-failed` lists them and `make messenger-retry` replays
them. A handler that cannot ever succeed (for example, the order no longer exists) throws
`UnrecoverableMessageHandlingException` and skips the retries.

The receipt is queued only after the payment commits. If the broker is down at that moment, the payment still
stands and the error is logged as `critical`, rather than failing a request whose money is already taken.

### Money

Amounts are integers in minor units everywhere: entity, DTOs, messages and the database (`BIGINT`).
No floats, no rounding. Upper limits on quantity and unit price keep `quantity × unitPrice` far from overflow.

### Errors, security, rate limiting

- `JsonExceptionListener` turns every exception into RFC 9457 problem details. Domain exceptions declare their
  status with `#[WithHttpStatus]`, so the domain does not depend on HTTP classes.
- `X-User-Id` authenticator (stateless firewall) plus `OrderVoter` (`ORDER_VIEW`, `ORDER_PAY`): `401` without
  a user, `403` for another customer's order.
- `#[RateLimit]` on controllers, backed by Redis, is checked before the body is parsed, so invalid requests
  count too ([ADR 005](docs/decisions/005_rate_limit_before_payload_parsing.md)). Behind a load balancer,
  set `TRUSTED_PROXIES` so the limit applies to the real client IP.

---

## Project structure

```text
src/
├── Attribute/        #[RateLimit]
├── Controller/       Thin controllers: create, list, get, pay, report
├── Dto/              Readonly request/response DTOs (Order/, Error/)
├── Entity/           Order (with #[ORM\Version]), OrderItem
├── Enum/             OrderStatus, Currency, PaymentGateway
├── EventListener/    JSON errors, rate limiting, cache invalidation
├── Exception/        Domain exceptions with #[WithHttpStatus]
├── Http/             ProblemResponse
├── Message/          OrderPaidMessage, GenerateOrderReportMessage
├── MessageHandler/   Their handlers
├── Payment/          Gateway interface, Monobank/Stripe adapters, PaymentProcessor
├── Repository/       Interface, Doctrine repository, cache decorator
├── Security/         X-User-Id authenticator, ApiUser, OrderVoter
└── Service/          OrderService, IdempotencyService
tests/                Unit and integration tests (PHPUnit, in-memory queues)
docs/                 Architecture decisions, tech debt, plans
```

---

## Quality and CI

- **Tests:** 66 tests — unit (payment strategy, voter, handlers, broker outage) and integration (every endpoint,
  idempotency replay and conflicts, cache and invalidation, queue routing, rate limits, client IP behind proxies).
  Each test runs in a rolled-back transaction (`dama/doctrine-test-bundle`); queues are in-memory.
- **Static analysis:** PHPStan level 8 with the Symfony, Doctrine and PHPUnit extensions.
- **Style:** PHP-CS-Fixer (PSR-12 + Symfony, strict types, no Yoda) and PHP_CodeSniffer
  (120-character lines, no assignment in conditions).
- **CI:** [.github/workflows/ci.yml](.github/workflows/ci.yml) runs all of the above on every push and pull
  request to `main`, with PostgreSQL 16 and Redis as service containers.

---

## Known limitations

Tracked with impact and next steps in [docs/tech_debt/README.md](docs/tech_debt/README.md). The main ones:

- The gateway charge cannot be part of the database transaction: if the commit fails after a successful
  charge, money is taken and the order stays `NEW`. An outbox or a reconciliation job would fix this.
- Likewise, a receipt is lost (and logged) if RabbitMQ is down right after a payment commits.
- `POST /orders` takes `customerId` from the body and needs no authentication.
- Payment is synchronous; there are no provider webhooks.
