<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum ApiUsageSeriesBy: string implements EnumInterface
{
    use BaseEnumTrait;

    case Client = 'client';
    case Connection = 'connection';

    public const ApiUsageSeriesBy Default = self::Client;
}
