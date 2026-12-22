<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Exception;

use InvalidArgumentException;

final class InvalidApiUsageRangeException extends InvalidArgumentException
{
    public const string ERROR_MESSAGE = 'api_usage_range_not_in_api_log';

    public function __construct()
    {
        parent::__construct(self::ERROR_MESSAGE);
    }
}
