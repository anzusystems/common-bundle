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

    public function createPreviousPeriodFilter(): self
    {
        $periodSeconds = $this->until->getTimestamp() - $this->from->getTimestamp();

        return clone($this, [
            'from' => $this->from->modify(sprintf('-%d seconds', $periodSeconds)),
            'until' => $this->from,
        ]);
    }
}
