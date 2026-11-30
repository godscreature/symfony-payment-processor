<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Message\GenerateOrderReportMessage;
use Symfony\Component\Uid\Uuid;

final class GenerateOrderReportControllerTest extends ApiTestCase
{
    public function testQueuesReportInLowPriorityQueue(): void
    {
        $orderId = $this->createOrder();

        $this->report($orderId, self::OWNER_ID);

        self::assertResponseStatusCodeSame(202);
        self::assertResponseHeaderSame('X-RateLimit-Limit', '10');
        $data = $this->responseData();
        self::assertSame('queued', $data['status']);
        self::assertSame($orderId->toRfc4122(), $data['orderId']);
        self::assertSame('reports_low_priority', $data['queue']);
        self::assertIsString($data['requestedAt']);

        $messages = $this->sentMessages('reports_low_priority');
        self::assertCount(1, $messages);
        self::assertInstanceOf(GenerateOrderReportMessage::class, $messages[0]);
        self::assertSame($orderId->toRfc4122(), $messages[0]->orderId);
        self::assertSame(self::OWNER_ID, $messages[0]->requestedBy);
        // Bulkhead: reports never go to the payment queue.
        self::assertSame([], $this->sentMessages('orders_high_priority'));
    }

    public function testOtherCustomerGets403AndNothingIsQueued(): void
    {
        $this->report($this->createOrder(), self::OTHER_USER_ID);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sentMessages('reports_low_priority'));
    }

    public function testRequiresUserHeader(): void
    {
        $this->request('POST', $this->reportUrl($this->createOrder()));

        self::assertResponseStatusCodeSame(401);
    }

    public function testUnknownOrderGets404(): void
    {
        $this->report(Uuid::v7(), self::OWNER_ID);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->sentMessages('reports_low_priority'));
    }

    private function report(Uuid $orderId, string $userId): void
    {
        $this->request('POST', $this->reportUrl($orderId), ['X-User-Id' => $userId]);
    }

    private function reportUrl(Uuid $orderId): string
    {
        return '/api/v1/orders/'.$orderId->toRfc4122().'/report';
    }
}
