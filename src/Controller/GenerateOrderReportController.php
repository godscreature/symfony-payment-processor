<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\RateLimit;
use App\Dto\Error\ErrorResponseDto;
use App\Dto\Order\ReportQueuedResponseDto;
use App\Exception\OrderNotFoundException;
use App\Message\GenerateOrderReportMessage;
use App\Repository\OrderRepositoryInterface;
use App\Security\ApiUser;
use App\Security\OrderVoter;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[OA\Tag(name: 'Orders')]
final class GenerateOrderReportController extends AbstractController
{
    private const int BROKER_RETRY_AFTER = 30;

    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        '/api/v1/orders/{id}/report',
        name: 'api_orders_report',
        requirements: ['id' => Requirement::UUID],
        methods: ['POST'],
    )]
    #[RateLimit('report_order')]
    #[IsGranted('IS_AUTHENTICATED')]
    #[Security(name: 'UserId')]
    #[OA\Post(
        description: 'Queues a financial summary of the order in the low-priority queue (reports_low_priority) '
            .'and answers at once; a worker generates the report in the background. '
            .'Every response carries X-RateLimit-Limit and X-RateLimit-Remaining '
            .'(10 requests per minute per client IP).',
    )]
    #[OA\Response(
        response: Response::HTTP_ACCEPTED,
        description: 'Report queued',
        headers: [
            new OA\Header(ref: '#/components/headers/X-RateLimit-Limit', header: 'X-RateLimit-Limit'),
            new OA\Header(ref: '#/components/headers/X-RateLimit-Remaining', header: 'X-RateLimit-Remaining'),
        ],
        content: new OA\JsonContent(ref: new Model(type: ReportQueuedResponseDto::class)),
    )]
    #[OA\Response(ref: '#/components/responses/Unauthorized', response: Response::HTTP_UNAUTHORIZED)]
    #[OA\Response(ref: '#/components/responses/Forbidden', response: Response::HTTP_FORBIDDEN)]
    #[OA\Response(ref: '#/components/responses/NotFound', response: Response::HTTP_NOT_FOUND)]
    #[OA\Response(
        response: Response::HTTP_TOO_MANY_REQUESTS,
        description: 'Rate limit exceeded (10 requests per minute per client IP)',
        headers: [
            new OA\Header(ref: '#/components/headers/Retry-After', header: 'Retry-After'),
            new OA\Header(ref: '#/components/headers/X-RateLimit-Limit', header: 'X-RateLimit-Limit'),
            new OA\Header(ref: '#/components/headers/X-RateLimit-Remaining', header: 'X-RateLimit-Remaining'),
        ],
        content: new OA\JsonContent(ref: new Model(type: ErrorResponseDto::class)),
    )]
    #[OA\Response(
        response: Response::HTTP_SERVICE_UNAVAILABLE,
        description: 'The message broker is unavailable; retry later',
        headers: [new OA\Header(ref: '#/components/headers/Retry-After', header: 'Retry-After')],
        content: new OA\JsonContent(
            ref: new Model(type: ErrorResponseDto::class),
            example: [
                'status' => 503,
                'title' => 'Service Unavailable',
                'detail' => 'The report queue is unavailable. Please retry later.',
                'violations' => [],
            ],
        ),
    )]
    public function __invoke(Uuid $id, #[CurrentUser] ApiUser $user): JsonResponse
    {
        $order = $this->orders->findById($id) ?? throw OrderNotFoundException::withId($id);
        $this->denyAccessUnlessGranted(OrderVoter::VIEW, $order);

        $message = new GenerateOrderReportMessage(
            $id->toRfc4122(),
            $user->getUserIdentifier(),
            new \DateTimeImmutable(),
        );

        try {
            $this->messageBus->dispatch($message);
        } catch (MessengerException $exception) {
            throw new ServiceUnavailableHttpException(
                self::BROKER_RETRY_AFTER,
                'The report queue is unavailable. Please retry later.',
                $exception,
            );
        }

        return $this->json(ReportQueuedResponseDto::fromMessage($message), Response::HTTP_ACCEPTED);
    }
}
