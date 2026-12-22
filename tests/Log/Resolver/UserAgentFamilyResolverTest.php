<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Resolver;

use AnzuSystems\CommonBundle\Log\Resolver\UserAgentFamilyResolver;
use PHPUnit\Framework\TestCase;

final class UserAgentFamilyResolverTest extends TestCase
{
    /**
     * @dataProvider userAgentProvider
     */
    public function testFamilyOfTheUserAgent(?string $userAgent, string $expectedFamily): void
    {
        self::assertSame($expectedFamily, new UserAgentFamilyResolver()->resolve($userAgent));
    }

    /**
     * @return array<string, array{string|null, string}>
     */
    public static function userAgentProvider(): array
    {
        return [
            'compatible client' => ['Claude-User (compatible; Claude-User/1.0; +Claude-User@anthropic.com)', 'claude-user'],
            'compatible bot of a browser' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.0; +https://openai.com/gptbot)', 'gptbot'],
            'only a slash' => ['/', UserAgentFamilyResolver::FAMILY_UNKNOWN],
        ];
    }
}
