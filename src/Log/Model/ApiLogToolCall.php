<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;

final readonly class ApiLogToolCall
{
    /**
     * @param array<array-key, mixed> $params
     */
    public function __construct(
        public string $operation,
        public ?int $userId,
        public ?McpConnection $connection,
        public ?ApiLogClient $client,
        public array $params,
        public bool $write,
        public int $durationMs,
    ) {
    }
}
