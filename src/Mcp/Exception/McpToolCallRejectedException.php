<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Exception;

use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;
use RuntimeException;

abstract class McpToolCallRejectedException extends RuntimeException
{
    final protected function __construct(
        string $message,
        public readonly McpToolErrorCode $errorCode = McpToolErrorCode::Rejected,
    ) {
        parent::__construct($message);
    }
}
