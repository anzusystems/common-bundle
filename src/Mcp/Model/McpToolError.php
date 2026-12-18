<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Model;

use AnzuSystems\CommonBundle\Model\Enum\McpToolErrorCode;

final readonly class McpToolError
{
    public function __construct(
        public string $message,
        public McpToolErrorCode $errorCode,
    ) {
    }
}
