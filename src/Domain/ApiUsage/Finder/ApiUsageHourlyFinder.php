<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Finder;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageConnectionHistory;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageConnectionHour;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageKeySeries;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageSeriesResult;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageClientStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageConnectionStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageToolStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageTotals;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageUserStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Enum\ApiUsageSeriesBy;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageDaySegment;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageHourlyFilter;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Helper\CollectionHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageHourlyFinder
{
    private const int SECONDS_PER_DAY = 86_400;

    public function __construct(
        private ApiUsageHourlyRepository $apiUsageHourlyRepository,
    ) {
    }

    public function findTotals(ApiUsageHourlyFilter $filter): ApiUsageTotals
    {
        return $this->apiUsageHourlyRepository->findTotalsByFilter($filter);
    }

    /**
     * @param list<ApiUsageDaySegment> $daySegments empty = UTC hours
     */
    public function findSeries(ApiUsageHourlyFilter $filter, ApiUsageSeriesBy $seriesBy, int $limit, array $daySegments = []): ApiUsageSeriesResult
    {
        $keySeries = $this->apiUsageHourlyRepository->findAllSeriesKeysByFilter(filter: $filter, seriesBy: $seriesBy, limit: $limit);
        $segments = empty($daySegments) ? [null] : $daySegments;

        return new ApiUsageSeriesResult(
            keySeries: $this->findKeySeriesWithPoints(filter: $filter, seriesBy: $seriesBy, keySeries: $keySeries, segments: $segments),
            otherPoints: $this->findOtherPoints(filter: $filter, seriesBy: $seriesBy, keySeries: $keySeries, limit: $limit, segments: $segments),
        );
    }

    /**
     * @return Collection<int, ApiUsageUserStats>
     */
    public function findUserStats(ApiUsageHourlyFilter $filter, ApiUsageHourlyFilter $previousFilter, int $limit): Collection
    {
        $userStats = $this->apiUsageHourlyRepository->findAllUserStatsByFilter(filter: $filter, limit: $limit);
        /** @var list<int> $userIds */
        $userIds = CollectionHelper::traversableToIds($userStats, static fn (ApiUsageUserStats $stats): int => $stats->userId);
        $previousCalls = $this->apiUsageHourlyRepository->findCallsByUserIds(filter: $previousFilter, userIds: $userIds);

        return $userStats->map(
            static fn (ApiUsageUserStats $stats): ApiUsageUserStats => $stats->withPreviousCalls($previousCalls[$stats->userId] ?? 0),
        );
    }

    /**
     * @return Collection<int, ApiUsageToolStats>
     */
    public function findToolStats(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        return $this->apiUsageHourlyRepository->findAllToolStatsByFilter(filter: $filter, limit: $limit);
    }

    /**
     * @return Collection<int, ApiUsageClientStats>
     */
    public function findClientStats(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        return $this->apiUsageHourlyRepository->findAllClientStatsByFilter(filter: $filter, limit: $limit);
    }

    /**
     * @return Collection<int, ApiUsageConnectionStats>
     */
    public function findConnectionStats(ApiUsageHourlyFilter $filter): Collection
    {
        return $this->apiUsageHourlyRepository->findAllConnectionStatsByFilter($filter);
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     * @param list<string> $operations
     *
     * @return Collection<string, ApiUsageConnectionHistory> keyed by ApiLogCredential::getKey()
     */
    public function findConnectionHistories(
        ApiLogChannel $channel,
        Collection $credentials,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        array $operations,
    ): Collection {
        $hours = $this->apiUsageHourlyRepository->findConnectionHoursByCredentials(
            channel: $channel,
            credentials: $credentials,
            from: $from,
            until: $until,
            operations: $operations,
        );
        $countries = $this->apiUsageHourlyRepository->findCountriesByCredentials(channel: $channel, credentials: $credentials, from: $from, until: $until);
        $asns = $this->apiUsageHourlyRepository->findAsnsByCredentials(channel: $channel, credentials: $credentials, from: $from, until: $until);
        $userAgentFamilies = $this->apiUsageHourlyRepository->findUserAgentFamiliesByCredentials(channel: $channel, credentials: $credentials, from: $from, until: $until);
        $histories = new ArrayCollection();
        foreach ($credentials as $credential) {
            $key = $credential->getKey();
            /** @var Collection<int, ApiUsageConnectionHour> $connectionHours */
            $connectionHours = $hours->get($key) ?? new ArrayCollection();
            $histories->set($key, new ApiUsageConnectionHistory(
                credentialType: $credential->type,
                credentialId: $credential->id,
                hours: $connectionHours->getValues(),
                countries: $countries[$key] ?? [],
                asns: $asns[$key] ?? [],
                userAgentFamilies: $userAgentFamilies[$key] ?? [],
            ));
        }

        return $histories;
    }

    /**
     * @param Collection<int, ApiUsageKeySeries> $keySeries
     * @param non-empty-list<ApiUsageDaySegment|null> $segments
     *
     * @return Collection<int, ApiUsageKeySeries>
     */
    private function findKeySeriesWithPoints(ApiUsageHourlyFilter $filter, ApiUsageSeriesBy $seriesBy, Collection $keySeries, array $segments): Collection
    {
        $pointsByKey = [];
        foreach ($segments as $segmentIndex => $daySegment) {
            $segmentSeries = $this->apiUsageHourlyRepository->findAllSeriesPointsByFilter(
                filter: $filter,
                seriesBy: $seriesBy,
                keySeries: $keySeries,
                daySegment: $daySegment,
            );
            foreach ($segmentSeries as $index => $series) {
                $pointsByKey[$index] = $this->addPoints(
                    points: $pointsByKey[$index] ?? [],
                    newPoints: $series->points,
                    daySegment: $daySegment,
                    previousSegment: $segments[$segmentIndex - 1] ?? null,
                );
            }
        }
        /** @var Collection<int, ApiUsageKeySeries> $keySeriesWithPoints */
        $keySeriesWithPoints = new ArrayCollection();
        foreach ($keySeries as $index => $series) {
            $keySeriesWithPoints->add($series->withPoints(new ArrayCollection(array_values($pointsByKey[$index] ?? []))));
        }

        return $keySeriesWithPoints;
    }

    /**
     * @param Collection<int, ApiUsageKeySeries> $keySeries
     * @param non-empty-list<ApiUsageDaySegment|null> $segments
     *
     * @return Collection<int, ApiUsagePoint>
     */
    private function findOtherPoints(
        ApiUsageHourlyFilter $filter,
        ApiUsageSeriesBy $seriesBy,
        Collection $keySeries,
        int $limit,
        array $segments,
    ): Collection {
        if ($keySeries->count() < $limit) {
            return new ArrayCollection();
        }
        $otherPoints = [];
        foreach ($segments as $segmentIndex => $daySegment) {
            $otherPoints = $this->addPoints(
                points: $otherPoints,
                newPoints: $this->apiUsageHourlyRepository->findAllOtherPointsByFilter(
                    filter: $filter,
                    seriesBy: $seriesBy,
                    keySeries: $keySeries,
                    daySegment: $daySegment,
                ),
                daySegment: $daySegment,
                previousSegment: $segments[$segmentIndex - 1] ?? null,
            );
        }

        return new ArrayCollection(array_values($otherPoints));
    }

    /**
     * @param array<int, ApiUsagePoint> $points
     * @param iterable<ApiUsagePoint> $newPoints
     *
     * @return array<int, ApiUsagePoint>
     */
    private function addPoints(array $points, iterable $newPoints, ?ApiUsageDaySegment $daySegment, ?ApiUsageDaySegment $previousSegment): array
    {
        foreach ($newPoints as $point) {
            $key = $this->createPointKey(point: $point, daySegment: $daySegment);
            $points[$key] = new ApiUsagePoint(
                at: $this->resolvePointAt(point: $point, daySegment: $daySegment, previousSegment: $previousSegment),
                calls: ($points[$key]->calls ?? 0) + $point->calls,
            );
        }

        return $points;
    }

    /**
     * A change of the time offset splits its day into two segments; the midnight of that day has the offset of the
     * earlier one.
     */
    private function resolvePointAt(ApiUsagePoint $point, ?ApiUsageDaySegment $daySegment, ?ApiUsageDaySegment $previousSegment): DateTimeImmutable
    {
        if (null === $daySegment || null === $previousSegment || $point->at >= $daySegment->from) {
            return $point->at;
        }

        return $point->at->modify(sprintf('%+d seconds', $daySegment->utcOffsetSeconds - $previousSegment->utcOffsetSeconds));
    }

    private function createPointKey(ApiUsagePoint $point, ?ApiUsageDaySegment $daySegment): int
    {
        if (null === $daySegment) {
            return $point->at->getTimestamp();
        }

        return intdiv($point->at->getTimestamp() + $daySegment->utcOffsetSeconds, self::SECONDS_PER_DAY);
    }
}
