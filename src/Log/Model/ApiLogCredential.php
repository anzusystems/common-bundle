<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class ApiLogCredential
{
    private const string KEY_FORMAT = '%s:%d';

    public function __construct(
        #[Serialize]
        public McpAuthMethod $type,
        #[Serialize]
        public int $id,
        #[Serialize]
        public string $name,
        #[Serialize]
        public ?string $clientId,
    ) {
    }

    public static function createFromConnection(McpConnection $connection): self
    {
        return new self(
            type: $connection->authMethod,
            id: $connection->id,
            name: $connection->clientName,
            clientId: $connection->clientId,
        );
    }

    public static function createKey(McpAuthMethod $type, int $id): string
    {
        return sprintf(self::KEY_FORMAT, $type->value, $id);
    }

    public function getKey(): string
    {
        return self::createKey(type: $this->type, id: $this->id);
    }
}
