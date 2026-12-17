<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model\Filter;

use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use DateTimeImmutable;

final readonly class ApiLogCallFilter
{
    /**
     * @param list<ApiLogOutcome> $outcomes
     * @param list<ApiLogEvent> $events
     * @param list<string> $contextIds
     */
    public function __construct(
        public ApiLogChannel $channel,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public ?int $userId,
        public ?McpAuthMethod $credentialType,
        public ?int $credentialId,
        public ?string $credentialName,
        public ?string $operation,
        public array $outcomes,
        public array $events,
        public array $contextIds,
        public ?string $ip,
        public int $limit,
        public int $offset,
    ) {
    }
}
