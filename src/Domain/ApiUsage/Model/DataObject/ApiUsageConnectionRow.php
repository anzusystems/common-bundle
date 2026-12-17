<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject;

use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\SerializerBundle\Attributes\Serialize;
use DateTimeImmutable;

final readonly class ApiUsageConnectionRow
{
    /**
     * @param list<string> $countries
     */
    public function __construct(
        #[Serialize]
        public McpAuthMethod $credentialType,
        #[Serialize]
        public int $credentialId,
        #[Serialize]
        public ?string $credentialName,
        #[Serialize]
        public ?int $userId,
        #[Serialize]
        public int $calls,
        #[Serialize]
        public int $errors,
        #[Serialize]
        public array $countries,
        #[Serialize]
        public ?DateTimeImmutable $lastUsedAt,
    ) {
    }

    /**
     * @param list<string> $countries
     */
    public function withCountries(array $countries): self
    {
        return clone($this, ['countries' => $countries]);
    }
}
