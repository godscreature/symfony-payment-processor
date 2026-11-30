<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\OrderItem;
use App\Message\GenerateOrderReportMessage;
use App\Repository\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\Uuid;

/**
 * Builds a financial summary of one order. Simulated: the aggregated figures are logged;
 * a real implementation would render a PDF/CSV and store or e-mail it.
 */
#[AsMessageHandler]
final readonly class GenerateOrderReportMessageHandler
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{orderId: string, status: string, currency: string, lines: int, units: int, total: int}
     */
    public function __invoke(GenerateOrderReportMessage $message): array
    {
        $order = $this->orders->findById(Uuid::fromString($message->orderId))
            // Retrying cannot make a missing order appear: go straight to the failed queue.
            ?? throw new UnrecoverableMessageHandlingException(\sprintf('Order %s not found.', $message->orderId));

        $items = $order->getItems()->toArray();
        $report = [
            'orderId' => $message->orderId,
            'status' => $order->getStatus()->value,
            'currency' => $order->getCurrency()->value,
            'lines' => \count($items),
            'units' => array_sum(array_map(static fn (OrderItem $item): int => $item->getQuantity(), $items)),
            'total' => $order->getTotalAmount(),
        ];

        $this->logger->info('Report generated for order {orderId}, requested by {requestedBy}', $report + [
            'requestedBy' => $message->requestedBy,
            'requestedAt' => $message->requestedAt->format(\DateTimeInterface::ATOM),
        ]);

        return $report;
    }
}
