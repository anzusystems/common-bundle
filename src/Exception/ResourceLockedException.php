<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Exception;

use RuntimeException;

final class ResourceLockedException extends RuntimeException
{
    public const string ERROR_MESSAGE = 'locked_by_another_process';
}
