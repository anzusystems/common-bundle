<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Handler;

use AnzuSystems\CommonBundle\Log\Helper\AuditLogResourceHelper;
use AnzuSystems\CommonBundle\Mcp\Exception\McpWriteRejectedException;
use AnzuSystems\CommonBundle\Mcp\Handler\McpToolReferenceHandler;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpLogsByContextResponse;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpToolErrorResolver;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpToolSignatureResolver;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ExampleWritePreviewRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ExampleWriteRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Response\ExampleWritePreviewResponse;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleWritePreviewTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleWriteTool;
use Closure;
use Doctrine\ORM\OptimisticLockException;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class McpToolReferenceHandlerWritePreviewTest extends AbstractMcpToolReferenceHandlerTestCase
{
    private const string HASH_VIOLATION = 'previewHash: ' . ExampleWriteRequest::MESSAGE_PREVIEW_HASH_START . ExampleWritePreviewTool::NAME . ExampleWriteRequest::MESSAGE_PREVIEW_HASH_END;

    /**
     * @dataProvider auditLogProvider
     *
     * @param Closure(Request): mixed $toolSideEffect
     */
    public function testOnlySuccessfulWriteCallIsIncludedInAuditLogs(
        bool $readOnlyTool,
        Closure $toolSideEffect,
        bool $expectedExcluded,
    ): void {
        $request = new Request();
        AuditLogResourceHelper::excludeFromAuditLogs($request);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $handler = $this->createHandlerWithoutInputTool(
            toolHandler: static function () use ($toolSideEffect, $request): McpLogsByContextResponse {
                $toolSideEffect($request);

                return self::createResponse();
            },
            readOnlyTool: $readOnlyTool,
            requestStack: $requestStack,
        );
        $this->callToolWithoutInput($handler);

        self::assertSame($expectedExcluded, $request->attributes->has(AuditLogResourceHelper::RESOURCE_EXCLUDE_ATTR_NAME));
    }

    /**
     * @return array<string, array{bool, Closure(Request): mixed, bool}>
     */
    public static function auditLogProvider(): array
    {
        return [
            'write call is included in the audit log' => [
                false,
                static fn (Request $request): null => null,
                false,
            ],
            'read call stays excluded from the audit log' => [
                true,
                static fn (Request $request): null => null,
                true,
            ],
            'failed write call stays excluded from the audit log' => [
                false,
                static fn (Request $request): never => throw new AccessDeniedException(),
                true,
            ],
        ];
    }

    public function testInvalidPreviewHashFailsBeforeThePreview(): void
    {
        $handler = $this->createWriteHandler();

        $result = $this->callWriteTool($handler, $this->createModernArguments(toolArguments: [self::TITLE_FIELD => self::TITLE]));

        $this->assertToolError(McpToolErrorResolver::INVALID_ARGUMENTS_PREFIX . self::HASH_VIOLATION, $result);
        self::assertSame(0, $this->previewRuns);
        self::assertSame(0, $this->writeRuns);
    }

    public function testPreviewExceptionIsTheToolError(): void
    {
        $handler = $this->createWriteHandler(previewException: new AccessDeniedException(), toolErrorExceptions: []);

        $result = $this->callWriteTool($handler, $this->createModernArguments());

        $this->assertToolError(McpToolErrorResolver::ACCESS_DENIED_MESSAGE, $result);
        self::assertSame(1, $this->previewRuns);
        self::assertSame(0, $this->writeRuns);
    }

    public function testOtherPreviewHashIsRefused(): void
    {
        $handler = $this->createWriteHandler(currentState: new ExampleWritePreviewRequest());

        $result = $this->callWriteTool($handler, $this->createModernArguments());

        $this->assertToolError(McpWriteRejectedException::createPreviewStale(ExampleWritePreviewTool::NAME)->getMessage(), $result);
        self::assertSame(1, $this->previewRuns);
        self::assertSame(0, $this->writeRuns);
    }

    public function testOtherPreviewHashIsRefusedWithoutElicitationToo(): void
    {
        $handler = $this->createWriteHandler(currentState: new ExampleWritePreviewRequest());

        $result = $this->callWriteTool($handler, $this->createModernArguments(capabilities: new ClientCapabilities()));

        $this->assertToolError(McpWriteRejectedException::createPreviewStale(ExampleWritePreviewTool::NAME)->getMessage(), $result);
        self::assertSame(0, $this->writeRuns);
    }

    public function testNullPreviewHashRunsTheWriteWithoutAsking(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $handler = $this->createWriteHandler(writable: false, requestStack: $requestStack);

        $firstResult = $this->callWriteTool($handler, $this->createModernArguments());
        $secondResult = $this->callWriteTool($handler, $this->createModernArguments());

        self::assertInstanceOf(CallToolResult::class, $firstResult);
        self::assertFalse($firstResult->isError);
        self::assertSame(1, $this->previewRuns);
        self::assertSame(1, $this->writeRuns);
        self::assertInstanceOf(CallToolResult::class, $secondResult);
        self::assertSame(
            McpWriteRejectedException::createAlreadyWritten(ExampleWriteTool::NAME)->getMessage(),
            $secondResult->structuredContent[McpToolReferenceHandler::ERROR_KEY],
        );
    }

    public function testOptimisticLockOfAWriteAsksForANewPreview(): void
    {
        $handler = $this->createHandler(
            tool: new ExampleWriteTool(static function (): McpLogsByContextResponse {
                throw new OptimisticLockException(self::OPTIMISTIC_LOCK_MESSAGE, null);
            }),
            readOnlyTool: false,
            previewTool: new ExampleWritePreviewTool(
                static fn (ExampleWritePreviewRequest $request): ExampleWritePreviewResponse => new ExampleWritePreviewResponse($request->title),
            ),
        );

        $result = $this->callWriteTool($handler, $this->createModernArguments(capabilities: new ClientCapabilities()));

        $this->assertToolError(McpWriteRejectedException::createPreviewStale(ExampleWritePreviewTool::NAME)->getMessage(), $result);
    }

    public function testPreviewCalledDirectlyIsSigned(): void
    {
        $handler = $this->createWriteHandler();

        $result = $handler->handle(
            new ToolReference($this->createSdkTool(ExampleWritePreviewTool::NAME), [ExampleWritePreviewTool::class, McpToolSignatureResolver::INVOKE_METHOD]),
            $this->createModernArguments(toolName: ExampleWritePreviewTool::NAME, toolArguments: [self::TITLE_FIELD => self::TITLE]),
        );

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertSame(self::PREVIEW_HASH, $result->structuredContent[self::HASH_FIELD]);
    }
}
