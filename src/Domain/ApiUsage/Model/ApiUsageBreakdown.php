<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class ApiUsageBreakdown
{
    public const string FIELD_COUNTRIES = 'countries';
    public const string FIELD_ASNS = 'asns';
    public const string FIELD_USER_AGENT_FAMILIES = 'userAgentFamilies';
    public const int COUNTRIES_MAX = 10;
    public const int ASNS_MAX = 10;
    public const int USER_AGENT_FAMILIES_MAX = 5;

    /**
     * @param list<ApiUsageValueCount> $countries
     * @param list<ApiUsageValueCount> $asns
     * @param list<ApiUsageValueCount> $userAgentFamilies
     */
    public function __construct(
        #[Serialize(serializedName: self::FIELD_COUNTRIES, type: ApiUsageValueCount::class)]
        public array $countries = [],
        #[Serialize(serializedName: self::FIELD_ASNS, type: ApiUsageValueCount::class)]
        public array $asns = [],
        #[Serialize(serializedName: self::FIELD_USER_AGENT_FAMILIES, type: ApiUsageValueCount::class)]
        public array $userAgentFamilies = [],
    ) {
    }
}
