<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Exception;

use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;
use RuntimeException;

abstract class McpToolCallRejectedException extends RuntimeException
{
    public protected(set) McpToolErrorCode $errorCode = McpToolErrorCode::Rejected;

    final protected function __construct(string $message)
    {
        parent::__construct($message);
    }
}
