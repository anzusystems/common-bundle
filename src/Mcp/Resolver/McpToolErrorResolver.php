<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Resolver;

use AnzuSystems\CommonBundle\Exception\ValidationException;
use AnzuSystems\CommonBundle\Mcp\Exception\McpToolCallRejectedException;
use AnzuSystems\CommonBundle\Mcp\Exception\McpToolInputException;
use AnzuSystems\CommonBundle\Mcp\Model\McpToolError;
use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;
use AnzuSystems\CommonBundle\Pagination\Keyset\Exception\InvalidCursorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Throwable;

final readonly class McpToolErrorResolver
{
    public const string ACCESS_DENIED_MESSAGE = 'Access denied — the current MCP user is not allowed to access the requested resource.';
    public const string INVALID_ARGUMENTS_PREFIX = 'Invalid arguments: ';
    public const string VIOLATION_FORMAT = '%s: %s';
    public const string CURSOR_ARGUMENT = 'cursor';

    private const string VIOLATION_SEPARATOR = ' ';

    /**
     * @param array<class-string<Throwable>, string> $toolErrorExceptions
     */
    public function __construct(
        private array $toolErrorExceptions = [],
    ) {
    }

    /**
     * @return McpToolError|null null for an unexpected exception, an internal error
     */
    public function resolveError(Throwable $exception): ?McpToolError
    {
        return match (true) {
            $exception instanceof McpToolCallRejectedException => new McpToolError(message: $exception->getMessage(), errorCode: $exception->errorCode),
            $exception instanceof McpToolInputException => $this->createInvalidInputError($exception->getMessage()),
            $exception instanceof ValidationException => $this->createInvalidInputError($this->formatValidationException($exception)),
            $exception instanceof InvalidCursorException => $this->createInvalidInputError($this->formatInvalidArguments([
                sprintf(self::VIOLATION_FORMAT, self::CURSOR_ARGUMENT, $exception->getMessage()),
            ])),
            $exception instanceof AccessDeniedException => new McpToolError(message: self::ACCESS_DENIED_MESSAGE, errorCode: McpToolErrorCode::AccessDenied),
            default => $this->resolveBackendError($exception),
        };
    }

    public function resolveBackendMessage(Throwable $exception): ?string
    {
        foreach ($this->toolErrorExceptions as $exceptionClass => $message) {
            if ($exception instanceof $exceptionClass) {
                return $message;
            }
        }

        return null;
    }

    public function resolveViolationsMessage(ConstraintViolationListInterface $violations): string
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = sprintf(self::VIOLATION_FORMAT, $violation->getPropertyPath(), $violation->getMessage());
        }

        return $this->formatInvalidArguments($messages);
    }

    private function resolveBackendError(Throwable $exception): ?McpToolError
    {
        $message = $this->resolveBackendMessage($exception);

        return is_string($message) ? new McpToolError(message: $message, errorCode: McpToolErrorCode::BackendError) : null;
    }

    private function createInvalidInputError(string $message): McpToolError
    {
        return new McpToolError(message: $message, errorCode: McpToolErrorCode::InvalidInput);
    }

    private function formatValidationException(ValidationException $exception): string
    {
        $messages = [];
        foreach ($exception->getFormattedErrors() as $field => $fieldMessages) {
            foreach ($fieldMessages as $fieldMessage) {
                $messages[] = sprintf(self::VIOLATION_FORMAT, $field, $fieldMessage);
            }
        }

        return $this->formatInvalidArguments($messages);
    }

    /**
     * @param list<string> $messages
     */
    private function formatInvalidArguments(array $messages): string
    {
        return self::INVALID_ARGUMENTS_PREFIX . implode(self::VIOLATION_SEPARATOR, $messages);
    }
}
