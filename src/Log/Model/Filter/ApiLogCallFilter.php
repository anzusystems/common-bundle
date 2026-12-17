<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model\Filter;

use AnzuSystems\SerializerBundle\Attributes\Serialize;

final class ApiLogCallFilter extends AbstractApiLogCallFilter
{
    #[Serialize]
    public ?int $userId = null;
}
