<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Message\OrderPaidMessage;
use App\MessageHandler\OrderPaidMessageHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderPaidMessageHandlerTest extends TestCase
{
    public function testLogsReceiptForTheCustomer(): void
    {
        $log = new TestHandler();
        $handler = new OrderPaidMessageHandler(new Logger('test', [$log]));

        $handler(new OrderPaidMessage(
            orderId: '01a20988-c8ac-7c53-9363-1de20cc76e82',
            customerId: '0190f7d2-1a2b-7c3d-8e4f-5a6b7c8d9e0f',
            totalAmount: 4498,
            currency: 'UAH',
            paidAt: new \DateTimeImmutable('2026-11-30T10:00:00+00:00'),
        ));

        self::assertTrue($log->hasRecordThatPasses(
            static fn ($record): bool => $record->level === Level::Info
                && $record->context['orderId'] === '01a20988-c8ac-7c53-9363-1de20cc76e82'
                && $record->context['customerId'] === '0190f7d2-1a2b-7c3d-8e4f-5a6b7c8d9e0f'
                && $record->context['amount'] === '44.98'
                && $record->context['currency'] === 'UAH'
                && $record->context['paidAt'] === '2026-11-30T10:00:00+00:00',
            Level::Info,
        ));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function amounts(): iterable
    {
        yield 'whole and fraction' => [4498, '44.98'];
        yield 'leading zero in cents' => [1205, '12.05'];
        yield 'less than one unit' => [7, '0.07'];
        yield 'large amount' => [100_000_000_000_000, '1000000000000.00'];
    }

    #[DataProvider('amounts')]
    public function testFormatsMinorUnitsWithoutFloatRounding(int $minorUnits, string $expected): void
    {
        self::assertSame($expected, OrderPaidMessageHandler::formatAmount($minorUnits));
    }
}
