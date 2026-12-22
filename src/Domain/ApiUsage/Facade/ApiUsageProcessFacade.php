<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Facade;

use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageAnomalyDetectorInterface;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageProcessLock;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Manager\ApiUsageHourlyManager;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageHourDigest;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageProcessedHours;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageProcessResult;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use AnzuSystems\CommonBundle\Exception\InvalidApiUsageRangeException;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\Collection;
use RuntimeException;
use Throwable;

final readonly class ApiUsageProcessFacade
{
    public const string ERROR_REPLACE_FAILED = 'api_usage_hourly_replace_failed';

    private const int DELETE_BATCH_SIZE = 10_000;
    private const int RECENT_HOURS = 3;
    private const string TIMEZONE_UTC = 'UTC';
    private const string NEXT_HOUR = '+1 hour';
    private const string NEXT_DAY = '+1 day';
    private const string DAYS_BACK_FORMAT = '-%d days';

    public function __construct(
        private ApiLogFinder $apiLogFinder,
        private ApiUsageHourlyFactory $apiUsageHourlyFactory,
        private ApiUsageHourlyManager $apiUsageHourlyManager,
        private ApiUsageHourlyRepository $apiUsageHourlyRepository,
        private ApiUsageProcessLock $apiUsageProcessLock,
        private ?ApiUsageAnomalyDetectorInterface $anomalyDetector = null,
        private ?int $usageHourlyRetentionDays = null,
    ) {
    }

    public function processRecentHours(): ApiUsageProcessResult
    {
        $until = $this->createStartOfCurrentHour()->modify(self::NEXT_HOUR);
        $from = $until->modify(sprintf('-%d hours', self::RECENT_HOURS));
        if (false === $this->apiUsageProcessLock->renew()) {
            return ApiUsageProcessResult::createLocked();
        }
        try {
            $groups = $this->apiLogFinder->findHourlyGroups(from: $from, until: $until);
            $hourlyRows = $this->replaceChangedHours(from: $from, until: $until, groups: $groups);
            if (false === $this->apiUsageProcessLock->renew()) {
                return new ApiUsageProcessResult(locked: true, hourlyRows: $hourlyRows);
            }
            $this->anomalyDetector?->detect(new ApiUsageProcessedHours(from: $from, until: $until, groups: $groups));

            return new ApiUsageProcessResult(locked: false, hourlyRows: $hourlyRows);
        } finally {
            $this->apiUsageProcessLock->release();
        }
    }

    /**
     * Replaces also the hours whose digest did not change: a manual recompute repairs values the digest does not cover, such
     * as the name of a connection.
     *
     * @throws InvalidApiUsageRangeException
     */
    public function processDays(DateTimeImmutable $firstDay, DateTimeImmutable $lastDay): ApiUsageProcessResult
    {
        if (false === $this->isRangeInApiLog(firstDay: $firstDay, lastDay: $lastDay)) {
            throw new InvalidApiUsageRangeException();
        }
        try {
            return $this->replaceDays(firstDay: $firstDay, lastDay: $lastDay, onlyChangedHours: false);
        } finally {
            $this->apiUsageProcessLock->release();
        }
    }

    public function processYesterday(): ApiUsageProcessResult
    {
        $today = $this->createStartOfToday();
        $yesterday = $today->modify('-1 day');
        try {
            $result = $this->replaceDays(firstDay: $yesterday, lastDay: $yesterday, onlyChangedHours: true);
            if ($result->locked || null === $this->usageHourlyRetentionDays) {
                return $result;
            }

            return $this->deleteExpiredHours(
                before: $today->modify(sprintf(self::DAYS_BACK_FORMAT, $this->usageHourlyRetentionDays)),
                hourlyRows: $result->hourlyRows,
            );
        } finally {
            $this->apiUsageProcessLock->release();
        }
    }

    private function isRangeInApiLog(DateTimeImmutable $firstDay, DateTimeImmutable $lastDay): bool
    {
        $today = $this->createStartOfToday();
        $firstWholeDay = $today->modify(sprintf(self::DAYS_BACK_FORMAT, ApiLog::RETENTION_DAYS - 1));

        return $firstDay >= $firstWholeDay && $lastDay >= $firstDay && $lastDay <= $today;
    }

    private function replaceDays(DateTimeImmutable $firstDay, DateTimeImmutable $lastDay, bool $onlyChangedHours): ApiUsageProcessResult
    {
        $hourlyRows = 0;
        $until = $lastDay->modify(self::NEXT_DAY);
        for ($hour = $firstDay; $hour < $until; $hour = $hour->modify(self::NEXT_HOUR)) {
            if (false === $this->apiUsageProcessLock->renew()) {
                return new ApiUsageProcessResult(locked: true, hourlyRows: $hourlyRows);
            }
            $nextHour = $hour->modify(self::NEXT_HOUR);
            $groups = $this->apiLogFinder->findHourlyGroups(from: $hour, until: $nextHour);
            $hourlyRows += $onlyChangedHours
                ? $this->replaceChangedHours(from: $hour, until: $nextHour, groups: $groups)
                : $this->replaceHours(hours: [$hour], rows: $this->apiUsageHourlyFactory->createFromGroups($groups))
            ;
        }

        return new ApiUsageProcessResult(locked: false, hourlyRows: $hourlyRows);
    }

    private function deleteExpiredHours(DateTimeImmutable $before, int $hourlyRows): ApiUsageProcessResult
    {
        $deletedRows = 0;
        do {
            $deleted = $this->apiUsageHourlyRepository->deleteBatchByHourBefore(before: $before, batchSize: self::DELETE_BATCH_SIZE);
            $deletedRows += $deleted;
            if (false === $this->apiUsageProcessLock->renew()) {
                return new ApiUsageProcessResult(locked: true, hourlyRows: $hourlyRows, deletedRows: $deletedRows);
            }
        } while (self::DELETE_BATCH_SIZE === $deleted);

        return new ApiUsageProcessResult(locked: false, hourlyRows: $hourlyRows, deletedRows: $deletedRows);
    }

    /**
     * @param Collection<int, ApiLogHourlyGroup> $groups
     */
    private function replaceChangedHours(DateTimeImmutable $from, DateTimeImmutable $until, Collection $groups): int
    {
        $rows = $this->apiUsageHourlyFactory->createFromGroups($groups);

        return $this->replaceHours(hours: $this->findChangedHours(from: $from, until: $until, rows: $rows), rows: $rows);
    }

    /**
     * @param list<DateTimeImmutable> $hours
     * @param Collection<int, AbstractApiUsageHourly> $rows
     */
    private function replaceHours(array $hours, Collection $rows): int
    {
        if (empty($hours)) {
            return 0;
        }
        $hourlyRows = 0;
        $this->apiUsageHourlyManager->beginTransaction();
        try {
            foreach ($hours as $hour) {
                $this->apiUsageHourlyRepository->deleteAllByHourRange(from: $hour, until: $hour->modify(self::NEXT_HOUR));
                $hourlyRows += $this->apiUsageHourlyRepository->insertAll($this->filterRowsOfHour(rows: $rows, hour: $hour));
            }
            $this->apiUsageHourlyManager->commit();
        } catch (Throwable $exception) {
            if ($this->apiUsageHourlyManager->isTransactionActive()) {
                $this->apiUsageHourlyManager->rollback();
            }

            throw new RuntimeException(message: self::ERROR_REPLACE_FAILED, code: 0, previous: $exception);
        }

        return $hourlyRows;
    }

    /**
     * @param Collection<int, AbstractApiUsageHourly> $rows
     *
     * @return list<DateTimeImmutable>
     */
    private function findChangedHours(DateTimeImmutable $from, DateTimeImmutable $until, Collection $rows): array
    {
        $storedDigests = $this->apiUsageHourlyRepository->findAllHourDigestsByHourRange(from: $from, until: $until);
        $changedHours = [];
        for ($hour = $from; $hour < $until; $hour = $hour->modify(self::NEXT_HOUR)) {
            $rowsOfHour = $this->filterRowsOfHour(rows: $rows, hour: $hour);
            $storedDigest = $storedDigests->findFirst(
                static fn (int $key, ApiUsageHourDigest $digest): bool => $digest->hour->getTimestamp() === $hour->getTimestamp(),
            );
            if ($this->isHourUnchanged(hour: $hour, rowsOfHour: $rowsOfHour, storedDigest: $storedDigest)) {
                continue;
            }
            $changedHours[] = $hour;
        }

        return $changedHours;
    }

    /**
     * @param Collection<int, AbstractApiUsageHourly> $rowsOfHour
     */
    private function isHourUnchanged(DateTimeImmutable $hour, Collection $rowsOfHour, ?ApiUsageHourDigest $storedDigest): bool
    {
        if (null === $storedDigest) {
            return $rowsOfHour->isEmpty();
        }

        return ApiUsageHourDigest::createFromRows(hour: $hour, rows: $rowsOfHour)->equals($storedDigest);
    }

    /**
     * @param Collection<int, AbstractApiUsageHourly> $rows
     *
     * @return Collection<int, AbstractApiUsageHourly>
     */
    private function filterRowsOfHour(Collection $rows, DateTimeImmutable $hour): Collection
    {
        return $rows->filter(
            static fn (AbstractApiUsageHourly $row): bool => $row->getHour()->getTimestamp() === $hour->getTimestamp(),
        );
    }

    private function createStartOfCurrentHour(): DateTimeImmutable
    {
        $now = new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE_UTC));

        return $now->setTime(hour: (int) $now->format('G'), minute: 0);
    }

    private function createStartOfToday(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone(self::TIMEZONE_UTC));
    }
}
