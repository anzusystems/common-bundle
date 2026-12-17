<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Repository;

use AnzuSystems\CommonBundle\ApiFilter\ApiQueryMongo;
use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailureIpGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogClient;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogSubject;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogCallFilter;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection as MongoCollection;
use UnexpectedValueException;

final readonly class ApiLogRepository
{
    private const array RAW_ARRAY_TYPE_MAP = [
        'root' => 'array',
        'document' => 'array',
        'array' => 'array',
    ];
    private const int SORT_ASC = 1;
    private const int LOOKAHEAD = 1;
    private const string HOUR_UNIT = 'hour';

    private const string KEY_HOUR = 'hour';
    private const string KEY_CHANNEL = 'channel';
    private const string KEY_SUBJECT_TYPE = 'subjectType';
    private const string KEY_SUBJECT_ID = 'subjectId';
    private const string KEY_CREDENTIAL_TYPE = 'credentialType';
    private const string KEY_CREDENTIAL_ID = 'credentialId';
    private const string KEY_OPERATION = 'operation';
    private const string KEY_GROUP = 'group';
    private const string KEY_VALUE = 'value';
    private const string KEY_IP = 'ip';
    private const string KEY_FAILURE_REASON = 'failureReason';
    private const string KEY_USER_AGENT = 'userAgent';

    private const string RESULT_COUNT = 'count';
    private const string RESULT_LAST_AT = 'lastAt';
    private const string RESULT_COUNTRY = 'country';
    private const string RESULT_ASN = 'asn';
    private const string RESULT_REASONS = 'reasons';
    private const string RESULT_USER_AGENTS = 'userAgents';
    private const string RESULT_VALUES = 'values';
    private const string RESULT_DISTINCT = 'distinct';
    private const string RESULT_USER_ID = 'userId';
    private const string RESULT_CREDENTIAL_NAME = 'credentialName';
    private const string RESULT_CREDENTIAL_CLIENT_ID = 'credentialClientId';
    private const string RESULT_CLIENT_NAME = 'clientName';
    private const string RESULT_CLIENT_VERSION = 'clientVersion';
    private const string RESULT_TOOL_CALLS = 'toolCalls';
    private const string RESULT_WRITES = 'writes';
    private const string RESULT_CONFIRMATIONS = 'confirmations';
    private const string RESULT_ERRORS = 'errors';
    private const string RESULT_DENIED = 'denied';
    private const string RESULT_LIMITED = 'limited';
    private const string RESULT_AUTH_FAILURES = 'authFailures';
    private const string RESULT_CONNECTION_EVENTS = 'connectionEvents';
    private const string RESULT_DURATION_MS_SUM = 'durationMsSum';
    private const string RESULT_DURATION_MS_MAX = 'durationMsMax';
    private const string RESULT_RESPONSE_BYTES_SUM = 'responseBytesSum';
    private const string RESULT_CONTEXT_IDS = 'contextIds';
    private const string RESULT_FAILURE_REASONS = 'failureReasons';

    private const array SUM_RESULTS = [
        self::RESULT_TOOL_CALLS,
        self::RESULT_WRITES,
        self::RESULT_CONFIRMATIONS,
        self::RESULT_ERRORS,
        self::RESULT_DENIED,
        self::RESULT_LIMITED,
        self::RESULT_AUTH_FAILURES,
        self::RESULT_CONNECTION_EVENTS,
        self::RESULT_DURATION_MS_SUM,
        self::RESULT_RESPONSE_BYTES_SUM,
    ];
    private const array LAST_RESULTS = [
        self::RESULT_USER_ID,
        self::RESULT_CREDENTIAL_NAME,
        self::RESULT_CREDENTIAL_CLIENT_ID,
        self::RESULT_CLIENT_NAME,
        self::RESULT_CLIENT_VERSION,
    ];

    public function __construct(
        private MongoCollection $apiLogCollection,
        private int $queryMaxTimeMs = ApiQueryMongo::DEFAULT_QUERY_MAX_TIME_MS,
    ) {
    }

    /**
     * @return Collection<int, ApiLog> limit + 1 records, newest first
     */
    public function findAllByCallFilter(ApiLogCallFilter $filter): Collection
    {
        $query = [
            ApiLog::FIELD_CHANNEL => $filter->channel->value,
            ...$this->createWindowMatch(from: $filter->from, until: $filter->until, untilOperator: '$lte'),
            ...$this->createEqualMatch(field: ApiLog::FIELD_USER_ID, value: $filter->userId),
            ...$this->createEqualMatch(field: ApiLog::FIELD_CREDENTIAL_TYPE, value: $filter->credentialType?->value),
            ...$this->createEqualMatch(field: ApiLog::FIELD_CREDENTIAL_ID, value: $filter->credentialId),
            ...$this->createEqualMatch(field: ApiLog::FIELD_CREDENTIAL_NAME, value: $filter->credentialName),
            ...$this->createEqualMatch(field: ApiLog::FIELD_OPERATION, value: $filter->operation),
            ...$this->createEqualMatch(field: ApiLog::FIELD_IP, value: $filter->ip),
            ...$this->createInMatch(field: ApiLog::FIELD_OUTCOME, values: array_map(static fn (ApiLogOutcome $outcome): string => $outcome->value, $filter->outcomes)),
            ...$this->createInMatch(field: ApiLog::FIELD_EVENT, values: array_map(static fn (ApiLogEvent $event): string => $event->value, $filter->events)),
            ...$this->createInMatch(field: ApiLog::FIELD_CONTEXT_ID, values: $filter->contextIds),
        ];
        $documents = $this->apiLogCollection->find($query, [
            'sort' => [MongoHelper::FIELD_ID => MongoHelper::SORT_DESC],
            'skip' => $filter->offset,
            'limit' => $filter->limit + self::LOOKAHEAD,
            'maxTimeMS' => $this->queryMaxTimeMs,
            'typeMap' => self::RAW_ARRAY_TYPE_MAP,
        ]);

        return $this->createApiLogs($documents);
    }

    /**
     * @return Collection<int, ApiLogAuthFailureIpGroup> limit + 1 groups
     */
    public function findAllAuthFailureIpGroupsByFilter(ApiLogAuthFailureFilter $filter): Collection
    {
        $match = [
            ApiLog::FIELD_EVENT => ApiLogEvent::AuthFailure->value,
            ApiLog::FIELD_CHANNEL => $filter->channel->value,
            ...$this->createWindowMatch(from: $filter->from, until: $filter->until, untilOperator: '$lte'),
            ...$this->createInMatch(field: ApiLog::FIELD_FAILURE_REASON, values: $filter->failureReasons),
        ];
        $results = $this->aggregate(pipeline: [
            ['$match' => [...$match, ApiLog::FIELD_IP => ['$ne' => null]]],
            ['$sort' => [ApiLog::FIELD_DATETIME => self::SORT_ASC]],
            ['$group' => [
                MongoHelper::FIELD_ID => [
                    self::KEY_IP => '$' . ApiLog::FIELD_IP,
                    self::KEY_FAILURE_REASON => '$' . ApiLog::FIELD_FAILURE_REASON,
                ],
                self::RESULT_COUNT => ['$sum' => 1],
                self::RESULT_LAST_AT => ['$max' => '$' . ApiLog::FIELD_DATETIME],
                self::RESULT_COUNTRY => ['$last' => '$' . ApiLog::FIELD_COUNTRY],
                self::RESULT_ASN => ['$last' => '$' . ApiLog::FIELD_ASN],
            ]],
            ['$sort' => [self::RESULT_LAST_AT => self::SORT_ASC]],
            ['$group' => [
                MongoHelper::FIELD_ID => '$_id.' . self::KEY_IP,
                self::RESULT_COUNT => ['$sum' => '$' . self::RESULT_COUNT],
                self::RESULT_LAST_AT => ['$max' => '$' . self::RESULT_LAST_AT],
                self::RESULT_COUNTRY => ['$last' => '$' . self::RESULT_COUNTRY],
                self::RESULT_ASN => ['$last' => '$' . self::RESULT_ASN],
                self::RESULT_REASONS => $this->createTopValues(
                    limit: ApiLogAuthFailureIpGroup::REASONS_MAX,
                    value: '$_id.' . self::KEY_FAILURE_REASON,
                    count: '$' . self::RESULT_COUNT,
                ),
            ]],
            ['$sort' => [self::RESULT_COUNT => MongoHelper::SORT_DESC, self::RESULT_LAST_AT => MongoHelper::SORT_DESC, MongoHelper::FIELD_ID => self::SORT_ASC]],
            ['$skip' => $filter->offset],
            ['$limit' => $filter->limit + self::LOOKAHEAD],
        ], maxTimeMs: $this->queryMaxTimeMs);
        if (empty($results)) {
            return new ArrayCollection();
        }
        $ips = array_map(static fn (array $result): string => (string) $result[MongoHelper::FIELD_ID], $results);
        $userAgents = $this->findAuthFailureUserAgentsByIps(match: [...$match, ApiLog::FIELD_IP => ['$in' => $ips]]);

        return new ArrayCollection(array_map(
            fn (array $result): ApiLogAuthFailureIpGroup => new ApiLogAuthFailureIpGroup(
                ip: (string) $result[MongoHelper::FIELD_ID],
                country: $this->readString($result, self::RESULT_COUNTRY),
                asn: $this->readInt($result, self::RESULT_ASN),
                count: (int) $result[self::RESULT_COUNT],
                lastAt: $this->createDatetime($result[self::RESULT_LAST_AT]),
                reasons: $this->createValueCounts($result[self::RESULT_REASONS]),
            )->withUserAgents($userAgents[(string) $result[MongoHelper::FIELD_ID]] ?? []),
            $results,
        ));
    }

    /**
     * @return Collection<int, ApiLogHourlyGroup>
     */
    public function findAllHourlyGroupsByWindow(DateTimeImmutable $from, DateTimeImmutable $until, int $maxTimeMs): Collection
    {
        $match = $this->createWindowMatch(from: $from, until: $until, untilOperator: '$lt');
        $groups = $this->findHourlyCounters(match: $match, maxTimeMs: $maxTimeMs);
        if (empty($groups)) {
            return new ArrayCollection();
        }
        $countries = $this->findHourlyValueCounts(match: $match, field: ApiLog::FIELD_COUNTRY, limit: ApiLogHourlyGroup::COUNTRIES_MAX, maxTimeMs: $maxTimeMs);
        $asns = $this->findHourlyValueCounts(match: $match, field: ApiLog::FIELD_ASN, limit: ApiLogHourlyGroup::ASNS_MAX, maxTimeMs: $maxTimeMs);
        $userAgents = $this->findHourlyValueCounts(match: $match, field: ApiLog::FIELD_USER_AGENT, limit: ApiLogHourlyGroup::USER_AGENTS_MAX, maxTimeMs: $maxTimeMs);
        $ips = $this->findHourlyValueCounts(
            match: [...$match, ApiLog::FIELD_IP => ['$ne' => null]],
            field: ApiLog::FIELD_IP,
            limit: ApiLogHourlyGroup::IPS_MAX,
            maxTimeMs: $maxTimeMs,
        );

        return new ArrayCollection(array_map(
            function (array $group) use ($countries, $asns, $userAgents, $ips): ApiLogHourlyGroup {
                $groupKey = $this->createGroupKey($group[MongoHelper::FIELD_ID]);
                $ipCounts = $ips[$groupKey] ?? null;

                return $this->createHourlyGroup(
                    group: $group,
                    countries: $this->createValueCounts($countries[$groupKey][self::RESULT_VALUES] ?? []),
                    asns: $this->createValueCounts($asns[$groupKey][self::RESULT_VALUES] ?? []),
                    userAgents: $this->createValueCounts($userAgents[$groupKey][self::RESULT_VALUES] ?? []),
                    ips: $this->createValueCounts($ipCounts[self::RESULT_VALUES] ?? []),
                    distinctIps: (int) ($ipCounts[self::RESULT_DISTINCT] ?? 0),
                );
            },
            $groups,
        ));
    }

    /**
     * @return Collection<int, ApiLog>
     */
    public function findAllToolCallsByContextId(string $contextId, DateTimeImmutable $from, int $limit): Collection
    {
        $documents = $this->apiLogCollection->find([
            ApiLog::FIELD_CONTEXT_ID => $contextId,
            ApiLog::FIELD_EVENT => ApiLogEvent::ToolCall->value,
            ApiLog::FIELD_CHANNEL => ApiLogChannel::Mcp->value,
            ApiLog::FIELD_DATETIME => ['$gte' => new UTCDateTime($from)],
            MongoHelper::FIELD_ID => ['$gte' => MongoHelper::minObjectIdFor($from)],
        ], [
            'sort' => [MongoHelper::FIELD_ID => MongoHelper::SORT_DESC],
            'limit' => $limit,
            'maxTimeMS' => $this->queryMaxTimeMs,
            'typeMap' => self::RAW_ARRAY_TYPE_MAP,
        ]);

        return $this->createApiLogs($documents);
    }

    /**
     * @param array<string, mixed> $match
     *
     * @return array<string, list<ApiLogValueCount>> user agents by IP
     */
    private function findAuthFailureUserAgentsByIps(array $match): array
    {
        $results = $this->aggregate(pipeline: [
            ['$match' => $match],
            ['$group' => [
                MongoHelper::FIELD_ID => [
                    self::KEY_IP => '$' . ApiLog::FIELD_IP,
                    self::KEY_USER_AGENT => '$' . ApiLog::FIELD_USER_AGENT,
                ],
                self::RESULT_COUNT => ['$sum' => 1],
            ]],
            ['$group' => [
                MongoHelper::FIELD_ID => '$_id.' . self::KEY_IP,
                self::RESULT_USER_AGENTS => $this->createTopValues(
                    limit: ApiLogAuthFailureIpGroup::USER_AGENTS_MAX,
                    value: '$_id.' . self::KEY_USER_AGENT,
                    count: '$' . self::RESULT_COUNT,
                ),
            ]],
        ], maxTimeMs: $this->queryMaxTimeMs);
        $userAgents = [];
        foreach ($results as $result) {
            $userAgents[(string) $result[MongoHelper::FIELD_ID]] = $this->createValueCounts($result[self::RESULT_USER_AGENTS]);
        }

        return $userAgents;
    }

    /**
     * @param array<string, mixed> $match
     *
     * @return list<array<string, mixed>>
     */
    private function findHourlyCounters(array $match, int $maxTimeMs): array
    {
        $isToolCall = $this->createEventCondition(ApiLogEvent::ToolCall);
        $toolCallValue = static fn (string $field): array => ['$cond' => [$isToolCall, ['$ifNull' => ['$' . $field, 0]], 0]];
        $countIf = static fn (array $condition): array => ['$sum' => ['$cond' => [$condition, 1, 0]]];
        $toolCallWithOutcome = fn (ApiLogOutcome $outcome): array => ['$and' => [$isToolCall, $this->createOutcomeCondition($outcome)]];

        return $this->aggregate(pipeline: [
            ['$match' => $match],
            ['$sort' => [ApiLog::FIELD_DATETIME => self::SORT_ASC]],
            ['$group' => [
                MongoHelper::FIELD_ID => [
                    self::KEY_GROUP => $this->createGroupKeyExpression(),
                    self::KEY_FAILURE_REASON => ['$ifNull' => ['$' . ApiLog::FIELD_FAILURE_REASON, null]],
                ],
                self::RESULT_LAST_AT => ['$max' => '$' . ApiLog::FIELD_DATETIME],
                self::RESULT_USER_ID => ['$last' => '$' . ApiLog::FIELD_USER_ID],
                self::RESULT_CREDENTIAL_NAME => ['$last' => '$' . ApiLog::FIELD_CREDENTIAL_NAME],
                self::RESULT_CREDENTIAL_CLIENT_ID => ['$last' => '$' . ApiLog::FIELD_CREDENTIAL_CLIENT_ID],
                self::RESULT_CLIENT_NAME => ['$last' => '$' . ApiLog::FIELD_CLIENT_NAME],
                self::RESULT_CLIENT_VERSION => ['$last' => '$' . ApiLog::FIELD_CLIENT_VERSION],
                self::RESULT_TOOL_CALLS => $countIf($isToolCall),
                self::RESULT_WRITES => $countIf(['$and' => [
                    $isToolCall,
                    $this->createOutcomeCondition(ApiLogOutcome::Ok),
                    ['$eq' => ['$' . ApiLog::FIELD_WRITE, true]],
                ]]),
                self::RESULT_CONFIRMATIONS => $countIf($this->createEventCondition(ApiLogEvent::Confirmation)),
                self::RESULT_ERRORS => $countIf($toolCallWithOutcome(ApiLogOutcome::Error)),
                self::RESULT_DENIED => $countIf(['$or' => [
                    $toolCallWithOutcome(ApiLogOutcome::Denied),
                    $this->createEventCondition(ApiLogEvent::AccessDenied),
                ]]),
                self::RESULT_LIMITED => $countIf(['$or' => [
                    $toolCallWithOutcome(ApiLogOutcome::Limited),
                    $this->createEventCondition(ApiLogEvent::RateLimited),
                ]]),
                self::RESULT_AUTH_FAILURES => $countIf($this->createEventCondition(ApiLogEvent::AuthFailure)),
                self::RESULT_CONNECTION_EVENTS => $countIf($this->createEventCondition(ApiLogEvent::Connection)),
                self::RESULT_DURATION_MS_SUM => ['$sum' => $toolCallValue(ApiLog::FIELD_DURATION_MS)],
                self::RESULT_DURATION_MS_MAX => ['$max' => $toolCallValue(ApiLog::FIELD_DURATION_MS)],
                self::RESULT_RESPONSE_BYTES_SUM => ['$sum' => $toolCallValue(ApiLog::FIELD_RESPONSE_BYTES)],
                self::RESULT_CONTEXT_IDS => ['$topN' => [
                    'n' => ApiLogHourlyGroup::CONTEXT_IDS_MAX,
                    'sortBy' => [ApiLog::FIELD_DATETIME => MongoHelper::SORT_DESC],
                    'output' => [
                        ApiLog::FIELD_CONTEXT_ID => '$' . ApiLog::FIELD_CONTEXT_ID,
                        ApiLog::FIELD_DATETIME => '$' . ApiLog::FIELD_DATETIME,
                    ],
                ]],
            ]],
            ['$sort' => [self::RESULT_LAST_AT => self::SORT_ASC]],
            ['$group' => [
                MongoHelper::FIELD_ID => '$_id.' . self::KEY_GROUP,
                self::RESULT_LAST_AT => ['$max' => '$' . self::RESULT_LAST_AT],
                ...array_combine(self::LAST_RESULTS, array_map(static fn (string $field): array => ['$last' => '$' . $field], self::LAST_RESULTS)),
                ...array_combine(self::SUM_RESULTS, array_map(static fn (string $field): array => ['$sum' => '$' . $field], self::SUM_RESULTS)),
                self::RESULT_DURATION_MS_MAX => ['$max' => '$' . self::RESULT_DURATION_MS_MAX],
                self::RESULT_FAILURE_REASONS => ['$push' => [
                    self::KEY_VALUE => '$_id.' . self::KEY_FAILURE_REASON,
                    self::RESULT_COUNT => '$' . self::RESULT_AUTH_FAILURES,
                ]],
                self::RESULT_CONTEXT_IDS => ['$push' => '$' . self::RESULT_CONTEXT_IDS],
            ]],
        ], maxTimeMs: $maxTimeMs);
    }

    /**
     * @param array<string, mixed> $match
     *
     * @return array<string, array<string, mixed>> value counts by group key
     */
    private function findHourlyValueCounts(array $match, string $field, int $limit, int $maxTimeMs): array
    {
        $results = $this->aggregate(pipeline: [
            ['$match' => $match],
            ['$group' => [
                MongoHelper::FIELD_ID => [
                    self::KEY_GROUP => $this->createGroupKeyExpression(),
                    self::KEY_VALUE => ['$ifNull' => ['$' . $field, null]],
                ],
                self::RESULT_COUNT => ['$sum' => 1],
            ]],
            ['$group' => [
                MongoHelper::FIELD_ID => '$_id.' . self::KEY_GROUP,
                self::RESULT_VALUES => $this->createTopValues(limit: $limit, value: '$_id.' . self::KEY_VALUE, count: '$' . self::RESULT_COUNT),
                self::RESULT_DISTINCT => ['$sum' => 1],
            ]],
        ], maxTimeMs: $maxTimeMs);
        $valueCounts = [];
        foreach ($results as $result) {
            $valueCounts[$this->createGroupKey($result[MongoHelper::FIELD_ID])] = $result;
        }

        return $valueCounts;
    }

    /**
     * @param array<string, mixed> $group
     * @param list<ApiLogValueCount> $countries
     * @param list<ApiLogValueCount> $asns
     * @param list<ApiLogValueCount> $userAgents
     * @param list<ApiLogValueCount> $ips
     */
    private function createHourlyGroup(
        array $group,
        array $countries,
        array $asns,
        array $userAgents,
        array $ips,
        int $distinctIps,
    ): ApiLogHourlyGroup {
        /** @var array<string, mixed> $key */
        $key = $group[MongoHelper::FIELD_ID];

        return new ApiLogHourlyGroup(
            hour: $this->createDatetime($key[self::KEY_HOUR]),
            channel: ApiLogChannel::from((string) $key[self::KEY_CHANNEL]),
            subject: $this->createSubject($key),
            credential: $this->createCredential(key: $key, group: $group),
            operation: $this->readString($key, self::KEY_OPERATION),
            userId: $this->readInt($group, self::RESULT_USER_ID),
            client: $this->createClient($group),
            lastAt: $this->createDatetime($group[self::RESULT_LAST_AT]),
            toolCalls: (int) $group[self::RESULT_TOOL_CALLS],
            writes: (int) $group[self::RESULT_WRITES],
            confirmations: (int) $group[self::RESULT_CONFIRMATIONS],
            errors: (int) $group[self::RESULT_ERRORS],
            denied: (int) $group[self::RESULT_DENIED],
            limited: (int) $group[self::RESULT_LIMITED],
            authFailures: (int) $group[self::RESULT_AUTH_FAILURES],
            connectionEvents: (int) $group[self::RESULT_CONNECTION_EVENTS],
            durationMsSum: (int) $group[self::RESULT_DURATION_MS_SUM],
            durationMsMax: (int) $group[self::RESULT_DURATION_MS_MAX],
            responseBytesSum: (int) $group[self::RESULT_RESPONSE_BYTES_SUM],
            failureReasons: $this->createFailureReasons($group[self::RESULT_FAILURE_REASONS]),
            contextIds: $this->createContextIds($group[self::RESULT_CONTEXT_IDS]),
            distinctIps: $distinctIps,
            ips: $ips,
            countries: $countries,
            asns: $asns,
            userAgents: $userAgents,
        );
    }

    /**
     * @param array<string, mixed> $key
     */
    private function createSubject(array $key): ?ApiLogSubject
    {
        $subjectType = $this->readString($key, self::KEY_SUBJECT_TYPE);
        $subjectId = $this->readInt($key, self::KEY_SUBJECT_ID);
        if (null === $subjectType || null === $subjectId) {
            return null;
        }

        return new ApiLogSubject(type: ApiLogSubjectType::from($subjectType), id: $subjectId);
    }

    /**
     * @param array<string, mixed> $key
     * @param array<string, mixed> $group
     */
    private function createCredential(array $key, array $group): ?ApiLogCredential
    {
        $credentialType = $this->readString($key, self::KEY_CREDENTIAL_TYPE);
        $credentialId = $this->readInt($key, self::KEY_CREDENTIAL_ID);
        if (null === $credentialType || null === $credentialId) {
            return null;
        }

        return new ApiLogCredential(
            type: McpAuthMethod::from($credentialType),
            id: $credentialId,
            name: (string) $this->readString($group, self::RESULT_CREDENTIAL_NAME),
            clientId: $this->readString($group, self::RESULT_CREDENTIAL_CLIENT_ID),
        );
    }

    /**
     * @param array<string, mixed> $group
     */
    private function createClient(array $group): ?ApiLogClient
    {
        $clientName = $this->readString($group, self::RESULT_CLIENT_NAME);
        if (null === $clientName) {
            return null;
        }

        return ApiLogClient::create(name: $clientName, version: $this->readString($group, self::RESULT_CLIENT_VERSION));
    }

    /**
     * @param list<array<string, mixed>> $failureReasons
     *
     * @return list<ApiLogValueCount>
     */
    private function createFailureReasons(array $failureReasons): array
    {
        $counted = array_filter(
            $failureReasons,
            static fn (array $failureReason): bool => $failureReason[self::RESULT_COUNT] > 0,
        );
        usort(
            $counted,
            static fn (array $first, array $second): int => [$second[self::RESULT_COUNT], (string) $first[self::KEY_VALUE]]
                <=> [$first[self::RESULT_COUNT], (string) $second[self::KEY_VALUE]],
        );

        return $this->createValueCounts($counted);
    }

    /**
     * @param list<list<array<string, mixed>>> $contextIdLists
     *
     * @return list<string>
     */
    private function createContextIds(array $contextIdLists): array
    {
        $contextIds = array_merge(...$contextIdLists);
        usort(
            $contextIds,
            fn (array $first, array $second): int => $this->createDatetime($second[ApiLog::FIELD_DATETIME])
                <=> $this->createDatetime($first[ApiLog::FIELD_DATETIME]),
        );

        return array_map(static fn (array $contextId): string => (string) $contextId[ApiLog::FIELD_CONTEXT_ID], $contextIds)
            |> array_unique(...)
            |> (static fn (array $values): array => array_slice(array: $values, offset: 0, length: ApiLogHourlyGroup::CONTEXT_IDS_MAX));
    }

    /**
     * @param list<array<string, mixed>> $valueCounts
     *
     * @return list<ApiLogValueCount>
     */
    private function createValueCounts(array $valueCounts): array
    {
        return array_map(
            static fn (array $valueCount): ApiLogValueCount => new ApiLogValueCount(
                value: $valueCount[self::KEY_VALUE] ?? null,
                count: (int) $valueCount[self::RESULT_COUNT],
            ),
            $valueCounts,
        );
    }

    /**
     * @param iterable<array<string, mixed>> $documents
     *
     * @return Collection<int, ApiLog>
     */
    private function createApiLogs(iterable $documents): Collection
    {
        $apiLogs = new ArrayCollection();
        foreach ($documents as $document) {
            $apiLogs->add(ApiLog::createFromDocument($document));
        }

        return $apiLogs;
    }

    /**
     * @return array<string, mixed>
     */
    private function createWindowMatch(DateTimeImmutable $from, DateTimeImmutable $until, string $untilOperator): array
    {
        return [
            ApiLog::FIELD_DATETIME => [
                '$gte' => new UTCDateTime($from),
                $untilOperator => new UTCDateTime($until),
            ],
            MongoHelper::FIELD_ID => [
                '$gte' => MongoHelper::minObjectIdFor($from),
                '$lte' => MongoHelper::maxObjectIdFor($until),
            ],
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function createEqualMatch(string $field, int|string|null $value): array
    {
        if (null === $value) {
            return [];
        }

        return [$field => $value];
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, array{'$in': list<string>}>
     */
    private function createInMatch(string $field, array $values): array
    {
        if (empty($values)) {
            return [];
        }

        return [$field => ['$in' => $values]];
    }

    /**
     * @return array<string, mixed>
     */
    private function createGroupKeyExpression(): array
    {
        return [
            self::KEY_HOUR => ['$dateTrunc' => ['date' => '$' . ApiLog::FIELD_DATETIME, 'unit' => self::HOUR_UNIT]],
            self::KEY_CHANNEL => '$' . ApiLog::FIELD_CHANNEL,
            self::KEY_SUBJECT_TYPE => ['$ifNull' => ['$' . ApiLog::FIELD_SUBJECT_TYPE, null]],
            self::KEY_SUBJECT_ID => ['$ifNull' => ['$' . ApiLog::FIELD_SUBJECT_ID, null]],
            self::KEY_CREDENTIAL_TYPE => ['$ifNull' => ['$' . ApiLog::FIELD_CREDENTIAL_TYPE, null]],
            self::KEY_CREDENTIAL_ID => ['$ifNull' => ['$' . ApiLog::FIELD_CREDENTIAL_ID, null]],
            self::KEY_OPERATION => ['$ifNull' => ['$' . ApiLog::FIELD_OPERATION, null]],
        ];
    }

    /**
     * @param array<string, mixed> $key
     */
    private function createGroupKey(array $key): string
    {
        return json_encode(
            value: [
                $this->createDatetime($key[self::KEY_HOUR])->getTimestamp(),
                $key[self::KEY_CHANNEL] ?? null,
                $key[self::KEY_SUBJECT_TYPE] ?? null,
                $key[self::KEY_SUBJECT_ID] ?? null,
                $key[self::KEY_CREDENTIAL_TYPE] ?? null,
                $key[self::KEY_CREDENTIAL_ID] ?? null,
                $key[self::KEY_OPERATION] ?? null,
            ],
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createTopValues(int $limit, string $value, string $count): array
    {
        return ['$topN' => [
            'n' => $limit,
            'sortBy' => [self::RESULT_COUNT => MongoHelper::SORT_DESC, ltrim(string: $value, characters: '$') => self::SORT_ASC],
            'output' => [self::KEY_VALUE => $value, self::RESULT_COUNT => $count],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function createEventCondition(ApiLogEvent $event): array
    {
        return ['$eq' => ['$' . ApiLog::FIELD_EVENT, $event->value]];
    }

    /**
     * @return array<string, mixed>
     */
    private function createOutcomeCondition(ApiLogOutcome $outcome): array
    {
        return ['$eq' => ['$' . ApiLog::FIELD_OUTCOME, $outcome->value]];
    }

    /**
     * @param list<array<string, mixed>> $pipeline
     *
     * @return list<array<string, mixed>>
     */
    private function aggregate(array $pipeline, int $maxTimeMs): array
    {
        return $this->apiLogCollection->aggregate($pipeline, [
            'maxTimeMS' => $maxTimeMs,
            'typeMap' => self::RAW_ARRAY_TYPE_MAP,
        ])->toArray() |> array_values(...);
    }

    private function createDatetime(mixed $value): DateTimeImmutable
    {
        if (false === $value instanceof UTCDateTime) {
            throw new UnexpectedValueException(sprintf('Unsupported API log date "%s".', get_debug_type($value)));
        }

        return DateTimeImmutable::createFromInterface($value->toDateTime());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function readString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function readInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }
}
