<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum ApiLogConnectionOperation: string implements EnumInterface
{
    use BaseEnumTrait;

    case Created = 'created';
    case Revoked = 'revoked';
    case ReuseRevoked = 'reuseRevoked';
    case LeakRevoked = 'leakRevoked';
    case AutoRevoked = 'autoRevoked';

    public const ApiLogConnectionOperation Default = self::Created;
}
