<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Handler;

use AnzuSystems\CommonBundle\Log\Helper\AuditLogResourceHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Mcp\Handler\McpToolReferenceHandler;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogger;
use AnzuSystems\CommonBundle\Mcp\Log\McpToolCallLogger;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpLogsByContextResponse;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpToolSignatureResolver;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnectionProviderInterface;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Security\StaticMcpConnectionProvider;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\DirectWriteExampleTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleErrorResultTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleErrorResultWithoutKeyTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleSearchTool;
use Closure;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Implementation;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use Mcp\Server\Stateless\RequestMeta;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class McpToolReferenceHandlerLogTest extends AbstractMcpToolReferenceHandlerTestCase
{
    private const int GRANT_ID = 12;
    private const int PERSONAL_ACCESS_TOKEN_ID = 7;
    private const string OAUTH_CLIENT_ID = 'https://client.example.com/oauth/client-metadata';
    private const string OAUTH_CLIENT_NAME = 'Example Client';
    private const string PERSONAL_ACCESS_TOKEN_NAME = 'Example Token';
    private const array NO_CONNECTION_FIELDS = [
        McpLogger::FIELD_CONNECTION_AUTH_METHOD => null,
        McpLogger::FIELD_CONNECTION_ID => null,
        McpLogger::FIELD_CONNECTION_CLIENT_ID => null,
        McpLogger::FIELD_CONNECTION_CLIENT_NAME => null,
    ];

    public function testErrorResultOfAWriteToolIsLoggedAsErrorAndIsNotAWrite(): void
    {
        $request = new Request();
        AuditLogResourceHelper::excludeFromAuditLogs($request);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $handler = $this->createHandler(
            tool: new ExampleErrorResultTool(),
            readOnlyTool: false,
            requestStack: $requestStack,
        );

        $firstResult = $this->callTool(handler: $handler, toolClass: ExampleErrorResultTool::class, toolName: ExampleErrorResultTool::NAME);
        $secondResult = $this->callTool(handler: $handler, toolClass: ExampleErrorResultTool::class, toolName: ExampleErrorResultTool::NAME);

        self::assertTrue($firstResult->isError);
        self::assertSame(
            [McpToolReferenceHandler::ERROR_KEY => ExampleErrorResultTool::ERROR],
            $secondResult->structuredContent,
        );
        self::assertSame(ExampleErrorResultTool::ERROR, $this->insertedDocuments[0][McpLogger::FIELD_ERROR]);
        self::assertTrue($request->attributes->has(AuditLogResourceHelper::RESOURCE_EXCLUDE_ATTR_NAME));
    }

    public function testErrorResultWithoutAnErrorKeyIsLoggedWithTheGenericError(): void
    {
        $handler = $this->createHandler(tool: new ExampleErrorResultWithoutKeyTool());

        $result = $this->callTool(handler: $handler, toolClass: ExampleErrorResultWithoutKeyTool::class, toolName: ExampleErrorResultWithoutKeyTool::NAME);

        self::assertTrue($result->isError);
        self::assertSame(McpLogger::LEVEL_NAME_ERROR, $this->insertedDocuments[0][McpLogger::FIELD_LEVEL_NAME]);
        self::assertSame(McpToolReferenceHandler::ERROR_RESULT_MESSAGE, $this->insertedDocuments[0][McpLogger::FIELD_ERROR]);
    }

    /**
     * @dataProvider clientNameProvider
     *
     * @param array<string, string>|null $handshakeClientInfo
     */
    public function testClientNameIsLogged(?RequestMeta $requestMeta, ?array $handshakeClientInfo, ?string $expectedClient): void
    {
        $handler = $this->createHandler(
            tool: new ExampleSearchTool(static fn (): McpLogsByContextResponse => self::createResponse()),
            logger: $this->createRecordingLogger(),
        );
        $session = new Session(new InMemorySessionStore());
        $session->set(RequestMeta::class, $requestMeta);
        $session->set('client_info', $handshakeClientInfo);
        $toolArguments = ['level' => self::LEVEL, 'limit' => self::LIMIT];

        $handler->handle(
            new ToolReference($this->createSdkTool(ExampleSearchTool::NAME), [ExampleSearchTool::class, McpToolSignatureResolver::INVOKE_METHOD]),
            $toolArguments + [
                self::SESSION_ARGUMENT => $session,
                self::REQUEST_ARGUMENT => new CallToolRequest(ExampleSearchTool::NAME, $toolArguments),
            ],
        );

        self::assertSame($expectedClient, $this->insertedDocuments[0][McpLogger::FIELD_CLIENT]);
        self::assertSame(McpToolCallLogger::CALL_LOG_MESSAGE, $this->logRecords[0]['message']);
        self::assertSame($expectedClient, $this->logRecords[0]['context']['client']);
    }

    /**
     * @return array<string, array{RequestMeta|null, array<string, string>|null, string|null}>
     */
    public static function clientNameProvider(): array
    {
        return [
            'modern client' => [
                self::createRequestMeta(new ClientCapabilities(), new Implementation(self::CLIENT_NAME, self::CLIENT_VERSION)),
                null,
                self::CLIENT_NAME,
            ],
            'modern client without its info' => [self::createRequestMeta(new ClientCapabilities()), null, null],
            'handshake client' => [null, ['name' => self::CLIENT_NAME, 'version' => self::CLIENT_VERSION], self::CLIENT_NAME],
            'no client info' => [null, null, null],
        ];
    }

    /**
     * @dataProvider connectionProvider
     *
     * @param array<string, int|string|null> $expectedFields
     */
    public function testConnectionIsLogged(?McpConnectionProviderInterface $connectionProvider, array $expectedFields): void
    {
        $handler = $this->createHandler(
            tool: new ExampleSearchTool(static fn (): McpLogsByContextResponse => self::createResponse()),
            logger: $this->createRecordingLogger(),
            connectionProvider: $connectionProvider,
        );
        $session = new Session(new InMemorySessionStore());
        $session->set(RequestMeta::class, self::createRequestMeta(new ClientCapabilities(), new Implementation(self::CLIENT_NAME, self::CLIENT_VERSION)));
        $toolArguments = ['level' => self::LEVEL, 'limit' => self::LIMIT];

        $handler->handle(
            new ToolReference($this->createSdkTool(ExampleSearchTool::NAME), [ExampleSearchTool::class, McpToolSignatureResolver::INVOKE_METHOD]),
            $toolArguments + [
                self::SESSION_ARGUMENT => $session,
                self::REQUEST_ARGUMENT => new CallToolRequest(ExampleSearchTool::NAME, $toolArguments),
            ],
        );

        self::assertSame($expectedFields, array_intersect_key($this->insertedDocuments[0], self::NO_CONNECTION_FIELDS));
        self::assertSame($expectedFields, array_intersect_key($this->logRecords[0]['context'], self::NO_CONNECTION_FIELDS));
        self::assertSame(self::CLIENT_NAME, $this->insertedDocuments[0][McpLogger::FIELD_CLIENT]);
        self::assertSame(self::CLIENT_NAME, $this->logRecords[0]['context']['client']);
    }

    /**
     * @return array<string, array{McpConnectionProviderInterface|null, array<string, int|string|null>}>
     */
    public static function connectionProvider(): array
    {
        return [
            'without a provider' => [null, self::NO_CONNECTION_FIELDS],
            'provider without a connection' => [new StaticMcpConnectionProvider(null), self::NO_CONNECTION_FIELDS],
            'oauth connection' => [
                new StaticMcpConnectionProvider(new McpConnection(
                    authMethod: McpAuthMethod::OAuth,
                    id: self::GRANT_ID,
                    clientId: self::OAUTH_CLIENT_ID,
                    clientName: self::OAUTH_CLIENT_NAME,
                )),
                [
                    McpLogger::FIELD_CONNECTION_AUTH_METHOD => McpAuthMethod::OAuth->value,
                    McpLogger::FIELD_CONNECTION_ID => self::GRANT_ID,
                    McpLogger::FIELD_CONNECTION_CLIENT_ID => self::OAUTH_CLIENT_ID,
                    McpLogger::FIELD_CONNECTION_CLIENT_NAME => self::OAUTH_CLIENT_NAME,
                ],
            ],
            'personal access token connection' => [
                new StaticMcpConnectionProvider(new McpConnection(
                    authMethod: McpAuthMethod::PersonalAccessToken,
                    id: self::PERSONAL_ACCESS_TOKEN_ID,
                    clientId: null,
                    clientName: self::PERSONAL_ACCESS_TOKEN_NAME,
                )),
                [
                    McpLogger::FIELD_CONNECTION_AUTH_METHOD => McpAuthMethod::PersonalAccessToken->value,
                    McpLogger::FIELD_CONNECTION_ID => self::PERSONAL_ACCESS_TOKEN_ID,
                    McpLogger::FIELD_CONNECTION_CLIENT_ID => null,
                    McpLogger::FIELD_CONNECTION_CLIENT_NAME => self::PERSONAL_ACCESS_TOKEN_NAME,
                ],
            ],
        ];
    }

    public function testSuccessfulReadIsSentToTheApiLogInsteadOfMcpLogs(): void
    {
        $handler = $this->createHandler(
            tool: new ExampleSearchTool(static fn (): McpLogsByContextResponse => self::createResponse()),
            apiLogEnabled: true,
        );

        $result = $this->callTool(handler: $handler, toolClass: ExampleSearchTool::class, toolName: ExampleSearchTool::NAME, limit: self::LIMIT);

        self::assertFalse($result->isError);
        self::assertSame([], $this->insertedDocuments);
        $records = $this->getSentApiLogRecords();
        self::assertCount(1, $records);
        $textContent = $result->content[0];
        self::assertInstanceOf(TextContent::class, $textContent);
        self::assertSame(ApiLogEvent::ToolCall->value, $records[0][ApiLog::FIELD_EVENT]);
        self::assertSame(ApiLogChannel::Mcp->value, $records[0][ApiLog::FIELD_CHANNEL]);
        self::assertSame(ApiLogOutcome::Ok->value, $records[0][ApiLog::FIELD_OUTCOME]);
        self::assertNull($records[0][ApiLog::FIELD_ERROR_CODE]);
        self::assertNull($records[0][ApiLog::FIELD_ERROR]);
        self::assertSame(strlen($textContent->text), $records[0][ApiLog::FIELD_RESPONSE_BYTES]);
        self::assertFalse($records[0][ApiLog::FIELD_WRITE]);
        self::assertSame(ExampleSearchTool::NAME, $records[0][ApiLog::FIELD_OPERATION]);
        self::assertSame(self::USER_ID, $records[0][ApiLog::FIELD_USER_ID]);
        self::assertSame(
            ['level' => self::LEVEL, 'limit' => self::LIMIT],
            array_filter($records[0][ApiLog::FIELD_PARAMS], static fn (mixed $value): bool => null !== $value),
        );
        self::assertIsInt($records[0][ApiLog::FIELD_DURATION_MS]);
    }

    public function testSuccessfulWriteIsSentAsAWrite(): void
    {
        $handler = $this->createHandler(
            tool: new DirectWriteExampleTool(static fn (): McpLogsByContextResponse => self::createResponse()),
            readOnlyTool: false,
            directWrite: true,
            apiLogEnabled: true,
        );

        $result = $this->callDirectWriteTool($handler);

        self::assertFalse($result->isError);
        $records = $this->getSentApiLogRecords();
        self::assertCount(1, $records);
        self::assertSame(ApiLogOutcome::Ok->value, $records[0][ApiLog::FIELD_OUTCOME]);
        self::assertTrue($records[0][ApiLog::FIELD_WRITE]);
    }

    /**
     * @dataProvider failedCallProvider
     *
     * @param Closure(self): CallToolResult $callTool
     */
    public function testFailedCallIsSentWithItsErrorCodeAndOutcome(
        Closure $callTool,
        McpToolErrorCode $expectedErrorCode,
        ApiLogOutcome $expectedOutcome,
        int $expectedRecords = 1,
    ): void {
        $result = $callTool($this);

        self::assertTrue($result->isError);
        self::assertSame([], $this->insertedDocuments);
        $records = $this->getSentApiLogRecords();
        self::assertCount($expectedRecords, $records);
        $record = array_last($records);
        self::assertIsArray($record);
        self::assertSame(ApiLogEvent::ToolCall->value, $record[ApiLog::FIELD_EVENT]);
        self::assertSame($expectedErrorCode->value, $record[ApiLog::FIELD_ERROR_CODE]);
        self::assertSame($expectedOutcome->value, $record[ApiLog::FIELD_OUTCOME]);
        self::assertIsString($record[ApiLog::FIELD_ERROR]);
    }

    /**
     * @return array<string, array{0: Closure(self): CallToolResult, 1: McpToolErrorCode, 2: ApiLogOutcome, 3?: int}>
     */
    public static function failedCallProvider(): array
    {
        return [
            'tool not granted' => [
                static fn (self $test): CallToolResult => $test->callToolWithoutInput($test->createHandlerWithoutInputTool(
                    toolHandler: static fn (): McpLogsByContextResponse => throw new RuntimeException(self::MUST_NOT_RUN_MESSAGE),
                    toolGranted: false,
                    apiLogEnabled: true,
                )),
                McpToolErrorCode::ToolNotGranted,
                ApiLogOutcome::Denied,
            ],
            'access denied by the tool' => [
                static fn (self $test): CallToolResult => $test->callToolWithoutInput($test->createHandlerWithoutInputTool(
                    toolHandler: static fn (): McpLogsByContextResponse => throw new AccessDeniedException(),
                    apiLogEnabled: true,
                )),
                McpToolErrorCode::AccessDenied,
                ApiLogOutcome::Denied,
            ],
            'write limit reached' => [
                static function (self $test): CallToolResult {
                    $handler = $test->createHandler(
                        tool: new DirectWriteExampleTool(static fn (): McpLogsByContextResponse => self::createResponse()),
                        readOnlyTool: false,
                        directWrite: true,
                        rateLimiter: new RateLimiterFactory(
                            ['id' => self::RATE_LIMITER, 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'],
                            new InMemoryStorage(),
                        ),
                        apiLogEnabled: true,
                    );
                    $test->callDirectWriteTool($handler);

                    return $test->callDirectWriteTool($handler);
                },
                McpToolErrorCode::WriteLimitExceeded,
                ApiLogOutcome::Limited,
                2,
            ],
            'invalid input' => [
                static fn (self $test): CallToolResult => $test->callTool(
                    handler: $test->createHandler(
                        tool: new ExampleSearchTool(static fn (): McpLogsByContextResponse => throw new RuntimeException(self::MUST_NOT_RUN_MESSAGE)),
                        apiLogEnabled: true,
                    ),
                    toolClass: ExampleSearchTool::class,
                    toolName: ExampleSearchTool::NAME,
                    limit: self::LIMIT_INVALID,
                ),
                McpToolErrorCode::InvalidInput,
                ApiLogOutcome::Error,
            ],
            'error result of the tool' => [
                static fn (self $test): CallToolResult => $test->callTool(
                    handler: $test->createHandler(tool: new ExampleErrorResultTool(), apiLogEnabled: true),
                    toolClass: ExampleErrorResultTool::class,
                    toolName: ExampleErrorResultTool::NAME,
                ),
                McpToolErrorCode::ToolError,
                ApiLogOutcome::Error,
            ],
            'configured backend exception' => [
                static fn (self $test): CallToolResult => $test->callToolWithoutInput($test->createHandlerWithoutInputTool(
                    toolHandler: static fn (): McpLogsByContextResponse => throw new RuntimeException(self::HANDLED_EXCEPTION_MESSAGE),
                    toolErrorExceptions: [RuntimeException::class => self::BACKEND_ERROR_MESSAGE],
                    apiLogEnabled: true,
                )),
                McpToolErrorCode::BackendError,
                ApiLogOutcome::Error,
            ],
            'unknown exception' => [
                static fn (self $test): CallToolResult => $test->callToolWithoutInput($test->createHandlerWithoutInputTool(
                    toolHandler: static fn (): McpLogsByContextResponse => throw new RuntimeException(self::UNHANDLED_EXCEPTION_MESSAGE),
                    apiLogEnabled: true,
                )),
                McpToolErrorCode::InternalError,
                ApiLogOutcome::Error,
            ],
        ];
    }

    public function testClientAndConnectionOfTheSessionAreSent(): void
    {
        $handler = $this->createHandler(
            tool: new ExampleSearchTool(static fn (): McpLogsByContextResponse => self::createResponse()),
            connectionProvider: new StaticMcpConnectionProvider(new McpConnection(
                authMethod: McpAuthMethod::OAuth,
                id: self::GRANT_ID,
                clientId: self::OAUTH_CLIENT_ID,
                clientName: self::OAUTH_CLIENT_NAME,
            )),
            apiLogEnabled: true,
        );
        $session = new Session(new InMemorySessionStore());
        $session->set('client_info', ['name' => self::CLIENT_NAME, 'version' => self::CLIENT_VERSION]);
        $toolArguments = ['level' => self::LEVEL, 'limit' => self::LIMIT];

        $handler->handle(
            new ToolReference($this->createSdkTool(ExampleSearchTool::NAME), [ExampleSearchTool::class, McpToolSignatureResolver::INVOKE_METHOD]),
            $toolArguments + [
                self::SESSION_ARGUMENT => $session,
                self::REQUEST_ARGUMENT => new CallToolRequest(ExampleSearchTool::NAME, $toolArguments),
            ],
        );

        $records = $this->getSentApiLogRecords();
        self::assertCount(1, $records);
        self::assertSame(
            [ApiLog::KEY_NAME => self::CLIENT_NAME, ApiLog::KEY_VERSION => self::CLIENT_VERSION],
            $records[0][ApiLog::FIELD_CLIENT],
        );
        self::assertSame(
            [
                ApiLog::KEY_TYPE => McpAuthMethod::OAuth->value,
                ApiLog::KEY_ID => self::GRANT_ID,
                ApiLog::KEY_NAME => self::OAUTH_CLIENT_NAME,
                ApiLog::KEY_CLIENT_ID => self::OAUTH_CLIENT_ID,
            ],
            $records[0][ApiLog::FIELD_CREDENTIAL],
        );
        self::assertSame(
            [ApiLog::KEY_TYPE => ApiLogSubjectType::User->value, ApiLog::KEY_ID => self::USER_ID],
            $records[0][ApiLog::FIELD_SUBJECT],
        );
    }

    public function testDisabledApiLogSendsNothingAndWritesMcpLogs(): void
    {
        $handler = $this->createHandler(tool: new ExampleSearchTool(static fn (): McpLogsByContextResponse => self::createResponse()));

        $this->callTool(handler: $handler, toolClass: ExampleSearchTool::class, toolName: ExampleSearchTool::NAME, limit: self::LIMIT);

        self::assertSame([], $this->getSentApiLogRecords());
        self::assertCount(1, $this->insertedDocuments);
        self::assertSame(ExampleSearchTool::NAME, $this->insertedDocuments[0][McpLogger::FIELD_TOOL]);
    }

    private function callDirectWriteTool(McpToolReferenceHandler $handler): CallToolResult
    {
        $result = $handler->handle(
            new ToolReference($this->createSdkTool(DirectWriteExampleTool::NAME), [DirectWriteExampleTool::class, McpToolSignatureResolver::INVOKE_METHOD]),
            $this->createModernArguments(toolName: DirectWriteExampleTool::NAME, toolArguments: [self::TITLE_FIELD => self::TITLE]),
        );
        self::assertInstanceOf(CallToolResult::class, $result);

        return $result;
    }
}
