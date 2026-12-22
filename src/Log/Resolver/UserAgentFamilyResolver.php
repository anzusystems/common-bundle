<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Resolver;

use AnzuSystems\CommonBundle\Helper\StringHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;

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

        $token = strtok($userAgent, self::TOKEN_SEPARATORS);

        return false === $token ? self::FAMILY_UNKNOWN : mb_strtolower($token);
    }

    /**
     * @param list<ApiLogValueCount> $userAgents
     *
     * @return list<ApiLogValueCount> the most frequent family first, families with the same count by name
     */
    public function resolveFamilyCounts(array $userAgents): array
    {
        $counts = [];
        foreach ($userAgents as $userAgent) {
            $family = $this->resolve(is_string($userAgent->value) ? $userAgent->value : null);
            $counts[$family] = ($counts[$family] ?? 0) + $userAgent->count;
        }
        $familyCounts = array_map(
            static fn (int|string $family, int $count): ApiLogValueCount => new ApiLogValueCount(value: (string) $family, count: $count),
            array_keys($counts),
            $counts,
        );
        usort(
            $familyCounts,
            static fn (ApiLogValueCount $first, ApiLogValueCount $second): int => [$second->count, (string) $first->value]
                <=> [$first->count, (string) $second->value],
        );

        return $familyCounts;
    }
}
