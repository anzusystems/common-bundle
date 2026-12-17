<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Log;

use AnzuSystems\CommonBundle\Domain\User\CurrentAnzuUserProvider;
use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Log\Model\ApiLogClient;
use AnzuSystems\CommonBundle\Log\Model\ApiLogToolCall;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnectionProviderInterface;
use AnzuSystems\CommonBundle\Mcp\Security\McpToolAccessChecker;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Stateless\RequestMeta;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class McpToolCallLogger
{
    public const string CALL_LOG_MESSAGE = 'Mcp tool call.';
    public const string CONFIRMATION_ASKED_LOG_MESSAGE = 'Mcp tool confirmation asked.';

    private const string SESSION_CLIENT_INFO_KEY = 'client_info';
    private const string CLIENT_NAME_KEY = 'name';
    private const string CLIENT_VERSION_KEY = 'version';
    private const string CONTEXT_TOOL = 'tool';
    private const string CONTEXT_USER_ID = 'userId';
    private const string CONTEXT_CLIENT = 'client';
    private const string CONTEXT_PARAMS = 'params';
    private const string CONTEXT_ERROR = 'error';
    private const string CONTEXT_DURATION_MS = 'durationMs';
    private const string CONTEXT_EXCEPTION = 'exception';

    public function __construct(
        private CurrentAnzuUserProvider $currentUserProvider,
        private LoggerInterface $logger,
        private McpLogger $mcpLogger,
        private ApiLogCollector $apiLogCollector,
        private McpToolAccessChecker $toolAccessChecker,
        private bool $apiLogEnabled,
        private ?McpConnectionProviderInterface $connectionProvider = null,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     */
    public function logCall(
        string $toolName,
        array $params,
        ?string $error,
        ?McpToolErrorCode $errorCode,
        int $durationMs,
        ?CallToolResult $result,
        SessionInterface $session,
    ): void {
        $toolCall = $this->createToolCall(toolName: $toolName, params: $params, durationMs: $durationMs, session: $session);
        $this->logger->info(self::CALL_LOG_MESSAGE, [
            self::CONTEXT_TOOL => $toolName,
            self::CONTEXT_USER_ID => $toolCall->userId,
            self::CONTEXT_CLIENT => $toolCall->client?->name,
            ...$this->mcpLogger->createConnectionFields($toolCall->connection),
            self::CONTEXT_PARAMS => $params,
            self::CONTEXT_ERROR => $error,
            self::CONTEXT_DURATION_MS => $durationMs,
        ]);
        if ($this->apiLogEnabled) {
            $this->apiLogCollector->recordToolCall(
                toolCall: $toolCall,
                outcome: $errorCode?->getOutcome() ?? ApiLogOutcome::Ok,
                errorCode: $errorCode?->value,
                error: $error,
                responseBytes: $this->resolveResponseBytes($result),
            );

            return;
        }
        try {
            $this->mcpLogger->log(
                tool: $toolName,
                params: $params,
                userId: $toolCall->userId,
                durationMs: $durationMs,
                error: $error,
                client: $toolCall->client?->name,
                connection: $toolCall->connection,
            );
        } catch (Throwable $exception) {
            $this->logger->error('Mcp tool call mongo log failed.', [
                self::CONTEXT_TOOL => $toolName,
                self::CONTEXT_EXCEPTION => $exception,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    public function logConfirmationAsked(string $toolName, array $params, int $durationMs, SessionInterface $session): void
    {
        $toolCall = $this->createToolCall(toolName: $toolName, params: $params, durationMs: $durationMs, session: $session);
        $this->logger->info(self::CONFIRMATION_ASKED_LOG_MESSAGE, [
            self::CONTEXT_TOOL => $toolName,
            self::CONTEXT_USER_ID => $toolCall->userId,
            self::CONTEXT_PARAMS => $params,
            self::CONTEXT_DURATION_MS => $durationMs,
        ]);
        $this->apiLogCollector->recordConfirmation($toolCall);
    }

    public function logBackendFailure(string $toolName, Throwable $exception): void
    {
        $this->logger->error('Mcp tool call failed on backend.', [
            self::CONTEXT_TOOL => $toolName,
            self::CONTEXT_EXCEPTION => $exception,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function createToolCall(string $toolName, array $params, int $durationMs, SessionInterface $session): ApiLogToolCall
    {
        return new ApiLogToolCall(
            operation: $toolName,
            userId: $this->resolveCurrentUserId(),
            connection: $this->connectionProvider?->provideConnection(),
            client: $this->resolveClient($session),
            params: $params,
            write: $this->toolAccessChecker->isWriteTool($toolName),
            durationMs: $durationMs,
        );
    }

    private function resolveClient(SessionInterface $session): ?ApiLogClient
    {
        $meta = $session->get(RequestMeta::class);
        if ($meta instanceof RequestMeta) {
            $clientInfo = $meta->clientInfo;
            if (null === $clientInfo) {
                return null;
            }

            return ApiLogClient::create(name: $clientInfo->name, version: $clientInfo->version);
        }
        $clientInfo = $session->get(self::SESSION_CLIENT_INFO_KEY);
        if (false === is_array($clientInfo)) {
            return null;
        }
        $name = $clientInfo[self::CLIENT_NAME_KEY] ?? null;
        if (false === is_string($name)) {
            return null;
        }
        $version = $clientInfo[self::CLIENT_VERSION_KEY] ?? null;

        return ApiLogClient::create(name: $name, version: is_string($version) ? $version : null);
    }

    private function resolveResponseBytes(?CallToolResult $result): ?int
    {
        if (null === $result) {
            return null;
        }
        $responseBytes = 0;
        foreach ($result->content as $content) {
            if ($content instanceof TextContent) {
                $responseBytes += strlen($content->text);
            }
        }

        return $responseBytes;
    }

    private function resolveCurrentUserId(): ?int
    {
        try {
            return $this->currentUserProvider->getCurrentUser()
                ->getId();
        } catch (Throwable) {
            return null;
        }
    }
}
