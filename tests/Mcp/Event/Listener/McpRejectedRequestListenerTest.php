<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Event\Listener;

use AnzuSystems\CommonBundle\Domain\User\CurrentAnzuUserProvider;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\RateLimiter\ApiLogRecordLimiter;
use AnzuSystems\CommonBundle\Mcp\Event\Listener\McpRejectedRequestListener;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogCollectorFactory;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Security\StaticMcpConnectionProvider;
use AnzuSystems\Contracts\AnzuApp;
use AnzuSystems\Contracts\Entity\AnzuUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class McpRejectedRequestListenerTest extends TestCase
{
    private const string SERVER_NAME = 'default';
    private const string OTHER_ROUTE = 'app_other';
    private const int USER_ID = 7;
    private const int OTHER_USER_ID = 8;
    private const int CONNECTION_ID = 12;

    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new InMemoryTransport();
    }

    /**
     * @dataProvider responseProvider
     */
    public function testRejectedResponseOfTheMcpRouteIsWritten(
        int $statusCode,
        string $route,
        int $requestType,
        ?ApiLogEvent $expectedEvent,
        ?ApiLogOutcome $expectedOutcome,
    ): void {
        $this->dispatch(userId: self::USER_ID, statusCode: $statusCode, route: $route, requestType: $requestType);

        $records = ApiLogCollectorFactory::getSentRecords($this->transport);
        if (null === $expectedEvent) {
            self::assertSame([], $records);

            return;
        }
        self::assertCount(1, $records);
        self::assertSame($expectedEvent->value, $records[0][ApiLog::FIELD_EVENT]);
        self::assertSame($expectedOutcome?->value, $records[0][ApiLog::FIELD_OUTCOME]);
        self::assertSame(self::USER_ID, $records[0][ApiLog::FIELD_USER_ID]);
        self::assertSame(McpAuthMethod::PersonalAccessToken->value, $records[0][ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_TYPE]);
        self::assertSame(self::CONNECTION_ID, $records[0][ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_ID]);
    }

    /**
     * @return array<string, array{int, string, int, ApiLogEvent|null, ApiLogOutcome|null}>
     */
    public static function responseProvider(): array
    {
        $mcpRoute = self::createMcpRoute();

        return [
            '403 of the mcp route' => [Response::HTTP_FORBIDDEN, $mcpRoute, HttpKernelInterface::MAIN_REQUEST, ApiLogEvent::AccessDenied, ApiLogOutcome::Denied],
            '429 of the mcp route' => [Response::HTTP_TOO_MANY_REQUESTS, $mcpRoute, HttpKernelInterface::MAIN_REQUEST, ApiLogEvent::RateLimited, ApiLogOutcome::Limited],
            '200 of the mcp route' => [Response::HTTP_OK, $mcpRoute, HttpKernelInterface::MAIN_REQUEST, null, null],
            '403 of another route' => [Response::HTTP_FORBIDDEN, self::OTHER_ROUTE, HttpKernelInterface::MAIN_REQUEST, null, null],
            '403 of a sub-request' => [Response::HTTP_FORBIDDEN, $mcpRoute, HttpKernelInterface::SUB_REQUEST, null, null],
        ];
    }

    public function testRateLimiterLimitsTheRecordsPerEventAndUser(): void
    {
        $rateLimiter = $this->createRateLimiter(limit: 2);

        foreach ([self::USER_ID, self::USER_ID, self::USER_ID] as $userId) {
            $this->dispatch(userId: $userId, statusCode: Response::HTTP_FORBIDDEN, rateLimiter: $rateLimiter);
        }
        $this->dispatch(userId: self::USER_ID, statusCode: Response::HTTP_TOO_MANY_REQUESTS, rateLimiter: $rateLimiter);
        $this->dispatch(userId: self::OTHER_USER_ID, statusCode: Response::HTTP_FORBIDDEN, rateLimiter: $rateLimiter);

        self::assertSame(
            [
                [ApiLogEvent::AccessDenied->value, self::USER_ID],
                [ApiLogEvent::AccessDenied->value, self::USER_ID],
                [ApiLogEvent::RateLimited->value, self::USER_ID],
                [ApiLogEvent::AccessDenied->value, self::OTHER_USER_ID],
            ],
            array_map(
                static fn (array $record): array => [$record[ApiLog::FIELD_EVENT], $record[ApiLog::FIELD_USER_ID]],
                ApiLogCollectorFactory::getSentRecords($this->transport),
            ),
        );
    }

    public function testRateLimiterLimitsTheRecordsWithoutAUserPerNetwork(): void
    {
        $rateLimiter = $this->createRateLimiter(limit: 1);

        $recordCounts = [];
        foreach (['2001:db8:1:1::1', '2001:db8:1:1::2', '2001:db8:1:2::1', '192.0.2.1', '192.0.2.2'] as $clientIp) {
            $this->dispatch(
                userId: AnzuApp::getUserIdAnonymous(),
                statusCode: Response::HTTP_FORBIDDEN,
                rateLimiter: $rateLimiter,
                clientIp: $clientIp,
            );
            $recordCounts[] = ApiLogCollectorFactory::getSentRecords($this->transport) |> count(...);
        }

        self::assertSame([1, 1, 2, 3, 4], $recordCounts);
        self::assertSame([null, null, null, null], array_column(ApiLogCollectorFactory::getSentRecords($this->transport), ApiLog::FIELD_USER_ID));
    }

    private static function createMcpRoute(): string
    {
        return sprintf(McpRejectedRequestListener::ROUTE_NAME_FORMAT, self::SERVER_NAME);
    }

    private function createRateLimiter(int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'mcp_rejected_request_log', 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 hour'],
            new InMemoryStorage(),
        );
    }

    private function dispatch(
        int $userId,
        int $statusCode,
        ?string $route = null,
        int $requestType = HttpKernelInterface::MAIN_REQUEST,
        ?RateLimiterFactoryInterface $rateLimiter = null,
        ?string $clientIp = null,
    ): void {
        $currentUserProvider = $this->createStub(CurrentAnzuUserProvider::class);
        $currentUserProvider->method('getCurrentUser')
            ->willReturn($this->createConfiguredMock(AnzuUser::class, ['getId' => $userId]));
        $listener = new McpRejectedRequestListener(
            apiLogCollector: ApiLogCollectorFactory::create($this->transport),
            apiLogRecordLimiter: new ApiLogRecordLimiter($rateLimiter),
            currentUserProvider: $currentUserProvider,
            routeName: self::createMcpRoute(),
            connectionProvider: new StaticMcpConnectionProvider(new McpConnection(
                authMethod: McpAuthMethod::PersonalAccessToken,
                id: self::CONNECTION_ID,
                clientId: null,
                clientName: 'Example Token',
            )),
        );
        $request = new Request(
            attributes: ['_route' => $route ?? self::createMcpRoute()],
            server: is_string($clientIp) ? ['REMOTE_ADDR' => $clientIp] : [],
        );

        $listener(new ResponseEvent(
            kernel: $this->createStub(HttpKernelInterface::class),
            request: $request,
            requestType: $requestType,
            response: new Response(status: $statusCode),
        ));
    }
}
