<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum ApiLogChannel: string implements EnumInterface
{
    use BaseEnumTrait;

    case Mcp = 'mcp';
    case Ext = 'ext';

    public const ApiLogChannel Default = self::Mcp;
}
