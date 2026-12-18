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
        $pointsByKey = [];
        $otherPoints = [];
        foreach ($segments as $segmentIndex => $daySegment) {
            $previousSegment = $segments[$segmentIndex - 1] ?? null;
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
                    previousSegment: $previousSegment,
                );
            }
            if ($keySeries->count() < $limit) {
                continue;
            }
            $otherPoints = $this->addPoints(
                points: $otherPoints,
                newPoints: $this->apiUsageHourlyRepository->findAllOtherPointsByFilter(
                    filter: $filter,
                    seriesBy: $seriesBy,
                    keySeries: $keySeries,
                    daySegment: $daySegment,
                ),
                daySegment: $daySegment,
                previousSegment: $previousSegment,
            );
        }
        /** @var Collection<int, ApiUsageKeySeries> $keySeriesWithPoints */
        $keySeriesWithPoints = new ArrayCollection();
        foreach ($keySeries as $index => $series) {
            $keySeriesWithPoints->add($series->withPoints(new ArrayCollection(array_values($pointsByKey[$index] ?? []))));
        }

        return new ApiUsageSeriesResult(
            keySeries: $keySeriesWithPoints,
            otherPoints: new ArrayCollection(array_values($otherPoints)),
        );
    }

    /**
     * @return Collection<int, ApiUsageUserStats>
     */
    public function findUserRows(ApiUsageHourlyFilter $filter, ApiUsageHourlyFilter $previousFilter, int $limit): Collection
    {
        $rows = $this->apiUsageHourlyRepository->findAllUserRowsByFilter(filter: $filter, limit: $limit);
        /** @var list<int> $userIds */
        $userIds = CollectionHelper::traversableToIds($rows, static fn (ApiUsageUserStats $row): int => $row->userId);
        $previousCalls = $this->apiUsageHourlyRepository->findCallsByUserIds(filter: $previousFilter, userIds: $userIds);

        return $rows->map(
            static fn (ApiUsageUserStats $row): ApiUsageUserStats => $row->withPreviousCalls($previousCalls[$row->userId] ?? 0),
        );
    }

    /**
     * @return Collection<int, ApiUsageToolStats>
     */
    public function findToolRows(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        return $this->apiUsageHourlyRepository->findAllToolRowsByFilter(filter: $filter, limit: $limit);
    }

    /**
     * @return Collection<int, ApiUsageClientStats>
     */
    public function findClientRows(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        return $this->apiUsageHourlyRepository->findAllClientRowsByFilter(filter: $filter, limit: $limit);
    }

    /**
     * @return Collection<int, ApiUsageConnectionStats>
     */
    public function findConnectionRows(ApiUsageHourlyFilter $filter): Collection
    {
        return $this->apiUsageHourlyRepository->findAllConnectionRowsByFilter($filter);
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
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, DateTimeImmutable> keyed by ApiLogCredential::getKey()
     */
    public function findFirstHours(ApiLogChannel $channel, Collection $credentials): array
    {
        return $this->apiUsageHourlyRepository->findFirstHoursByCredentials(channel: $channel, credentials: $credentials);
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
