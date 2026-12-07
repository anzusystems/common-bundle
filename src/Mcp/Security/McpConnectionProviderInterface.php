<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Security;

interface McpConnectionProviderInterface
{
    public function provideConnection(): ?McpConnection;
}
