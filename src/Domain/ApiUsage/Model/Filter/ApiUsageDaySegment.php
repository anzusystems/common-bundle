<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter;

use DateTimeImmutable;

final readonly class ApiUsageDaySegment
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public int $utcOffsetSeconds,
    ) {
    }
}
