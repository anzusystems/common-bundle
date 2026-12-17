<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Model\Response;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogClient;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogger;
use AnzuSystems\CommonBundle\Mcp\Model\Decorator\AbstractMcpLogDecorator;
use AnzuSystems\CommonBundle\Mcp\Model\Decorator\McpAppLogDecorator;
use AnzuSystems\CommonBundle\Mcp\Model\Decorator\McpAuditLogDecorator;
use AnzuSystems\CommonBundle\Mcp\Model\Decorator\McpToolCallLogDecorator;
use AnzuSystems\CommonBundle\Mcp\Model\McpDateWindow;
use AnzuSystems\CommonBundle\Mcp\Model\McpLogSearchResult;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpAppLogSearchResponse;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpAuditLogSearchResponse;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\Mcp\McpSerializerFactory;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\TestCase;

final class McpLogSearchResponseTest extends TestCase
{
    private const string MESSAGE = 'first';
    private const string TOOL = 'example_tool';
    private const string CLIENT = 'claude-code';
    private const string CONTEXT_ID = 'b6f5d1a0-0f0e-4c5b-9d3e-1a2b3c4d5e6f';
    private const int USER_ID = 42;
    private const int CONNECTION_ID = 12;
    private const string CONNECTION_CLIENT_ID = 'https://client.example.com/oauth/client-metadata';
    private const string CONNECTION_CLIENT_NAME = 'Example Client';
    private const array CONNECTION_FIELDS = [
        McpLogger::FIELD_CONNECTION_AUTH_METHOD => McpAuthMethod::OAuth->value,
        McpLogger::FIELD_CONNECTION_ID => self::CONNECTION_ID,
        McpLogger::FIELD_CONNECTION_CLIENT_ID => self::CONNECTION_CLIENT_ID,
        McpLogger::FIELD_CONNECTION_CLIENT_NAME => self::CONNECTION_CLIENT_NAME,
    ];
    private const array NO_CONNECTION_FIELDS = [
        McpLogger::FIELD_CONNECTION_AUTH_METHOD => null,
        McpLogger::FIELD_CONNECTION_ID => null,
        McpLogger::FIELD_CONNECTION_CLIENT_ID => null,
        McpLogger::FIELD_CONNECTION_CLIENT_NAME => null,
    ];

    public function testCompleteAppLogResultCarriesEmptyWarnings(): void
    {
        $response = McpSerializerFactory::create()
            ->toArray(new McpAppLogSearchResponse($this->createSearchResult(truncated: false, limit: 20, hasMore: false)));

        self::assertSame(['appLogs', 'from', 'until', 'limit', 'warnings'], array_keys($response));
        self::assertSame(self::MESSAGE, $response['appLogs'][0]['message']);
        self::assertNull($response['appLogs'][0]['userId']);
        self::assertSame('2026-07-19T00:00:00+00:00', $response['from']);
        self::assertSame('2026-07-20T00:00:00+00:00', $response['until']);
        self::assertSame(20, $response['limit']);
        self::assertSame([], $response['warnings']);
    }

    public function testTruncatedWindowAndTruncatedResultsAreBothReportedOnAuditLogResult(): void
    {
        $response = McpSerializerFactory::create()
            ->toArray(new McpAuditLogSearchResponse($this->createSearchResult(truncated: true, limit: 50, hasMore: true, log: new McpAuditLogDecorator([]))));

        self::assertSame([], $response['auditLogs'][0]['resourceIds']);
        self::assertNull($response['auditLogs'][0]['httpStatus']);
        self::assertCount(2, $response['warnings']);
        self::assertStringContainsString('31-day cap', $response['warnings'][0]);
        self::assertStringContainsString('first 50', $response['warnings'][1]);
    }

    public function testToolCallKeepsItsClient(): void
    {
        $response = McpSerializerFactory::create()
            ->toArray(new McpToolCallLogDecorator(['client' => 'claude-code', 'params' => ['a' => 1]]));

        self::assertSame('claude-code', $response['client']);
        self::assertSame(['a' => 1], $response['params']);
    }

    /**
     * @dataProvider toolCallConnectionProvider
     *
     * @param array<string, int|string|null> $document
     * @param array<string, int|string|null> $expectedFields
     */
    public function testToolCallCarriesItsConnection(array $document, array $expectedFields): void
    {
        $response = McpSerializerFactory::create()
            ->toArray(new McpToolCallLogDecorator($document));

        self::assertSame($expectedFields, array_intersect_key($response, self::NO_CONNECTION_FIELDS));
    }

    /**
     * @return array<string, array{array<string, int|string|null>, array<string, int|string|null>}>
     */
    public static function toolCallConnectionProvider(): array
    {
        return [
            'connection' => [self::CONNECTION_FIELDS, self::CONNECTION_FIELDS],
            'connection fields set to null' => [self::NO_CONNECTION_FIELDS, self::NO_CONNECTION_FIELDS],
            'record written before the connection fields' => [[McpLogger::FIELD_CLIENT => 'claude-code'], self::NO_CONNECTION_FIELDS],
        ];
    }

    public function testToolCallFromTheApiLogHasTheFieldsOfAnMcpLogsDocument(): void
    {
        $datetime = new DateTimeImmutable('2026-12-16T10:15:30.123+00:00');
        $apiLog = new ApiLog(
            id: (string) new ObjectId(),
            datetime: $datetime,
            channel: ApiLogChannel::Mcp,
            event: ApiLogEvent::ToolCall,
            outcome: ApiLogOutcome::Error,
            contextId: self::CONTEXT_ID,
        );
        $apiLog->operation = self::TOOL;
        $apiLog->params = ['a' => 1];
        $apiLog->userId = self::USER_ID;
        $apiLog->client = ApiLogClient::create(name: self::CLIENT, version: '2.1');
        $apiLog->credential = ApiLogCredential::createFromConnection(new McpConnection(
            authMethod: McpAuthMethod::OAuth,
            id: self::CONNECTION_ID,
            clientId: self::CONNECTION_CLIENT_ID,
            clientName: self::CONNECTION_CLIENT_NAME,
        ));
        $apiLog->durationMs = 15;
        $apiLog->error = self::MESSAGE;
        $mcpLogsDocument = [
            McpLogger::FIELD_DATETIME => new UTCDateTime($datetime),
            McpLogger::FIELD_LEVEL_NAME => McpLogger::LEVEL_NAME_ERROR,
            McpLogger::FIELD_TOOL => self::TOOL,
            McpLogger::FIELD_PARAMS => ['a' => 1],
            McpLogger::FIELD_USER_ID => self::USER_ID,
            McpLogger::FIELD_CLIENT => self::CLIENT,
            ...self::CONNECTION_FIELDS,
            McpLogger::FIELD_CONTEXT_ID => self::CONTEXT_ID,
            McpLogger::FIELD_DURATION_MS => 15,
            McpLogger::FIELD_ERROR => self::MESSAGE,
        ];
        $serializer = McpSerializerFactory::create();

        self::assertSame(
            $serializer->toArray(new McpToolCallLogDecorator($mcpLogsDocument)),
            $serializer->toArray(McpToolCallLogDecorator::createFromApiLog($apiLog)),
        );
    }

    public function testLongValueIsTruncated(): void
    {
        $response = McpSerializerFactory::create()
            ->toArray(new McpAppLogDecorator(['message' => str_repeat('m', AbstractMcpLogDecorator::FIELD_TRUNCATE_LENGTH + 1)]));

        self::assertStringEndsWith(AbstractMcpLogDecorator::TRUNCATED_SUFFIX, $response['message']);
    }

    public function testEmptyValueIsNull(): void
    {
        $response = McpSerializerFactory::create()
            ->toArray(new McpAppLogDecorator(['message' => '']));

        self::assertNull($response['message']);
    }

    private function createSearchResult(bool $truncated, int $limit, bool $hasMore, ?AbstractMcpLogDecorator $log = null): McpLogSearchResult
    {
        return new McpLogSearchResult(
            logs: new ArrayCollection([$log ?? new McpAppLogDecorator(['message' => self::MESSAGE])]),
            window: new McpDateWindow(
                from: new DateTimeImmutable('2026-07-19T00:00:00+00:00'),
                until: new DateTimeImmutable('2026-07-20T00:00:00+00:00'),
                truncated: $truncated,
            ),
            limit: $limit,
            hasMore: $hasMore,
        );
    }
}
