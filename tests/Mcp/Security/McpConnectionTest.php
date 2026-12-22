<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Security;

use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use PHPUnit\Framework\TestCase;

final class McpConnectionTest extends TestCase
{
    public function testLogContextHasTheTypeAndTheIdOfTheConnection(): void
    {
        $connection = new McpConnection(authMethod: McpAuthMethod::OAuth, id: 20, clientId: 'client-id', clientName: 'Claude');

        self::assertSame([
            'credentialType' => McpAuthMethod::OAuth->value,
            'credentialId' => 20,
        ], $connection->toLogContext());
    }
}
