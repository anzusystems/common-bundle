<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject;

use AnzuSystems\SerializerBundle\Attributes\Serialize;
use DateTimeImmutable;

final readonly class ApiUsagePoint
{
    public function __construct(
        #[Serialize]
        public DateTimeImmutable $at,
        #[Serialize]
        public int $calls,
    ) {
    }
}
