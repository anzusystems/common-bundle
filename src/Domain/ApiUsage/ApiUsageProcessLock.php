<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage;

use AnzuSystems\CommonBundle\Exception\ResourceLockedException;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Log\Repository\ApiLogHourlyRepository;
use AnzuSystems\CommonBundle\Util\ResourceLocker;

final readonly class ApiUsageProcessLock
{
    public const string LOCK_NAME = 'api_usage_process';
    // The lock is renewed before each read of the hourly groups, so it outlasts all their aggregations.
    public const float LOCK_TTL_SECONDS = ApiLogHourlyRepository::HOURLY_GROUPS_AGGREGATIONS * ApiLogFinder::HOURLY_GROUPS_MAX_TIME_MS / 1_000
        + self::ROWS_REPLACE_SECONDS;

    private const float ROWS_REPLACE_SECONDS = 180.0;

    public function __construct(
        private ResourceLocker $resourceLocker,
    ) {
    }

    /**
     * Takes the lock when this process does not hold it yet; false means another process holds it.
     *
     * @phpstan-impure
     */
    public function renew(): bool
    {
        try {
            return $this->resourceLocker->lock(resource: self::LOCK_NAME, blocking: false, ttl: self::LOCK_TTL_SECONDS);
        } catch (ResourceLockedException) {
            return false;
        }
    }

    public function release(): void
    {
        $this->resourceLocker->unLock(self::LOCK_NAME);
    }
}
