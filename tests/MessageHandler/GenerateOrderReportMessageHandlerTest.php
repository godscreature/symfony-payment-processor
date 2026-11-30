<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Order;
use App\Enum\Currency;
use App\Message\GenerateOrderReportMessage;
use App\MessageHandler\GenerateOrderReportMessageHandler;
use App\Repository\OrderRepositoryInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Uid\Uuid;

final class GenerateOrderReportMessageHandlerTest extends TestCase
{
    public function testAggregatesOrderAndLogsReport(): void
    {
        $order = new Order(Uuid::v7(), Currency::EUR);
        $order->addItem(Uuid::v7(), 2, 1500);
        $order->addItem(Uuid::v7(), 3, 100);

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findById')->willReturn($order);
        $log = new TestHandler();

        $handler = new GenerateOrderReportMessageHandler($orders, new Logger('test', [$log]));
        $report = $handler($this->message($order->getId()));

        self::assertSame([
            'orderId' => $order->getId()->toRfc4122(),
            'status' => 'NEW',
            'currency' => 'EUR',
            'lines' => 2,
            'units' => 5,
            'total' => 2 * 1500 + 3 * 100,
        ], $report);
        self::assertTrue($log->hasInfoThatContains('Report generated for order'));
    }

    public function testMissingOrderIsNotRetried(): void
    {
        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findById')->willReturn(null);
        $handler = new GenerateOrderReportMessageHandler($orders, new NullLogger());

        // Unrecoverable: Messenger skips the retries and moves the message to the failed queue.
        $this->expectException(UnrecoverableMessageHandlingException::class);

        $handler($this->message(Uuid::v7()));
    }

    private function message(Uuid $orderId): GenerateOrderReportMessage
    {
        return new GenerateOrderReportMessage(
            $orderId->toRfc4122(),
            '0190f7d2-1a2b-7c3d-8e4f-5a6b7c8d9e0f',
            new \DateTimeImmutable(),
        );
    }
}
