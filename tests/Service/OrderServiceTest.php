<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Order;
use App\Enum\Currency;
use App\Enum\OrderStatus;
use App\EventListener\OrderCacheInvalidator;
use App\Message\OrderPaidMessage;
use App\Payment\Gateway\MonobankGateway;
use App\Payment\PaymentProcessor;
use App\Repository\OrderRepositoryInterface;
use App\Service\OrderService;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class OrderServiceTest extends TestCase
{
    private Order $order;
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->order = new Order(Uuid::v7(), Currency::UAH);
        $this->order->addItem(Uuid::v7(), 1, 2500);
        $this->log = new TestHandler();
    }

    public function testQueuesReceiptAfterPayment(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(fn (object $message): bool => $message instanceof OrderPaidMessage
                && $message->orderId === $this->order->getId()->toRfc4122()
                && $message->totalAmount === 2500))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $paid = $this->service($bus)->pay($this->order->getId());

        self::assertSame(OrderStatus::PAID, $paid->getStatus());
    }

    public function testBrokerOutageDoesNotFailACommittedPayment(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new TransportException('Connection refused'));

        $paid = $this->service($bus)->pay($this->order->getId());

        // The money is taken and the order is PAID; the lost receipt is reported, not thrown.
        self::assertSame(OrderStatus::PAID, $paid->getStatus());
        self::assertTrue($this->log->hasCriticalThatContains('Could not queue OrderPaidMessage'));
    }

    private function service(MessageBusInterface $bus): OrderService
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $operation): mixed => $operation($entityManager),
        );

        $orders = $this->createStub(OrderRepositoryInterface::class);
        $orders->method('findForUpdate')->willReturn($this->order);

        return new OrderService(
            $entityManager,
            $orders,
            new PaymentProcessor([new MonobankGateway()]),
            new OrderCacheInvalidator($this->createStub(TagAwareCacheInterface::class)),
            $bus,
            new Logger('test', [$this->log]),
        );
    }
}
