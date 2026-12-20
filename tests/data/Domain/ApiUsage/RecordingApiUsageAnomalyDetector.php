<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Domain\ApiUsage;

use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageAnomalyDetectorInterface;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageProcessLock;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageProcessedHours;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Util\ResourceLocker;
use Redis;
use RuntimeException;
use Symfony\Contracts\Service\ResetInterface;

final class RecordingApiUsageAnomalyDetector implements ApiUsageAnomalyDetectorInterface, ResetInterface
{
    public const string ERROR_DETECTION_FAILED = 'anomaly detection failed';

    /**
     * @var list<ApiUsageProcessedHours>
     */
    public private(set) array $detectedHours = [];

    /**
     * @var list<int>
     */
    public private(set) array $storedRowCounts = [];

    /**
     * @var list<bool>
     */
    public private(set) array $heldLocks = [];

    /**
     * @var list<bool>
     */
    public private(set) array $lockRenewals = [];
    public bool $isFailing = false;

    public function __construct(
        private readonly ApiUsageProcessLock $apiUsageProcessLock,
        private readonly ApiUsageHourlyRepository $apiUsageHourlyRepository,
        private readonly Redis $testRedis,
    ) {
    }

    public function detect(ApiUsageProcessedHours $hours): void
    {
        $this->detectedHours[] = $hours;
        $this->storedRowCounts[] = $this->apiUsageHourlyRepository->count();
        $this->heldLocks[] = (bool) $this->testRedis->exists(ResourceLocker::REDIS_LOCK_PREFIX . ApiUsageProcessLock::LOCK_NAME);
        $this->lockRenewals[] = $this->apiUsageProcessLock->renew();
        if ($this->isFailing) {
            throw new RuntimeException(self::ERROR_DETECTION_FAILED);
        }
    }

    public function reset(): void
    {
        $this->detectedHours = [];
        $this->storedRowCounts = [];
        $this->heldLocks = [];
        $this->lockRenewals = [];
        $this->isFailing = false;
    }
}
