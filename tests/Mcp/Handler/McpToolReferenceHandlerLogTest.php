<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Handler;

use AnzuSystems\CommonBundle\Log\Helper\AuditLogResourceHelper;
use AnzuSystems\CommonBundle\Mcp\Handler\McpToolReferenceHandler;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogger;
use AnzuSystems\CommonBundle\Mcp\Log\McpToolCallLogger;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpLogsByContextResponse;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpToolSignatureResolver;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnectionProviderInterface;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Security\StaticMcpConnectionProvider;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleErrorResultTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleErrorResultWithoutKeyTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleSearchTool;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Implementation;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use Mcp\Server\Stateless\RequestMeta;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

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
}
