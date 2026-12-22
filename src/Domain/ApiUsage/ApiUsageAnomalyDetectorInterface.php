<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageProcessedHours;

/**
 * Called after the recent hours are committed, still under ApiUsageProcessLock. A long detection renews the lock between
 * its steps and stops when renew() returns false; an exception fails the command.
 */
interface ApiUsageAnomalyDetectorInterface
{
    public function detect(ApiUsageProcessedHours $hours): void;
}
