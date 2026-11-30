<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\Order;

/**
 * Sent to the orders_high_priority queue after a payment is committed.
 * Holds plain values, not the entity: it is serialized into RabbitMQ.
 */
final readonly class OrderPaidMessage
{
    public function __construct(
        public string $orderId,
        public string $customerId,
        /** Paid amount in minor units (kopecks / cents). */
        public int $totalAmount,
        public string $currency,
        public \DateTimeImmutable $paidAt,
    ) {
    }

    public static function fromOrder(Order $order): self
    {
        return new self(
            orderId: $order->getId()->toRfc4122(),
            customerId: $order->getCustomerId()->toRfc4122(),
            totalAmount: $order->getTotalAmount(),
            currency: $order->getCurrency()->value,
            paidAt: $order->getPaidAt() ?? throw new \LogicException('Order is not paid.'),
        );
    }
}
