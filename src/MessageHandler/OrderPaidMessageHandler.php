<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OrderPaidMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the payment receipt to the customer. Simulated: a real implementation
 * would call a mailer or an SMS gateway here.
 */
#[AsMessageHandler]
final readonly class OrderPaidMessageHandler
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(OrderPaidMessage $message): void
    {
        $this->logger->info('Payment receipt sent to customer {customerId} for order {orderId}: {amount} {currency}', [
            'orderId' => $message->orderId,
            'customerId' => $message->customerId,
            'amount' => self::formatAmount($message->totalAmount),
            'currency' => $message->currency,
            'paidAt' => $message->paidAt->format(\DateTimeInterface::ATOM),
        ]);
    }

    /**
     * 4498 minor units → "44.98". Integer maths only: no float rounding on money.
     */
    public static function formatAmount(int $minorUnits): string
    {
        return \sprintf('%d.%02d', intdiv($minorUnits, 100), $minorUnits % 100);
    }
}
