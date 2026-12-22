<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

final readonly class ApiLogValueCount
{
    public function __construct(
        public int|string|null $value,
        public int $count,
    ) {
    }
}
