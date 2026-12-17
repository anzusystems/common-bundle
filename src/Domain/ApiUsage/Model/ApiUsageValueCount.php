<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class ApiUsageValueCount
{
    public function __construct(
        #[Serialize]
        public ?string $value,
        #[Serialize]
        public int $count,
    ) {
    }
}
