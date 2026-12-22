<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Repository;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Factory\ApiLogHourlyGroupFactory;
use AnzuSystems\CommonBundle\Log\Helper\ApiLogResultHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use MongoDB\Builder\Accumulator;
use MongoDB\Builder\Accumulator\SumAccumulator;
use MongoDB\Builder\Expression;
use MongoDB\Builder\Expression\AndOperator;
use MongoDB\Builder\Expression\CondOperator;
use MongoDB\Builder\Expression\EqOperator;
use MongoDB\Builder\Expression\ResolvesToBool;
use MongoDB\Builder\Pipeline;
use MongoDB\Builder\Query;
use MongoDB\Builder\Stage;
use MongoDB\Builder\Type\ExpressionInterface;
use MongoDB\Builder\Type\QueryInterface;
use MongoDB\Builder\Type\Sort;
use MongoDB\Builder\Type\TimeUnit;
use MongoDB\Collection as MongoCollection;

final readonly class ApiLogHourlyRepository extends AbstractApiLogRepository
{
    // How many aggregations findAllHourlyGroupsByWindow() runs, each with its own time limit.
    public const int HOURLY_GROUPS_AGGREGATIONS = 7;

    private const string KEY_GROUP = 'group';
    private const string RESULT_VALUES = 'values';
    private const string RESULT_DISTINCT = 'distinct';
    private const string PATH_ID_GROUP = MongoHelper::FIELD_ID . '.' . self::KEY_GROUP;
    private const string PATH_ID_VALUE = MongoHelper::FIELD_ID . '.' . self::KEY_VALUE;

    public function __construct(
        MongoCollection $apiLogCollection,
        private ApiLogHourlyGroupFactory $apiLogHourlyGroupFactory,
    ) {
        parent::__construct($apiLogCollection);
    }

    /**
     * @return Collection<int, ApiLogHourlyGroup>
     */
    public function findAllHourlyGroupsByWindow(DateTimeImmutable $from, DateTimeImmutable $until, int $maxTimeMs): Collection
    {
        $windowQueries = $this->createWindowQueries(from: $from, until: $until, untilIncluded: false);
        $groups = $this->findHourlyCounters(query: Query::query(...$windowQueries), maxTimeMs: $maxTimeMs);
        if (empty($groups)) {
            return new ArrayCollection();
        }
        $authFailureQueries = [...$windowQueries, ApiLog::FIELD_EVENT => Query::eq(ApiLogEvent::AuthFailure->value)];
        $failureReasons = $this->findHourlyValueCounts(
            query: Query::query(...$authFailureQueries),
            field: ApiLog::FIELD_FAILURE_REASON,
            limit: ApiLogHourlyGroup::FAILURE_REASONS_MAX,
            maxTimeMs: $maxTimeMs,
        );
        // Anyone can send a rejected token, so it does not tell where the connection is used; only its IPs stay as evidence.
        $originQuery = Query::query(...$windowQueries, ...[
            ApiLog::FIELD_EVENT => Query::in(array_column(ApiLogEvent::USER_EVENTS, 'value')),
        ]);
        $countries = $this->findHourlyValueCounts(
            query: $originQuery,
            field: ApiLog::FIELD_COUNTRY,
            limit: ApiLogHourlyGroup::COUNTRIES_MAX,
            maxTimeMs: $maxTimeMs,
        );
        $asns = $this->findHourlyValueCounts(
            query: $originQuery,
            field: ApiLog::FIELD_ASN,
            limit: ApiLogHourlyGroup::ASNS_MAX,
            maxTimeMs: $maxTimeMs,
        );
        $userAgents = $this->findHourlyValueCounts(
            query: $originQuery,
            field: ApiLog::FIELD_USER_AGENT,
            limit: ApiLogHourlyGroup::USER_AGENTS_MAX,
            maxTimeMs: $maxTimeMs,
        );
        $ips = $this->findHourlyValueCounts(
            query: Query::query(...$windowQueries, ...[
                ApiLog::FIELD_EVENT => Query::ne(ApiLogEvent::Connection->value),
                ApiLog::FIELD_IP => Query::ne(null),
            ]),
            field: ApiLog::FIELD_IP,
            limit: ApiLogHourlyGroup::IPS_MAX,
            maxTimeMs: $maxTimeMs,
        );
        $invalidSecretIps = $this->findHourlyValueCounts(
            query: Query::query(...$authFailureQueries, ...[
                ApiLog::FIELD_FAILURE_REASON => Query::eq(ApiUsageHourlyFactory::INVALID_SECRET_FAILURE_REASON),
                ApiLog::FIELD_IP => Query::ne(null),
            ]),
            field: ApiLog::FIELD_IP,
            limit: ApiLogHourlyGroup::INVALID_SECRET_IPS_MAX,
            maxTimeMs: $maxTimeMs,
        );

        return new ArrayCollection(array_map(
            function (array $group) use ($failureReasons, $countries, $asns, $userAgents, $ips, $invalidSecretIps): ApiLogHourlyGroup {
                $groupKey = $this->createGroupKey($group[MongoHelper::FIELD_ID]);

                return $this->apiLogHourlyGroupFactory->createHourlyGroup(
                    group: $group,
                    failureReasons: $this->readValueCounts(results: $failureReasons, groupKey: $groupKey),
                    countries: $this->readValueCounts(results: $countries, groupKey: $groupKey),
                    asns: $this->readValueCounts(results: $asns, groupKey: $groupKey),
                    userAgents: $this->readValueCounts(results: $userAgents, groupKey: $groupKey),
                    ips: $this->readValueCounts(results: $ips, groupKey: $groupKey),
                    distinctIps: (int) ($ips[$groupKey][self::RESULT_DISTINCT] ?? 0),
                    invalidSecretIps: $this->readValueCounts(results: $invalidSecretIps, groupKey: $groupKey),
                );
            },
            $groups,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findHourlyCounters(QueryInterface $query, int $maxTimeMs): array
    {
        $isToolCall = $this->createEventCondition(ApiLogEvent::ToolCall);
        $toolCallValue = static fn (string $field): CondOperator => Expression::cond(
            if: $isToolCall,
            then: Expression::ifNull(Expression::intFieldPath($field), 0),
            else: 0,
        );
        $countIf = static fn (ResolvesToBool $condition): SumAccumulator => Accumulator::sum(Expression::cond(if: $condition, then: 1, else: 0));
        $toolCallWithOutcome = fn (ApiLogOutcome $outcome): AndOperator => Expression::and($isToolCall, $this->createOutcomeCondition($outcome));

        return $this->aggregate(pipeline: new Pipeline(
            Stage::match($query),
            Stage::sort(...[ApiLog::FIELD_DATETIME => Sort::Asc]),
            Stage::group(
                $this->createGroupKeyExpression(),
                ...[
                    ApiLogHourlyGroupFactory::RESULT_LAST_AT => Accumulator::max(Expression::dateFieldPath(ApiLog::FIELD_DATETIME)),
                    ApiLogHourlyGroupFactory::RESULT_USER_ID => Accumulator::last(Expression::intFieldPath(ApiLog::FIELD_USER_ID)),
                    ApiLogHourlyGroupFactory::RESULT_CREDENTIAL_NAME => Accumulator::last(Expression::stringFieldPath(ApiLog::FIELD_CREDENTIAL_NAME)),
                    ApiLogHourlyGroupFactory::RESULT_CREDENTIAL_CLIENT_ID => Accumulator::last(Expression::stringFieldPath(ApiLog::FIELD_CREDENTIAL_CLIENT_ID)),
                    ApiLogHourlyGroupFactory::RESULT_CLIENT_NAME => Accumulator::last(Expression::stringFieldPath(ApiLog::FIELD_CLIENT_NAME)),
                    ApiLogHourlyGroupFactory::RESULT_CLIENT_VERSION => Accumulator::last(Expression::stringFieldPath(ApiLog::FIELD_CLIENT_VERSION)),
                    ApiLogHourlyGroupFactory::RESULT_TOOL_CALLS => $countIf($isToolCall),
                    ApiLogHourlyGroupFactory::RESULT_WRITES => $countIf(Expression::and(
                        $isToolCall,
                        $this->createOutcomeCondition(ApiLogOutcome::Ok),
                        Expression::eq(Expression::boolFieldPath(ApiLog::FIELD_WRITE), true),
                    )),
                    ApiLogHourlyGroupFactory::RESULT_CONFIRMATIONS => $countIf($this->createEventCondition(ApiLogEvent::Confirmation)),
                    ApiLogHourlyGroupFactory::RESULT_ERRORS => $countIf($toolCallWithOutcome(ApiLogOutcome::Error)),
                    ApiLogHourlyGroupFactory::RESULT_DENIED => $countIf(Expression::or(
                        $toolCallWithOutcome(ApiLogOutcome::Denied),
                        $this->createEventCondition(ApiLogEvent::AccessDenied),
                    )),
                    ApiLogHourlyGroupFactory::RESULT_LIMITED => $countIf(Expression::or(
                        $toolCallWithOutcome(ApiLogOutcome::Limited),
                        $this->createEventCondition(ApiLogEvent::RateLimited),
                    )),
                    ApiLogHourlyGroupFactory::RESULT_DURATION_MS_SUM => Accumulator::sum($toolCallValue(ApiLog::FIELD_DURATION_MS)),
                    ApiLogHourlyGroupFactory::RESULT_DURATION_MS_MAX => Accumulator::max($toolCallValue(ApiLog::FIELD_DURATION_MS)),
                    ApiLogHourlyGroupFactory::RESULT_RESPONSE_BYTES_SUM => Accumulator::sum($toolCallValue(ApiLog::FIELD_RESPONSE_BYTES)),
                    ApiLogHourlyGroupFactory::RESULT_CONTEXT_IDS => Accumulator::topN(
                        n: ApiLogHourlyGroup::CONTEXT_IDS_MAX,
                        sortBy: [ApiLog::FIELD_DATETIME => Sort::Desc],
                        output: Expression::stringFieldPath(ApiLog::FIELD_CONTEXT_ID),
                    ),
                ],
            ),
        ), maxTimeMs: $maxTimeMs);
    }

    /**
     * @return array<string, array<string, mixed>> value counts by group key
     */
    private function findHourlyValueCounts(QueryInterface $query, string $field, int $limit, int $maxTimeMs): array
    {
        $results = $this->aggregate(pipeline: new Pipeline(
            Stage::match($query),
            Stage::group(
                [
                    self::KEY_GROUP => $this->createGroupKeyExpression(),
                    self::KEY_VALUE => Expression::ifNull(Expression::fieldPath($field), null),
                ],
                ...[self::RESULT_COUNT => Accumulator::sum(1)],
            ),
            Stage::group(
                Expression::fieldPath(self::PATH_ID_GROUP),
                ...[
                    self::RESULT_VALUES => $this->createTopValues(limit: $limit, valuePath: self::PATH_ID_VALUE),
                    self::RESULT_DISTINCT => Accumulator::sum(1),
                ],
            ),
        ), maxTimeMs: $maxTimeMs);
        $valueCounts = [];
        foreach ($results as $result) {
            $valueCounts[$this->createGroupKey($result[MongoHelper::FIELD_ID])] = $result;
        }

        return $valueCounts;
    }

    /**
     * @param array<string, array<string, mixed>> $results value counts by group key
     *
     * @return list<ApiLogValueCount>
     */
    private function readValueCounts(array $results, string $groupKey): array
    {
        return $this->createValueCounts($results[$groupKey][self::RESULT_VALUES] ?? []);
    }

    /**
     * @return array<string, ExpressionInterface>
     */
    private function createGroupKeyExpression(): array
    {
        return [
            ApiLogHourlyGroupFactory::KEY_HOUR => Expression::dateTrunc(date: Expression::dateFieldPath(ApiLog::FIELD_DATETIME), unit: TimeUnit::Hour),
            ApiLogHourlyGroupFactory::KEY_CHANNEL => Expression::stringFieldPath(ApiLog::FIELD_CHANNEL),
            ApiLogHourlyGroupFactory::KEY_SUBJECT_TYPE => Expression::ifNull(Expression::stringFieldPath(ApiLog::FIELD_SUBJECT_TYPE), null),
            ApiLogHourlyGroupFactory::KEY_SUBJECT_ID => Expression::ifNull(Expression::intFieldPath(ApiLog::FIELD_SUBJECT_ID), null),
            ApiLogHourlyGroupFactory::KEY_CREDENTIAL_TYPE => Expression::ifNull(Expression::stringFieldPath(ApiLog::FIELD_CREDENTIAL_TYPE), null),
            ApiLogHourlyGroupFactory::KEY_CREDENTIAL_ID => Expression::ifNull(Expression::intFieldPath(ApiLog::FIELD_CREDENTIAL_ID), null),
            ApiLogHourlyGroupFactory::KEY_OPERATION => Expression::ifNull(Expression::stringFieldPath(ApiLog::FIELD_OPERATION), null),
        ];
    }

    /**
     * @param array<string, mixed> $key
     */
    private function createGroupKey(array $key): string
    {
        return json_encode(
            value: [
                ApiLogResultHelper::createDatetime($key[ApiLogHourlyGroupFactory::KEY_HOUR])->getTimestamp(),
                $key[ApiLogHourlyGroupFactory::KEY_CHANNEL] ?? null,
                $key[ApiLogHourlyGroupFactory::KEY_SUBJECT_TYPE] ?? null,
                $key[ApiLogHourlyGroupFactory::KEY_SUBJECT_ID] ?? null,
                $key[ApiLogHourlyGroupFactory::KEY_CREDENTIAL_TYPE] ?? null,
                $key[ApiLogHourlyGroupFactory::KEY_CREDENTIAL_ID] ?? null,
                $key[ApiLogHourlyGroupFactory::KEY_OPERATION] ?? null,
            ],
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function createEventCondition(ApiLogEvent $event): EqOperator
    {
        return Expression::eq(Expression::stringFieldPath(ApiLog::FIELD_EVENT), $event->value);
    }

    private function createOutcomeCondition(ApiLogOutcome $outcome): EqOperator
    {
        return Expression::eq(Expression::stringFieldPath(ApiLog::FIELD_OUTCOME), $outcome->value);
    }
}
