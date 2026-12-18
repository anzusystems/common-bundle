<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Finder;

use AnzuSystems\CommonBundle\ApiFilter\ApiInfiniteResponseList;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailureIpGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\Filter\AbstractApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogMyCallFilter;
use AnzuSystems\CommonBundle\Log\Repository\ApiLogHourlyRepository;
use AnzuSystems\CommonBundle\Log\Repository\ApiLogRepository;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Validator\Validator;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

final readonly class ApiLogFinder
{
    public const int HOURLY_GROUPS_MAX_TIME_MS = 120_000;
    public const int LIMIT_MIN = 1;
    public const int LIMIT_MAX = 100;
    public const int LIMIT_DEFAULT = 20;

    private const string RETENTION_MODIFIER = '-%d days';
    // Another person can cause the other events of a user: an admin who revokes a connection, or whoever sends its old token.
    private const array USER_EVENTS = [
        ApiLogEvent::ToolCall,
        ApiLogEvent::Confirmation,
        ApiLogEvent::RateLimited,
        ApiLogEvent::AccessDenied,
    ];

    public function __construct(
        private ApiLogRepository $apiLogRepository,
        private ApiLogHourlyRepository $apiLogHourlyRepository,
        private Validator $validator,
    ) {
    }

    /**
     * @return ApiInfiniteResponseList<ApiLog>
     */
    public function findCalls(ApiLogCallFilter $filter): ApiInfiniteResponseList
    {
        $this->validator->validate($filter);

        return $this->findCallsByFilterAndUser(filter: $filter, userId: $filter->userId);
    }

    /**
     * @return ApiInfiniteResponseList<ApiLog>
     */
    public function findCallsByUser(ApiLogMyCallFilter $filter, int $userId): ApiInfiniteResponseList
    {
        $this->validator->validate($filter);
        $events = $this->resolveUserEvents($filter->events);
        if (empty($events)) {
            return $this->createList(items: new ArrayCollection(), limit: $filter->limit, offset: $filter->offset);
        }

        return $this->findCallsByFilterAndUser(filter: clone($filter, ['events' => $events]), userId: $userId);
    }

    /**
     * @return ApiInfiniteResponseList<ApiLogAuthFailureIpGroup>
     */
    public function findAuthFailureIpGroups(ApiLogAuthFailureFilter $filter): ApiInfiniteResponseList
    {
        $this->validator->validate($filter);

        return $this->createList(
            items: $this->apiLogRepository->findAllAuthFailureIpGroupsByFilter(
                filter: $filter,
                from: $this->resolveFrom($filter->from),
                until: $this->resolveUntil($filter->to),
            ),
            limit: $filter->limit,
            offset: $filter->offset,
        );
    }

    /**
     * @return Collection<int, ApiLogHourlyGroup>
     */
    public function findHourlyGroups(DateTimeImmutable $from, DateTimeImmutable $until): Collection
    {
        return $this->apiLogHourlyRepository->findAllHourlyGroupsByWindow(
            from: $from,
            until: $until,
            maxTimeMs: self::HOURLY_GROUPS_MAX_TIME_MS,
        );
    }

    /**
     * @return ApiInfiniteResponseList<ApiLog>
     */
    private function findCallsByFilterAndUser(AbstractApiLogCallFilter $filter, ?int $userId): ApiInfiniteResponseList
    {
        return $this->createList(
            items: $this->apiLogRepository->findAllByCallFilter(
                filter: $filter,
                userId: $userId,
                from: $this->resolveFrom($filter->from),
                until: $this->resolveUntil($filter->to),
            ),
            limit: $filter->limit,
            offset: $filter->offset,
        );
    }

    /**
     * @param list<ApiLogEvent> $events
     *
     * @return list<ApiLogEvent>
     */
    private function resolveUserEvents(array $events): array
    {
        if (empty($events)) {
            return self::USER_EVENTS;
        }

        return array_filter($events, static fn (ApiLogEvent $event): bool => $event->in(self::USER_EVENTS)) |> array_values(...);
    }

    private function resolveFrom(?DateTimeImmutable $from): DateTimeImmutable
    {
        $retentionStart = new DateTimeImmutable(sprintf(self::RETENTION_MODIFIER, ApiLog::RETENTION_DAYS));
        if (null === $from || $from < $retentionStart) {
            return $retentionStart;
        }

        return $from;
    }

    private function resolveUntil(?DateTimeImmutable $to): DateTimeImmutable
    {
        return $to ?? new DateTimeImmutable();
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
