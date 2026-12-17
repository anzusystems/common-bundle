<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Log;

use AnzuSystems\CommonBundle\Log\Repository\ApiLogRepository;
use AnzuSystems\CommonBundle\Log\Repository\AuditLogRepository;
use AnzuSystems\CommonBundle\Log\Repository\JournalLogRepository;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogFinder;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogger;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogRepository;
use AnzuSystems\CommonBundle\Mcp\Model\Request\GetLogsByContextRequest;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpLogsByContextResponse;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpContextIdResolver;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpDateWindowResolver;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use AnzuSystems\CommonBundle\Tests\Mcp\McpSerializerFactory;
use AnzuSystems\Contracts\AnzuApp;
use DateTimeImmutable;
use MongoDB\Collection;
use MongoDB\Database;

final class McpLogFinderTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string MCP_LOG_COLLECTION = 'mcpLogsFinderTest';
    private const string API_LOG_TOOL = 'api_log_tool';
    private const string MCP_LOG_TOOL = 'mcp_log_tool';
    private const int USER_ID = 7;

    private Collection $mcpLogCollection;

    protected function setUp(): void
    {
        $database = self::getContainer()->get('anzu_mongo_api_log_database');
        self::assertInstanceOf(Database::class, $database);
        $database->dropCollection(self::MCP_LOG_COLLECTION);
        $this->mcpLogCollection = $database->selectCollection(self::MCP_LOG_COLLECTION);
        $this->clearApiLogs();
    }

    protected function tearDown(): void
    {
        $this->mcpLogCollection->drop();
    }

    /**
     * @dataProvider sourceProvider
     */
    public function testToolCallsOfTheContextComeFromTheSourceOfTheSwitch(bool $apiLogEnabled, string $expectedTool): void
    {
        $contextId = AnzuApp::getContextId();
        $toolCall = $this->createApiLog(datetime: new DateTimeImmutable('-1 minute'), userId: self::USER_ID, contextId: $contextId);
        $toolCall->operation = self::API_LOG_TOOL;
        $toolCall->params = ['a' => 1];
        $toolCall->durationMs = 5;
        $confirmation = $this->createApiLog(
            datetime: new DateTimeImmutable('-30 seconds'),
            event: ApiLogEvent::Confirmation,
            outcome: ApiLogOutcome::Confirmation,
            userId: self::USER_ID,
            contextId: $contextId,
        );
        $confirmation->operation = self::API_LOG_TOOL;
        $this->insertApiLogs($toolCall, $confirmation);
        new McpLogger($this->mcpLogCollection)
            ->log(tool: self::MCP_LOG_TOOL, params: ['a' => 1], userId: self::USER_ID, durationMs: 5, error: null, client: null);
        $request = new GetLogsByContextRequest();
        $request->contextId = $contextId;

        $result = $this->createFinder($apiLogEnabled)->findLogsByContext($request);
        $response = McpSerializerFactory::create()->toArray(new McpLogsByContextResponse($result));
        $otherResponse = McpSerializerFactory::create()->toArray(new McpLogsByContextResponse(
            $this->createFinder(false === $apiLogEnabled)->findLogsByContext($request),
        ));

        self::assertCount(1, $result->mcpToolCalls);
        self::assertSame($expectedTool, $result->mcpToolCalls->first()->tool);
        self::assertSame(array_keys($otherResponse['mcpToolCalls'][0]), array_keys($response['mcpToolCalls'][0]));
        self::assertSame(['a' => 1], $response['mcpToolCalls'][0]['params']);
        self::assertSame(self::USER_ID, $response['mcpToolCalls'][0]['userId']);
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function sourceProvider(): array
    {
        return [
            'api log' => [true, self::API_LOG_TOOL],
            'mcp log' => [false, self::MCP_LOG_TOOL],
        ];
    }

    private function createFinder(bool $apiLogEnabled): McpLogFinder
    {
        $container = self::getContainer();

        return new McpLogFinder(
            auditLogRepository: $container->get(AuditLogRepository::class),
            journalLogRepository: $container->get(JournalLogRepository::class),
            mcpLogRepository: new McpLogRepository($this->mcpLogCollection),
            dateWindowResolver: new McpDateWindowResolver(),
            contextIdResolver: new McpContextIdResolver(),
            apiLogRepository: $container->get(ApiLogRepository::class),
            apiLogEnabled: $apiLogEnabled,
        );
    }
}
