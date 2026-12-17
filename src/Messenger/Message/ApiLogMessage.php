<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Messenger\Message;

final readonly class ApiLogMessage
{
    /**
     * @param array<string, mixed> $record
     */
    public function __construct(
        public string $id,
        public array $record,
    ) {
    }
}
