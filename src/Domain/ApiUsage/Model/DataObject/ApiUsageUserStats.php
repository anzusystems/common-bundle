<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject;

use AnzuSystems\SerializerBundle\Attributes\Serialize;
use DateTimeImmutable;

final readonly class ApiUsageUserStats
{
    public function __construct(
        #[Serialize]
        public int $userId,
        #[Serialize]
        public int $calls,
        #[Serialize]
        public int $previousCalls,
        #[Serialize]
        public int $writes,
        #[Serialize]
        public int $errors,
        #[Serialize]
        public DateTimeImmutable $lastUsedAt,
    ) {
    }

    public function withPreviousCalls(int $previousCalls): self
    {
        return clone($this, ['previousCalls' => $previousCalls]);
    }
}
