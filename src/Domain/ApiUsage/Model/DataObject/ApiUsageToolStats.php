<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject;

use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class ApiUsageToolStats
{
    public function __construct(
        #[Serialize]
        public string $operation,
        #[Serialize]
        public int $calls,
        #[Serialize]
        public int $errors,
        #[Serialize]
        public int $durationMsAvg,
        #[Serialize]
        public int $durationMsMax,
    ) {
    }
}
