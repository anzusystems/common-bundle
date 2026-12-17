<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Resolver;

use AnzuSystems\CommonBundle\Helper\StringHelper;

final readonly class UserAgentFamilyResolver
{
    public const string FAMILY_BROWSER = 'browser';
    public const string FAMILY_UNKNOWN = 'unknown';

    private const string COMPATIBLE_PATTERN = '~compatible;\s*([^/;\s)]+)/~i';
    private const string BROWSER_PREFIX = 'Mozilla/';
    private const string TOKEN_SEPARATORS = '/ ';

    public function resolve(?string $userAgent): string
    {
        $userAgent = trim((string) $userAgent);
        if (StringHelper::isEmpty($userAgent)) {
            return self::FAMILY_UNKNOWN;
        }
        if (1 === preg_match(pattern: self::COMPATIBLE_PATTERN, subject: $userAgent, matches: $matches)) {
            return mb_strtolower($matches[1]);
        }
        if (str_starts_with($userAgent, self::BROWSER_PREFIX)) {
            return self::FAMILY_BROWSER;
        }

        return mb_strtolower((string) strtok($userAgent, self::TOKEN_SEPARATORS));
    }
}
