<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Resolver;

use AnzuSystems\CommonBundle\Mcp\Exception\McpToolAccessRejectedException;
use AnzuSystems\CommonBundle\Mcp\Exception\McpToolArgumentsInputException;
use AnzuSystems\CommonBundle\Mcp\Exception\McpWriteRejectedException;
use AnzuSystems\CommonBundle\Mcp\Resolver\McpToolErrorResolver;
use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;
use AnzuSystems\CommonBundle\Pagination\Keyset\Exception\InvalidCursorException;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Exception\ExampleToolInputException;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

final class McpToolErrorResolverTest extends TestCase
{
    private const string TOOL_NAME = 'example_tool';
    private const string BACKEND_ERROR_MESSAGE = 'Backend is temporarily unavailable, retry the call.';

    public function testInvalidCursorIsAnInvalidCursorArgument(): void
    {
        self::assertSame(
            McpToolArgumentsInputException::createInvalidArgument(
                propertyPath: McpToolErrorResolver::CURSOR_ARGUMENT,
                message: InvalidCursorException::MESSAGE,
            )->getMessage(),
            new McpToolErrorResolver()
                ->resolveError(new InvalidCursorException())
                ?->message,
        );
    }

    /**
     * @dataProvider errorCodeProvider
     */
    public function testErrorCodeOfTheException(Throwable $exception, McpToolErrorCode $expectedErrorCode): void
    {
        self::assertSame(
            $expectedErrorCode,
            new McpToolErrorResolver([RuntimeException::class => self::BACKEND_ERROR_MESSAGE])
                ->resolveError($exception)
                ?->errorCode,
        );
    }

    /**
     * @return array<string, array{Throwable, McpToolErrorCode}>
     */
    public static function errorCodeProvider(): array
    {
        return [
            'tool not granted to the user' => [McpToolAccessRejectedException::createNotGranted(self::TOOL_NAME), McpToolErrorCode::ToolNotGranted],
            'write limit' => [
                McpWriteRejectedException::createRateLimitExceeded(
                    [self::TOOL_NAME],
                    new RateLimit(availableTokens: 0, retryAfter: new DateTimeImmutable(), accepted: false, limit: 1),
                ),
                McpToolErrorCode::WriteLimitExceeded,
            ],
            'other write rejection' => [McpWriteRejectedException::createReadOnlyMode(), McpToolErrorCode::Rejected],
            'access denied' => [new AccessDeniedException(), McpToolErrorCode::AccessDenied],
            'input exception' => [ExampleToolInputException::createExample(self::TOOL_NAME), McpToolErrorCode::InvalidInput],
            'configured backend exception' => [new RuntimeException(), McpToolErrorCode::BackendError],
        ];
    }
}
