<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageKeySeries;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use PHPUnit\Framework\TestCase;

final class ApiUsageKeySeriesTest extends TestCase
{
    private const string CLIENT_NAME = 'Claude';

    /**
     * @dataProvider keyProvider
     */
    public function testKeyOfTheConnectionOrOfTheClient(ApiUsageKeySeries $keySeries, string $expectedKey): void
    {
        self::assertSame($expectedKey, $keySeries->getKey());
    }

    /**
     * @return array<string, array{ApiUsageKeySeries, string}>
     */
    public static function keyProvider(): array
    {
        return [
            'connection' => [
                new ApiUsageKeySeries(credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_NAME, calls: 4),
                ApiLogCredential::createKey(type: McpAuthMethod::OAuth, id: 20),
            ],
            'client' => [
                new ApiUsageKeySeries(credentialType: McpAuthMethod::OAuth, credentialId: null, credentialName: self::CLIENT_NAME, calls: 4),
                ApiLogCredential::createClientKey(type: McpAuthMethod::OAuth, name: self::CLIENT_NAME),
            ],
            'client without a name' => [
                new ApiUsageKeySeries(credentialType: McpAuthMethod::PersonalAccessToken, credentialId: null, credentialName: null, calls: 1),
                ApiLogCredential::createClientKey(type: McpAuthMethod::PersonalAccessToken, name: null),
            ],
        ];
    }
}
