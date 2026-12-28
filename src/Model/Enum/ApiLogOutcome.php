<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum ApiLogOutcome: string implements EnumInterface
{
    use BaseEnumTrait;

    case Ok = 'ok';
    case Error = 'error';
    case ClientError = 'clientError';
    case Denied = 'denied';
    case Limited = 'limited';
    case Unauthenticated = 'unauthenticated';
    case Confirmation = 'confirmation';

    public const ApiLogOutcome Default = self::Ok;
}
