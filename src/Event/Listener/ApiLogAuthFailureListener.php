<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Event\Listener;

use AnzuSystems\CommonBundle\Exception\ApiLogAuthFailureExceptionInterface;
use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final readonly class ApiLogAuthFailureListener
{
    public function __construct(
        private ApiLogCollector $apiLogCollector,
    ) {
    }

    public function __invoke(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        if (false === $exception instanceof ApiLogAuthFailureExceptionInterface) {
            return;
        }
        $authFailure = $exception->getApiLogAuthFailure();
        if ($authFailure instanceof ApiLogAuthFailure) {
            $this->apiLogCollector->recordAuthFailure($authFailure);
        }
    }
}
