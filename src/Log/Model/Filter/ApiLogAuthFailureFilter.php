<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model\Filter;

use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use DateTimeImmutable;

final readonly class ApiLogAuthFailureFilter
{
    /**
     * @param list<string> $failureReasons
     */
    public function __construct(
        public ApiLogChannel $channel,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public array $failureReasons,
        public int $limit,
        public int $offset,
    ) {
    }
}
