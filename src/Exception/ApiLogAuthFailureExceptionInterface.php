<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Exception;

use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use Throwable;

interface ApiLogAuthFailureExceptionInterface extends Throwable
{
    public function getApiLogAuthFailure(): ?ApiLogAuthFailure;
}
