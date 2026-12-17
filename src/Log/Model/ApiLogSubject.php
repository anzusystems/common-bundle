<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;

final readonly class ApiLogSubject
{
    public function __construct(
        public ApiLogSubjectType $type,
        public int $id,
    ) {
    }
}
