<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Helper;

use DateTimeImmutable;
use MongoDB\BSON\UTCDateTime;
use UnexpectedValueException;

final class ApiLogResultHelper
{
    public static function createDatetime(mixed $value): DateTimeImmutable
    {
        if (false === $value instanceof UTCDateTime) {
            throw new UnexpectedValueException(sprintf('Unsupported API log date "%s".', get_debug_type($value)));
        }

        return DateTimeImmutable::createFromInterface($value->toDateTime());
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function readString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function readInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }
}
