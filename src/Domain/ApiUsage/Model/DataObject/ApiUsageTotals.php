<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject;

use AnzuSystems\SerializerBundle\Attributes\Serialize;
use DateTimeImmutable;

final readonly class ApiUsageTotals
{
    public function __construct(
        #[Serialize]
        public int $calls = 0,
        #[Serialize]
        public int $writes = 0,
        #[Serialize]
        public int $confirmations = 0,
        #[Serialize]
        public int $errors = 0,
        #[Serialize]
        public int $denied = 0,
        #[Serialize]
        public int $limited = 0,
        #[Serialize]
        public int $authFailures = 0,
        #[Serialize]
        public int $unknownTokenFailures = 0,
        #[Serialize]
        public int $expiredTokenFailures = 0,
        #[Serialize]
        public int $activeUsers = 0,
        #[Serialize]
        public int $activeConnections = 0,
        #[Serialize]
        public int $activeOAuthConnections = 0,
        #[Serialize]
        public int $activePersonalAccessTokens = 0,
        #[Serialize]
        public ?DateTimeImmutable $lastUsedAt = null,
        #[Serialize]
        public ?string $lastUsedCredentialName = null,
    ) {
    }
}
