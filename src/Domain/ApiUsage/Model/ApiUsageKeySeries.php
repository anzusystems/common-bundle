<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageKeySeries
{
    /**
     * @param Collection<int, ApiUsagePoint> $points
     */
    public function __construct(
        public McpAuthMethod $credentialType,
        public ?int $credentialId,
        public ?string $credentialName,
        public int $calls,
        public Collection $points = new ArrayCollection(),
    ) {
    }

    /**
     * @param Collection<int, ApiUsagePoint> $points
     */
    public function withPoints(Collection $points): self
    {
        return clone($this, ['points' => $points]);
    }
}
