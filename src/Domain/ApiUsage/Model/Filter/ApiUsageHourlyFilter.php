<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter;

use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use DateTimeImmutable;

final readonly class ApiUsageHourlyFilter
{
    public function __construct(
        public ApiLogChannel $channel,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public ?int $userId = null,
        public ?McpAuthMethod $credentialType = null,
        public ?int $credentialId = null,
        public ?string $credentialName = null,
    ) {
    }

    public function withRange(DateTimeImmutable $from, DateTimeImmutable $until): self
    {
        return clone($this, [
            'from' => $from,
            'until' => $until,
        ]);
    }
}
