<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Sent to the reports_low_priority queue by POST /api/v1/orders/{id}/report.
 */
final readonly class GenerateOrderReportMessage
{
    public function __construct(
        public string $orderId,
        /** Id of the user who asked for the report. */
        public string $requestedBy,
        public \DateTimeImmutable $requestedAt,
    ) {
    }
}
