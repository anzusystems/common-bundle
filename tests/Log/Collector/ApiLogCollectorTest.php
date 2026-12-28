<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Collector;

use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use AnzuSystems\CommonBundle\Log\Model\ApiLogToolCall;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogConnectionOperation;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogCollectorFactory;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class ApiLogCollectorTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const int USER_ID = 7;
    private const int CONNECTION_ID = 12;
    private const string CLIENT_IP = '203.0.113.9';
    private const string USER_AGENT = 'claude-code/2.1';
    private const string HEADER_COUNTRY = 'CF-IPCountry';
    private const string HEADER_ASN = 'X-Client-Asn';
    private const string HEADER_USER_AGENT = 'User-Agent';
    private const string COUNTRY = 'SK';
    private const int ASN = 13_335;
    private const string INVALID_HEADER = 'abc';
    private const string PARAM_VALUES = 'values';
    private const string FAILURE_REASON = 'unknownToken';
    private const string TOKEN_KIND = 'personalAccessToken';
    private const string OPERATION = 'example-export';
    private const array PARAMS = ['identifier' => self::OPERATION];
    private const string ERROR_CODE = 'export_not_assigned';
    private const int DURATION_MS = 15;

    private ApiLogCollector $collector;
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->collector = self::getContainer()->get(ApiLogCollector::class);
        $this->requestStack = self::getContainer()->get('request_stack');
        $this->clearApiLogs();
    }

    protected function tearDown(): void
    {
        while ($this->requestStack->getCurrentRequest() instanceof Request) {
            $this->requestStack->pop();
        }
        $this->collector->reset();
    }

    /**
     * @dataProvider requestHeadersProvider
     *
     * @param array<string, string> $headers
     */
    public function testRecordOfARequestIsWrittenAfterTheResponseWithItsRequestData(
        array $headers,
        ?string $expectedCountry,
        ?int $expectedAsn,
    ): void {
        $request = $this->createRequest();
        $request->headers->add($headers);
        $request->headers->set(self::HEADER_USER_AGENT, self::USER_AGENT);
        $this->requestStack->push($request);

        $this->collector->recordRejected(event: ApiLogEvent::RateLimited, userId: self::USER_ID, connection: null);

        self::assertSame([], $this->findApiLogDocuments());
        self::getContainer()->get('event_dispatcher')->dispatch(
            new TerminateEvent(kernel: self::$kernel, request: $request, response: new Response(status: Response::HTTP_TOO_MANY_REQUESTS)),
            KernelEvents::TERMINATE,
        );
        $documents = $this->findApiLogDocuments();
        self::assertCount(1, $documents);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $documents[0][ApiLog::FIELD_HTTP_STATUS]);
        self::assertSame(self::CLIENT_IP, $documents[0][ApiLog::FIELD_IP]);
        self::assertSame($expectedCountry, $documents[0][ApiLog::FIELD_COUNTRY]);
        self::assertSame($expectedAsn, $documents[0][ApiLog::FIELD_ASN]);
        self::assertSame(self::USER_AGENT, $documents[0][ApiLog::FIELD_USER_AGENT]);
    }

    /**
     * @return array<string, array{array<string, string>, string|null, int|null}>
     */
    public static function requestHeadersProvider(): array
    {
        return [
            'country and network' => [[self::HEADER_COUNTRY => self::COUNTRY, self::HEADER_ASN => (string) self::ASN], self::COUNTRY, self::ASN],
            'invalid values' => [[self::HEADER_COUNTRY => self::INVALID_HEADER, self::HEADER_ASN => self::INVALID_HEADER], null, null],
        ];
    }

    public function testParamsOverTheByteLimitAreReplacedByTheirLength(): void
    {
        $bytes = ApiLog::PARAMS_MAX_BYTES + 1;
        $params = $this->createParamsOfBytes($bytes);
        self::assertSame($bytes, json_encode($params, JSON_THROW_ON_ERROR) |> strlen(...));

        $this->collector->recordConnectionEvent(
            connection: $this->createConnection(),
            userId: self::USER_ID,
            operation: ApiLogConnectionOperation::Created,
            params: $params,
        );

        self::assertSame([ApiLog::PARAMS_TRUNCATED_KEY => $bytes], $this->findApiLogDocuments()[0][ApiLog::FIELD_PARAMS]);
    }

    public function testConnectionEventIsWrittenWithItsConnection(): void
    {
        $params = ['reason' => 'leak'];
        $this->collector->recordConnectionEvent(
            connection: $this->createConnection(),
            userId: self::USER_ID,
            operation: ApiLogConnectionOperation::Revoked,
            params: $params,
        );

        $document = $this->findApiLogDocuments()[0];
        self::assertSame(ApiLogEvent::Connection->value, $document[ApiLog::FIELD_EVENT]);
        self::assertSame(ApiLogOutcome::Ok->value, $document[ApiLog::FIELD_OUTCOME]);
        self::assertSame(ApiLogConnectionOperation::Revoked->value, $document[ApiLog::FIELD_OPERATION]);
        self::assertSame($params, $document[ApiLog::FIELD_PARAMS]);
        self::assertSame(McpAuthMethod::PersonalAccessToken->value, $document[ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_TYPE]);
        self::assertSame(self::CONNECTION_ID, $document[ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_ID]);
    }

    /**
     * @dataProvider connectionRecordProvider
     *
     * @param Closure(ApiLogCollector, McpConnection): void $record
     * @param array<string, mixed> $expectedValues
     */
    public function testRecordHasTheChannelOfItsConnection(Closure $record, array $expectedValues): void
    {
        $record($this->collector, $this->createConnection(ApiLogChannel::Ext));

        $document = $this->findApiLogDocuments()[0];
        self::assertSame(ApiLogChannel::Ext->value, $document[ApiLog::FIELD_CHANNEL]);
        self::assertSame($expectedValues, array_intersect_key($document, $expectedValues));
    }

    /**
     * @return array<string, array{Closure(ApiLogCollector, McpConnection): void, array<string, mixed>}>
     */
    public static function connectionRecordProvider(): array
    {
        return [
            'tool call' => [
                static fn (ApiLogCollector $collector, McpConnection $connection) => $collector->recordToolCall(
                    toolCall: new ApiLogToolCall(
                        operation: self::OPERATION,
                        userId: self::USER_ID,
                        connection: $connection,
                        client: null,
                        params: self::PARAMS,
                        write: false,
                        durationMs: self::DURATION_MS,
                    ),
                    outcome: ApiLogOutcome::Ok,
                    errorCode: null,
                    error: null,
                    responseBytes: null,
                ),
                [ApiLog::FIELD_EVENT => ApiLogEvent::ToolCall->value],
            ],
            'rejected request' => [
                static fn (ApiLogCollector $collector, McpConnection $connection) => $collector->recordRejected(
                    event: ApiLogEvent::AccessDenied,
                    userId: self::USER_ID,
                    connection: $connection,
                    operation: self::OPERATION,
                    params: self::PARAMS,
                    durationMs: self::DURATION_MS,
                    errorCode: self::ERROR_CODE,
                ),
                [
                    ApiLog::FIELD_EVENT => ApiLogEvent::AccessDenied->value,
                    ApiLog::FIELD_OPERATION => self::OPERATION,
                    ApiLog::FIELD_PARAMS => self::PARAMS,
                    ApiLog::FIELD_ERROR_CODE => self::ERROR_CODE,
                    ApiLog::FIELD_DURATION_MS => self::DURATION_MS,
                ],
            ],
            'connection event' => [
                static fn (ApiLogCollector $collector, McpConnection $connection) => $collector->recordConnectionEvent(
                    connection: $connection,
                    userId: self::USER_ID,
                    operation: ApiLogConnectionOperation::Created,
                ),
                [ApiLog::FIELD_EVENT => ApiLogEvent::Connection->value],
            ],
        ];
    }

    public function testAuthFailureOfAKnownConnectionHasItsOwner(): void
    {
        $this->collector->recordAuthFailure(new ApiLogAuthFailure(
            channel: ApiLogChannel::Mcp,
            failureReason: self::FAILURE_REASON,
            tokenKind: self::TOKEN_KIND,
            connection: $this->createConnection(),
            userId: self::USER_ID,
            params: self::PARAMS,
        ));

        $document = $this->findApiLogDocuments()[0];
        self::assertSame(ApiLogEvent::AuthFailure->value, $document[ApiLog::FIELD_EVENT]);
        self::assertSame(self::FAILURE_REASON, $document[ApiLog::FIELD_FAILURE_REASON]);
        self::assertSame(self::TOKEN_KIND, $document[ApiLog::FIELD_TOKEN_KIND]);
        self::assertSame(self::PARAMS, $document[ApiLog::FIELD_PARAMS]);
        self::assertSame(self::USER_ID, $document[ApiLog::FIELD_USER_ID]);
        self::assertSame(McpAuthMethod::PersonalAccessToken->value, $document[ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_TYPE]);
        self::assertSame(self::CONNECTION_ID, $document[ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_ID]);
    }

    public function testDisabledCollectorSendsNothing(): void
    {
        $transport = new InMemoryTransport();
        $requestStack = new RequestStack();
        $collector = ApiLogCollectorFactory::create(transport: $transport, enabled: false, requestStack: $requestStack);
        $request = new Request();

        $collector->recordRejected(event: ApiLogEvent::AccessDenied, userId: self::USER_ID, connection: null);
        $requestStack->push($request);
        $collector->recordRejected(event: ApiLogEvent::RateLimited, userId: self::USER_ID, connection: null);
        $collector->sendRecorded($request, new Response());

        self::assertSame([], $transport->getSent());
    }

    private function createRequest(): Request
    {
        return Request::create(uri: '/mcp', server: ['REMOTE_ADDR' => self::CLIENT_IP]);
    }

    private function createConnection(ApiLogChannel $channel = ApiLogChannel::Mcp): McpConnection
    {
        return new McpConnection(
            authMethod: McpAuthMethod::PersonalAccessToken,
            id: self::CONNECTION_ID,
            clientId: null,
            clientName: 'Example Token',
            channel: $channel,
        );
    }

    /**
     * @return array{values: list<string>}
     */
    private function createParamsOfBytes(int $bytes): array
    {
        $values = array_fill(start_index: 0, count: 16, value: str_repeat('x', ApiLog::PARAMS_TEXT_MAX_LENGTH));
        $baseBytes = json_encode([self::PARAM_VALUES => $values], JSON_THROW_ON_ERROR) |> strlen(...);
        $values[] = str_repeat('x', $bytes - $baseBytes - 3);

        return [self::PARAM_VALUES => $values];
    }
}
