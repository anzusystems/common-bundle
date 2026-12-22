<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum ApiLogSubjectType: string implements EnumInterface
{
    use BaseEnumTrait;

    case User = 'user';

    public const ApiLogSubjectType Default = self::User;
}
