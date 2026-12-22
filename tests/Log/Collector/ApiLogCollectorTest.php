<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Collector;

use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use AnzuSystems\CommonBundle\Log\Model\ApiLogClient;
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
use AnzuSystems\Contracts\AnzuApp;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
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
    private const string TOOL = 'example_tool';
    private const string FAILURE_REASON = 'unknownToken';
    private const string TOKEN_KIND = 'personalAccessToken';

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

    public function testRecordOutsideARequestIsWrittenAtOnce(): void
    {
        $this->collector->recordRejected(event: ApiLogEvent::AccessDenied, userId: self::USER_ID, connection: null);

        $documents = $this->findApiLogDocuments();
        self::assertCount(1, $documents);
        $document = $documents[0];
        self::assertInstanceOf(ObjectId::class, $document[ApiLog::FIELD_ID]);
        self::assertInstanceOf(UTCDateTime::class, $document[ApiLog::FIELD_DATETIME]);
        self::assertSame(AnzuApp::getContextId(), $document[ApiLog::FIELD_CONTEXT_ID]);
        self::assertSame(ApiLogChannel::Mcp->value, $document[ApiLog::FIELD_CHANNEL]);
        self::assertSame(ApiLogEvent::AccessDenied->value, $document[ApiLog::FIELD_EVENT]);
        self::assertSame(ApiLogOutcome::Denied->value, $document[ApiLog::FIELD_OUTCOME]);
        self::assertSame(self::USER_ID, $document[ApiLog::FIELD_USER_ID]);
        self::assertNull($document[ApiLog::FIELD_IP]);
        self::assertNull($document[ApiLog::FIELD_HTTP_STATUS]);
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
            'country and network' => [[self::HEADER_COUNTRY => 'SK', self::HEADER_ASN => '13335'], 'SK', 13_335],
            'unknown country of Cloudflare' => [[self::HEADER_COUNTRY => 'XX'], 'XX', null],
            'no headers' => [[], null, null],
            'invalid values' => [[self::HEADER_COUNTRY => 'abc', self::HEADER_ASN => 'abc'], null, null],
        ];
    }

    public function testLongValuesAreTruncated(): void
    {
        $request = $this->createRequest();
        $request->headers->set(self::HEADER_USER_AGENT, str_repeat('u', ApiLog::USER_AGENT_MAX_LENGTH + 1));
        $this->requestStack->push($request);

        $this->collector->recordToolCall(
            toolCall: new ApiLogToolCall(
                operation: self::TOOL,
                userId: self::USER_ID,
                connection: null,
                client: ApiLogClient::create(
                    name: str_repeat('n', ApiLogClient::NAME_MAX_LENGTH + 1),
                    version: str_repeat('v', ApiLogClient::VERSION_MAX_LENGTH + 1),
                ),
                params: [
                    'text' => str_repeat('t', ApiLog::PARAMS_TEXT_MAX_LENGTH + 1),
                    'nested' => ['text' => str_repeat('n', ApiLog::PARAMS_MAX_BYTES + 1)],
                ],
                write: false,
                durationMs: 3,
            ),
            outcome: ApiLogOutcome::Error,
            errorCode: null,
            error: str_repeat('e', ApiLog::ERROR_MAX_LENGTH + 1),
            responseBytes: null,
        );
        $this->collector->sendRecorded($request, new Response());

        $document = $this->findApiLogDocuments()[0];
        self::assertSame(ApiLog::PARAMS_TEXT_MAX_LENGTH, mb_strlen($document[ApiLog::FIELD_PARAMS]['text']));
        self::assertSame(ApiLog::PARAMS_TEXT_MAX_LENGTH, mb_strlen($document[ApiLog::FIELD_PARAMS]['nested']['text']));
        self::assertSame(ApiLog::ERROR_MAX_LENGTH, mb_strlen($document[ApiLog::FIELD_ERROR]));
        self::assertSame(ApiLog::USER_AGENT_MAX_LENGTH, mb_strlen($document[ApiLog::FIELD_USER_AGENT]));
        self::assertSame(ApiLogClient::NAME_MAX_LENGTH, mb_strlen($document[ApiLog::FIELD_CLIENT][ApiLog::KEY_NAME]));
        self::assertSame(ApiLogClient::VERSION_MAX_LENGTH, mb_strlen($document[ApiLog::FIELD_CLIENT][ApiLog::KEY_VERSION]));
    }

    /**
     * @dataProvider paramsSizeProvider
     */
    public function testParamsOverTheByteLimitAreReplacedByTheirLength(int $bytes, bool $expectedTruncated): void
    {
        $params = $this->createParamsOfBytes($bytes);
        self::assertSame($bytes, json_encode($params, JSON_THROW_ON_ERROR) |> strlen(...));

        $this->collector->recordConnectionEvent(
            connection: $this->createConnection(),
            userId: self::USER_ID,
            operation: ApiLogConnectionOperation::Created,
            params: $params,
        );

        $expectedParams = $expectedTruncated ? [ApiLog::PARAMS_TRUNCATED_KEY => $bytes] : $params;
        self::assertSame($expectedParams, $this->findApiLogDocuments()[0][ApiLog::FIELD_PARAMS]);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function paramsSizeProvider(): array
    {
        return [
            'at the limit' => [ApiLog::PARAMS_MAX_BYTES, false],
            'over the limit' => [ApiLog::PARAMS_MAX_BYTES + 1, true],
        ];
    }

    /**
     * @dataProvider connectionParamsProvider
     *
     * @param array<string, mixed>|null $params
     */
    public function testConnectionEventIsWrittenWithItsConnection(?array $params): void
    {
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
     * @return array<string, array{array<string, mixed>|null}>
     */
    public static function connectionParamsProvider(): array
    {
        return [
            'without params' => [null],
            'with params' => [['reason' => 'leak']],
        ];
    }

    public function testInfiniteNumberInParamsIsWrittenAsText(): void
    {
        /** @var array<string, mixed> $params */
        $params = json_decode(json: '{"limit": 1e999, "range": {"min": -1e999, "max": 1.5}}', associative: true, flags: JSON_THROW_ON_ERROR);

        $this->collector->recordConnectionEvent(
            connection: $this->createConnection(),
            userId: self::USER_ID,
            operation: ApiLogConnectionOperation::Created,
            params: $params,
        );

        self::assertSame(
            ['limit' => 'INF', 'range' => ['min' => '-INF', 'max' => 1.5]],
            $this->findApiLogDocuments()[0][ApiLog::FIELD_PARAMS],
        );
    }

    public function testAuthFailureWithoutAConnectionHasNoOwner(): void
    {
        $this->collector->recordAuthFailure(new ApiLogAuthFailure(
            channel: ApiLogChannel::Mcp,
            failureReason: self::FAILURE_REASON,
            tokenKind: self::TOKEN_KIND,
        ));

        $document = $this->findApiLogDocuments()[0];
        self::assertSame(ApiLogEvent::AuthFailure->value, $document[ApiLog::FIELD_EVENT]);
        self::assertSame(ApiLogOutcome::Unauthenticated->value, $document[ApiLog::FIELD_OUTCOME]);
        self::assertSame(self::FAILURE_REASON, $document[ApiLog::FIELD_FAILURE_REASON]);
        self::assertSame(self::TOKEN_KIND, $document[ApiLog::FIELD_TOKEN_KIND]);
        self::assertNull($document[ApiLog::FIELD_SUBJECT]);
        self::assertNull($document[ApiLog::FIELD_USER_ID]);
        self::assertNull($document[ApiLog::FIELD_CREDENTIAL]);
    }

    public function testAuthFailureOfAKnownConnectionHasItsOwner(): void
    {
        $this->collector->recordAuthFailure(new ApiLogAuthFailure(
            channel: ApiLogChannel::Mcp,
            failureReason: self::FAILURE_REASON,
            tokenKind: self::TOKEN_KIND,
            connection: $this->createConnection(),
            userId: self::USER_ID,
        ));

        $document = $this->findApiLogDocuments()[0];
        self::assertSame(ApiLogEvent::AuthFailure->value, $document[ApiLog::FIELD_EVENT]);
        self::assertSame(self::FAILURE_REASON, $document[ApiLog::FIELD_FAILURE_REASON]);
        self::assertSame(self::TOKEN_KIND, $document[ApiLog::FIELD_TOKEN_KIND]);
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

    public function testResetDropsTheRecordsWaitingForTheResponse(): void
    {
        $request = new Request();
        $this->requestStack->push($request);
        $this->collector->recordRejected(event: ApiLogEvent::AccessDenied, userId: self::USER_ID, connection: null);

        $this->collector->reset();
        $this->collector->sendRecorded($request, new Response());

        self::assertSame([], $this->findApiLogDocuments());
    }

    private function createRequest(): Request
    {
        return Request::create(uri: '/mcp', server: ['REMOTE_ADDR' => self::CLIENT_IP]);
    }

    private function createConnection(): McpConnection
    {
        return new McpConnection(
            authMethod: McpAuthMethod::PersonalAccessToken,
            id: self::CONNECTION_ID,
            clientId: null,
            clientName: 'Example Token',
        );
    }

    /**
     * @return array{values: list<string>}
     */
    private function createParamsOfBytes(int $bytes): array
    {
        $values = array_fill(start_index: 0, count: 16, value: str_repeat('x', ApiLog::PARAMS_TEXT_MAX_LENGTH));
        $baseBytes = json_encode(['values' => $values], JSON_THROW_ON_ERROR) |> strlen(...);
        $values[] = str_repeat('x', $bytes - $baseBytes - 3);

        return ['values' => $values];
    }
}
