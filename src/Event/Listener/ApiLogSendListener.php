<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Event\Listener;

use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

final readonly class ApiLogSendListener
{
    public function __construct(
        private ApiLogCollector $apiLogCollector,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $this->apiLogCollector->sendRecorded($event->getRequest(), $event->getResponse());
    }
}
