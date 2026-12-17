<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Finder;

use AnzuSystems\CommonBundle\ApiFilter\ApiInfiniteResponseList;
use AnzuSystems\CommonBundle\ApiFilter\ApiParams;
use AnzuSystems\CommonBundle\Log\Factory\ApiLogFilterFactory;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailureIpGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Repository\ApiLogRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;

final readonly class ApiLogFinder
{
    public const int HOURLY_GROUPS_MAX_TIME_MS = 120_000;

    public function __construct(
        private ApiLogRepository $apiLogRepository,
        private ApiLogFilterFactory $apiLogFilterFactory,
    ) {
    }

    /**
     * @return ApiInfiniteResponseList<ApiLog>
     */
    public function findCalls(ApiParams $apiParams): ApiInfiniteResponseList
    {
        $filter = $this->apiLogFilterFactory->createCallFilter($apiParams);

        return $this->createList(
            items: $this->apiLogRepository->findAllByCallFilter($filter),
            limit: $filter->limit,
            offset: $filter->offset,
        );
    }

    /**
     * @return ApiInfiniteResponseList<ApiLog>
     */
    public function findCallsByUser(ApiParams $apiParams, int $userId): ApiInfiniteResponseList
    {
        $filter = $this->apiLogFilterFactory->createCallFilterForUser(apiParams: $apiParams, userId: $userId);

        return $this->createList(
            items: $this->apiLogRepository->findAllByCallFilter($filter),
            limit: $filter->limit,
            offset: $filter->offset,
        );
    }

    /**
     * @return ApiInfiniteResponseList<ApiLogAuthFailureIpGroup>
     */
    public function findAuthFailureIpGroups(ApiParams $apiParams): ApiInfiniteResponseList
    {
        $filter = $this->apiLogFilterFactory->createAuthFailureFilter($apiParams);

        return $this->createList(
            items: $this->apiLogRepository->findAllAuthFailureIpGroupsByFilter($filter),
            limit: $filter->limit,
            offset: $filter->offset,
        );
    }

    /**
     * @return Collection<int, ApiLogHourlyGroup>
     */
    public function findHourlyGroups(DateTimeImmutable $from, DateTimeImmutable $until): Collection
    {
        return $this->apiLogRepository->findAllHourlyGroupsByWindow(
            from: $from,
            until: $until,
            maxTimeMs: self::HOURLY_GROUPS_MAX_TIME_MS,
        );
    }

    /**
     * @template T
     *
     * @param Collection<int, T> $items
     *
     * @return ApiInfiniteResponseList<T>
     */
    private function createList(Collection $items, int $limit, int $offset): ApiInfiniteResponseList
    {
        $totalCount = $items->isEmpty() ? 0 : $limit + $offset + 1;

        return new ApiInfiniteResponseList()
            ->setHasNextPage($items->count() > $limit)
            ->setTotalCount($totalCount)
            ->setData($items->slice(offset: 0, length: $limit))
        ;
    }
}
