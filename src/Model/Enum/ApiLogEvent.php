<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum ApiLogEvent: string implements EnumInterface
{
    use BaseEnumTrait;

    case ToolCall = 'toolCall';
    case Confirmation = 'confirmation';
    case AuthFailure = 'authFailure';
    case RateLimited = 'rateLimited';
    case AccessDenied = 'accessDenied';
    case Connection = 'connection';

    public const ApiLogEvent Default = self::ToolCall;
}
