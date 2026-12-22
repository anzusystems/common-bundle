<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageProcessedHours
{
    /**
     * @param Collection<int, ApiLogHourlyGroup> $groups all channels of the window
     */
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public Collection $groups,
    ) {
    }
}
