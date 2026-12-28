<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageKeySeries
{
    private const string USER_KEY_FORMAT = '%s:user:%d';

    /**
     * @param Collection<int, ApiUsagePoint> $points
     */
    public function __construct(
        public McpAuthMethod $credentialType,
        public ?int $credentialId,
        public ?string $credentialName,
        public int $calls,
        public Collection $points = new ArrayCollection(),
        public ?int $userId = null,
    ) {
    }

    public function getKey(): string
    {
        if (is_int($this->userId)) {
            return sprintf(self::USER_KEY_FORMAT, $this->credentialType->value, $this->userId);
        }
        if (is_int($this->credentialId)) {
            return ApiLogCredential::createKey(type: $this->credentialType, id: $this->credentialId);
        }

        return ApiLogCredential::createClientKey(type: $this->credentialType, name: $this->credentialName);
    }

    /**
     * @param Collection<int, ApiUsagePoint> $points
     */
    public function withPoints(Collection $points): self
    {
        return clone($this, ['points' => $points]);
    }
}
