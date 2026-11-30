# Plans

Work against [docs/specification.md](../specification.md), in order. Update the status when a step starts or ends;
remove finished steps once nobody needs the history (git keeps it).

Last updated: 2026-11-30

| Step | Scope | Status |
|---|---|---|
| 1 | Docker, Symfony 7.4 skeleton, packages, Makefile, quality tools | Done (2026-11-23) |
| 2 | `POST /api/v1/orders`: entities, migration, DTOs, transactional service, Redis rate limit, JSON errors | Done (2026-11-24) |
| 3 | `POST /api/v1/orders/{id}/pay` and `GET /api/v1/orders/{id}`: X-User-Id auth, OrderVoter, Redis idempotency, pessimistic lock, payment gateways, cache decorator | Done (2026-11-27) |
| — | Claude setup: CLAUDE.md, settings, safety hook, knowledge map | Done (2026-11-27) |
| — | `GET /api/v1/orders` (not in the specification): the current user's orders, status filter, pages of up to 100, summaries without line items | Done (2026-11-27) |
| 4 | Messenger + RabbitMQ (Bulkhead): `OrderPaidMessage` to `orders_high_priority` after payment, `POST /api/v1/orders/{id}/report` to `reports_low_priority`, retry 3 × 1000 ms × 2, `failed` transport in PostgreSQL, `worker` container | Done (2026-11-30) |
| 5 | `README.md`: overview, decisions, Mermaid diagrams, quick start via `make`, curl examples incl. idempotency | Done (2026-11-30) |
| 6 | GitHub Actions: CS-Fixer, CodeSniffer, PHPStan, PHPUnit on every push and PR to `main` | Done (2026-11-30), not yet run on GitHub |

Next candidates (not in the specification):
- The high-impact items in [docs/tech_debt/README.md](../tech_debt/README.md): outbox, auth on `POST /api/v1/orders`.
- Provider webhooks with HMAC signature checks, if payment becomes asynchronous.
