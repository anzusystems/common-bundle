<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Event;

use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;
use Symfony\Contracts\EventDispatcher\Event;

final class ApiUsageHoursProcessedEvent extends Event
{
    /**
     * @param Collection<int, ApiLogHourlyGroup> $groups all channels of the window
     */
    public function __construct(
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $until,
        public readonly Collection $groups,
    ) {
    }
}
