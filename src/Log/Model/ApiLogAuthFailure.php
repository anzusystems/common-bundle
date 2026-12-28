<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;

final readonly class ApiLogAuthFailure
{
    /**
     * @param array<string, mixed>|null $params
     */
    public function __construct(
        public ApiLogChannel $channel,
        public string $failureReason,
        public ?string $tokenKind = null,
        public ?McpConnection $connection = null,
        public ?int $userId = null,
        public ?array $params = null,
    ) {
    }
}
