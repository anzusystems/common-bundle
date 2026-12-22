<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use DateTimeImmutable;

final readonly class ApiUsageConnectionHour
{
    /**
     * @param array<string, int> $operationCalls
     */
    public function __construct(
        public DateTimeImmutable $hour,
        public int $calls,
        public array $operationCalls,
        public int $limited,
    ) {
    }
}
