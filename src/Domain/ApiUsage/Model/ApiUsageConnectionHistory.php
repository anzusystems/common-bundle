<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;

final readonly class ApiUsageConnectionHistory
{
    /**
     * @param list<ApiUsageConnectionHour> $hours
     * @param list<string|null> $countries
     * @param list<int|null> $asns
     * @param list<string> $userAgentFamilies
     */
    public function __construct(
        public McpAuthMethod $credentialType,
        public int $credentialId,
        public array $hours,
        public array $countries,
        public array $asns,
        public array $userAgentFamilies,
    ) {
    }
}
