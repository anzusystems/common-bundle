<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject;

use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class ApiUsageClientStats
{
    public function __construct(
        #[Serialize]
        public McpAuthMethod $credentialType,
        #[Serialize]
        public ?string $credentialName,
        #[Serialize]
        public int $connections,
        #[Serialize]
        public int $users,
        #[Serialize]
        public int $calls,
        #[Serialize]
        public int $errors,
    ) {
    }
}
