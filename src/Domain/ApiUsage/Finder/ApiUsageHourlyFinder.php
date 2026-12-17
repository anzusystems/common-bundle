<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Finder;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageBreakdown;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageConnectionHistory;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageConnectionHour;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageKeySeries;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageSeriesResult;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageClientRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageConnectionRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageToolRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageTotals;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageUserRow;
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
        foreach ($segments as $daySegment) {
            $segmentSeries = $this->apiUsageHourlyRepository->findAllSeriesPointsByFilter(
                filter: $filter,
                seriesBy: $seriesBy,
                keySeries: $keySeries,
                daySegment: $daySegment,
            );
            foreach ($segmentSeries as $index => $series) {
                $pointsByKey[$index] = $this->addPoints(points: $pointsByKey[$index] ?? [], newPoints: $series->points, daySegment: $daySegment);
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
     * @return Collection<int, ApiUsageUserRow>
     */
    public function findUserRows(ApiUsageHourlyFilter $filter, ApiUsageHourlyFilter $previousFilter, int $limit): Collection
    {
        $rows = $this->apiUsageHourlyRepository->findAllUserRowsByFilter(filter: $filter, limit: $limit);
        /** @var list<int> $userIds */
        $userIds = CollectionHelper::traversableToIds($rows, static fn (ApiUsageUserRow $row): int => $row->userId);
        $previousCalls = $this->apiUsageHourlyRepository->findCallsByUserIds(filter: $previousFilter, userIds: $userIds);

        return $rows->map(
            static fn (ApiUsageUserRow $row): ApiUsageUserRow => $row->withPreviousCalls($previousCalls[$row->userId] ?? 0),
        );
    }

    /**
     * @return Collection<int, ApiUsageToolRow>
     */
    public function findToolRows(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        return $this->apiUsageHourlyRepository->findAllToolRowsByFilter(filter: $filter, limit: $limit);
    }

    /**
     * @return Collection<int, ApiUsageClientRow>
     */
    public function findClientRows(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        return $this->apiUsageHourlyRepository->findAllClientRowsByFilter(filter: $filter, limit: $limit);
    }

    /**
     * @return Collection<int, ApiUsageConnectionRow>
     */
    public function findConnectionRows(ApiUsageHourlyFilter $filter): Collection
    {
        $rows = $this->apiUsageHourlyRepository->findAllConnectionRowsByFilter($filter);
        $countries = $this->apiUsageHourlyRepository->findBreakdownValuesByCredentials(
            channel: $filter->channel,
            credentials: $rows->map(
                static fn (ApiUsageConnectionRow $row): ApiLogCredential => new ApiLogCredential(
                    type: $row->credentialType,
                    id: $row->credentialId,
                    name: (string) $row->credentialName,
                    clientId: null,
                ),
            ),
            from: $filter->from,
            until: $filter->until,
            field: ApiUsageBreakdown::FIELD_COUNTRIES,
        );

        return $rows->map(
            static fn (ApiUsageConnectionRow $row): ApiUsageConnectionRow => $row->withCountries(
                array_filter(
                    $countries[ApiLogCredential::createKey(type: $row->credentialType, id: $row->credentialId)] ?? [],
                    is_string(...),
                )
                    |> array_values(...)
                    |> (static fn (array $values): array => array_slice(array: $values, offset: 0, length: ApiUsageBreakdown::COUNTRIES_MAX)),
            ),
        );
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
        $countries = $this->findBreakdownValues(channel: $channel, credentials: $credentials, from: $from, until: $until, field: ApiUsageBreakdown::FIELD_COUNTRIES);
        $asns = $this->findBreakdownValues(channel: $channel, credentials: $credentials, from: $from, until: $until, field: ApiUsageBreakdown::FIELD_ASNS);
        $userAgentFamilies = $this->findBreakdownValues(channel: $channel, credentials: $credentials, from: $from, until: $until, field: ApiUsageBreakdown::FIELD_USER_AGENT_FAMILIES);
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
                asns: array_map(
                    static fn (?string $asn): ?int => null === $asn ? null : (int) $asn,
                    $asns[$key] ?? [],
                ),
                userAgentFamilies: array_map(strval(...), $userAgentFamilies[$key] ?? []),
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
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, list<string|null>>
     */
    private function findBreakdownValues(
        ApiLogChannel $channel,
        Collection $credentials,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        string $field,
    ): array {
        return $this->apiUsageHourlyRepository->findBreakdownValuesByCredentials(
            channel: $channel,
            credentials: $credentials,
            from: $from,
            until: $until,
            field: $field,
        );
    }

    /**
     * A day split by a change of the time offset comes from two segments; its point keeps the at of the earlier one.
     *
     * @param array<int, ApiUsagePoint> $points
     * @param iterable<ApiUsagePoint> $newPoints
     *
     * @return array<int, ApiUsagePoint>
     */
    private function addPoints(array $points, iterable $newPoints, ?ApiUsageDaySegment $daySegment): array
    {
        foreach ($newPoints as $point) {
            $key = $this->createPointKey(point: $point, daySegment: $daySegment);
            $existing = $points[$key] ?? null;
            $points[$key] = null === $existing
                ? $point
                : new ApiUsagePoint(at: $existing->at, calls: $existing->calls + $point->calls);
        }

        return $points;
    }

    private function createPointKey(ApiUsagePoint $point, ?ApiUsageDaySegment $daySegment): int
    {
        if (null === $daySegment) {
            return $point->at->getTimestamp();
        }

        return intdiv($point->at->getTimestamp() + $daySegment->utcOffsetSeconds, self::SECONDS_PER_DAY);
    }
}
