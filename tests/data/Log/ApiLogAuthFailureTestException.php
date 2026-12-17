<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Log;

use AnzuSystems\CommonBundle\Exception\ApiLogAuthFailureExceptionInterface;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class ApiLogAuthFailureTestException extends AuthenticationException implements ApiLogAuthFailureExceptionInterface
{
    private ?ApiLogAuthFailure $apiLogAuthFailure = null;

    public static function create(?ApiLogAuthFailure $apiLogAuthFailure): self
    {
        $exception = new self();
        $exception->apiLogAuthFailure = $apiLogAuthFailure;

        return $exception;
    }

    public function getApiLogAuthFailure(): ?ApiLogAuthFailure
    {
        return $this->apiLogAuthFailure;
    }
}
