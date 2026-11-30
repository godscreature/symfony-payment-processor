<?php

declare(strict_types=1);

namespace App\Dto\Order;

use App\Message\GenerateOrderReportMessage;
use OpenApi\Attributes as OA;

/**
 * Body of 202 Accepted: the report is queued, not generated yet.
 */
final readonly class ReportQueuedResponseDto
{
    public const string QUEUE = 'reports_low_priority';

    public function __construct(
        #[OA\Property(example: 'queued')]
        public string $status,
        #[OA\Property(format: 'uuid')]
        public string $orderId,
        #[OA\Property(example: self::QUEUE)]
        public string $queue,
        #[OA\Property(format: 'date-time')]
        public string $requestedAt,
    ) {
    }

    public static function fromMessage(GenerateOrderReportMessage $message): self
    {
        return new self(
            status: 'queued',
            orderId: $message->orderId,
            queue: self::QUEUE,
            requestedAt: $message->requestedAt->format(\DateTimeInterface::ATOM),
        );
    }
}
