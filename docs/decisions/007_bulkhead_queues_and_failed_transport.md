# 007. Bulkhead queues, failed messages in PostgreSQL, receipt sent after commit

Date: 2026-11-30 · Status: Accepted

## Context

Two kinds of background work: payment receipts (small, time-sensitive) and order reports (potentially slow).
On one shared queue, a burst of reports would delay receipts. Messages that keep failing must not be lost,
and an operator must be able to list and replay them. The receipt must never go out for a payment that was
rolled back.

## Decision

- [config/packages/messenger.yaml](../../config/packages/messenger.yaml): two AMQP transports with their own
  exchange and queue, `orders_high_priority` (`OrderPaidMessage`) and `reports_low_priority`
  (`GenerateOrderReportMessage`). Both retry 3 times with exponential backoff (1 s, 2 s, 4 s) and ±10 % jitter,
  so messages that failed together do not retry in lockstep.
- The failure transport is Doctrine (`messenger_messages` table), not a RabbitMQ queue: the AMQP transport
  cannot list messages, so `messenger:failed:show` (`make messenger-failed`) would not work on it.
- [src/Service/OrderService.php](../../src/Service/OrderService.php) dispatches `OrderPaidMessage` after the
  transaction commits. A broker error at that point is logged as `critical` instead of failing the request,
  because the money is already taken and a 500 would make the client pay again.
- Handlers throw `UnrecoverableMessageHandlingException` when retrying cannot help (missing order).

## Consequences

- Reports cannot starve receipts; each queue can get its own workers later.
- Failed messages are visible and replayable from the database.
- A receipt can be lost if RabbitMQ is down right after a commit; tracked in
  [docs/tech_debt/README.md](../tech_debt/README.md) (transactional outbox).
