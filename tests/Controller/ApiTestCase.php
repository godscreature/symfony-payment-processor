<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\Order\CreateOrderRequestDto;
use App\Dto\Order\OrderItemRequestDto;
use App\Enum\Currency;
use App\Service\OrderService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

abstract class ApiTestCase extends WebTestCase
{
    protected const string OWNER_ID = '0190f7d2-1a2b-7c3d-8e4f-5a6b7c8d9e0f';
    protected const string OTHER_USER_ID = '0190f7d2-9999-7c3d-8e4f-5a6b7c8d9e0f';
    protected const string PRODUCT_ID = '0190f7d2-7c4e-7a3b-9f1e-2d4c5b6a7e8f';
    /** 2 × 1999 */
    protected const int ORDER_TOTAL = 3998;

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        // Limiter state lives in Redis and survives between tests, so start each test from zero.
        self::getContainer()->get('limiter.create_order')->create('127.0.0.1')->reset();
        self::getContainer()->get('limiter.pay_order')->create('127.0.0.1')->reset();
        self::getContainer()->get('limiter.report_order')->create('127.0.0.1')->reset();
    }

    /**
     * Messages the last request sent to a queue. Tests use in-memory transports
     * (config/packages/test/messenger.yaml), and every request gets a fresh kernel, so this
     * returns only what the most recent request dispatched.
     *
     * @return list<object>
     */
    protected function sentMessages(string $transport): array
    {
        $inMemory = self::getContainer()->get('messenger.transport.'.$transport);
        self::assertInstanceOf(InMemoryTransport::class, $inMemory);

        $messages = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $inMemory->getSent());

        return array_values($messages);
    }

    protected function createOrder(Currency $currency = Currency::UAH, string $customerId = self::OWNER_ID): Uuid
    {
        $items = [new OrderItemRequestDto(self::PRODUCT_ID, 2, 1999)];
        $request = new CreateOrderRequestDto($customerId, $currency->value, $items);

        return self::getContainer()->get(OrderService::class)->create($request)->getId();
    }

    /**
     * @param array<string, string> $headers header name => value
     */
    protected function request(string $method, string $uri, array $headers = []): void
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $this->client->request($method, $uri, server: $server);
    }

    /**
     * @return array<string, mixed>
     */
    protected function responseData(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /* @var array<string, mixed> $data */
        return $data;
    }
}
