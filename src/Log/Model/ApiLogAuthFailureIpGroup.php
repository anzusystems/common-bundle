<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use DateTimeImmutable;

final readonly class ApiLogAuthFailureIpGroup
{
    public const int REASONS_MAX = 10;
    public const int USER_AGENTS_MAX = 20;

    /**
     * @param list<ApiLogValueCount> $reasons
     * @param list<ApiLogValueCount> $userAgents
     */
    public function __construct(
        public string $ip,
        public ?string $country,
        public ?int $asn,
        public int $count,
        public DateTimeImmutable $lastAt,
        public array $reasons,
        public array $userAgents = [],
    ) {
    }

    /**
     * @param list<ApiLogValueCount> $userAgents
     */
    public function withUserAgents(array $userAgents): self
    {
        return clone($this, ['userAgents' => $userAgents]);
    }
}
