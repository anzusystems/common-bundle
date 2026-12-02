<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Mcp\Security;

use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnectionProviderInterface;

final readonly class StaticMcpConnectionProvider implements McpConnectionProviderInterface
{
    public function __construct(
        private ?McpConnection $connection,
    ) {
    }

    public function provideConnection(): ?McpConnection
    {
        return $this->connection;
    }
}
