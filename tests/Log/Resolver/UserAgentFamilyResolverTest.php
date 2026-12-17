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
            'client with a version' => ['claude-code/2.1', 'claude-code'],
            'compatible client' => ['Claude-User (compatible; Claude-User/1.0; +Claude-User@anthropic.com)', 'claude-user'],
            'compatible bot of a browser' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.0; +https://openai.com/gptbot)', 'gptbot'],
            'library' => ['python-requests/2.32', 'python-requests'],
            'command line tool' => ['curl/8', 'curl'],
            'browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36', UserAgentFamilyResolver::FAMILY_BROWSER],
            'client without a slash' => ['Go-http-client 1.1', 'go-http-client'],
            'empty' => ['', UserAgentFamilyResolver::FAMILY_UNKNOWN],
            'spaces' => ['   ', UserAgentFamilyResolver::FAMILY_UNKNOWN],
            'missing' => [null, UserAgentFamilyResolver::FAMILY_UNKNOWN],
        ];
    }
}
