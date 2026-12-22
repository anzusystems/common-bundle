<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\SerializerBundle\Attributes\Serialize;

final readonly class ApiLogClient
{
    public const int NAME_MAX_LENGTH = 100;
    public const int VERSION_MAX_LENGTH = 50;

    private function __construct(
        #[Serialize]
        public string $name,
        #[Serialize]
        public ?string $version,
    ) {
    }

    public static function create(string $name, ?string $version): self
    {
        return new self(
            name: mb_substr(string: $name, start: 0, length: self::NAME_MAX_LENGTH),
            version: null === $version ? null : mb_substr(string: $version, start: 0, length: self::VERSION_MAX_LENGTH),
        );
    }
}
