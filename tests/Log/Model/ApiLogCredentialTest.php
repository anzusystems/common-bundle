<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Model;

use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use PHPUnit\Framework\TestCase;

final class ApiLogCredentialTest extends TestCase
{
    private const string TOKEN_A = 'Token A';

    /**
     * @dataProvider clientKeyProvider
     */
    public function testClientKeyIsTheTypeAndTheName(McpAuthMethod $type, ?string $name, string $expectedKey): void
    {
        self::assertSame($expectedKey, ApiLogCredential::createClientKey(type: $type, name: $name));
    }

    /**
     * @return array<string, array{McpAuthMethod, string|null, string}>
     */
    public static function clientKeyProvider(): array
    {
        return [
            'oauth client' => [McpAuthMethod::OAuth, 'Claude', 'oauth:Claude'],
            'personal access token' => [McpAuthMethod::PersonalAccessToken, self::TOKEN_A, 'personalAccessToken:' . self::TOKEN_A],
            'without a name' => [McpAuthMethod::OAuth, null, 'oauth:'],
        ];
    }

    public function testKeyOfTheConnectionIsTheKeyOfItsCredential(): void
    {
        $connection = new McpConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 12, clientId: null, clientName: self::TOKEN_A);

        self::assertSame('personalAccessToken:12', $connection->getKey());
        self::assertSame(ApiLogCredential::createFromConnection($connection)->getKey(), $connection->getKey());
    }

    public function testNameOfTheConnectionIsTakenOverWithoutTheSpacesAroundIt(): void
    {
        $connection = new McpConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 12, clientId: null, clientName: ' ' . self::TOKEN_A . ' ');

        self::assertSame(self::TOKEN_A, ApiLogCredential::createFromConnection($connection)->name);
    }
}
