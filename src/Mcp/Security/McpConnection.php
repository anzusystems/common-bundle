<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Security;

use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class McpConnection
{
    public function __construct(
        #[Serialize]
        public McpAuthMethod $authMethod,
        #[Serialize]
        public int $id,
        #[Serialize]
        public ?string $clientId,
        #[Serialize]
        public string $clientName,
    ) {
    }

    public function getKey(): string
    {
        return ApiLogCredential::createKey(type: $this->authMethod, id: $this->id);
    }

    /**
     * @return array{credentialType: string, credentialId: int}
     */
    public function toLogContext(): array
    {
        return [
            'credentialType' => $this->authMethod->value,
            'credentialId' => $this->id,
        ];
    }
}
