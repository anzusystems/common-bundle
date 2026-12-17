<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageSeriesResult
{
    /**
     * @param Collection<int, ApiUsageKeySeries> $keySeries
     * @param Collection<int, ApiUsagePoint> $otherPoints
     */
    public function __construct(
        public Collection $keySeries,
        public Collection $otherPoints,
    ) {
    }
}
