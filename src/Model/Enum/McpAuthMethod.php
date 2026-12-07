<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum McpAuthMethod: string implements EnumInterface
{
    use BaseEnumTrait;

    case OAuth = 'oauth';
    case PersonalAccessToken = 'personalAccessToken';

    public const McpAuthMethod Default = self::OAuth;
}
