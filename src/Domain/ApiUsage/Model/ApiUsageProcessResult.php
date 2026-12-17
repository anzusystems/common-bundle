<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

final readonly class ApiUsageProcessResult
{
    public function __construct(
        public bool $locked,
        public int $hourlyRows,
        public int $deletedRows = 0,
    ) {
    }

    public static function createLocked(): self
    {
        return new self(locked: true, hourlyRows: 0);
    }
}
