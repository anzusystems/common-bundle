<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Repository;

use AnzuSystems\CommonBundle\ApiFilter\ApiQueryMongo;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Helper\ApiLogResultHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailureIpGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Log\Model\Filter\AbstractApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use BackedEnum;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use MongoDB\Builder\Accumulator;
use MongoDB\Builder\Expression;
use MongoDB\Builder\Pipeline;
use MongoDB\Builder\Query;
use MongoDB\Builder\Stage;
use MongoDB\Builder\Type\FieldQueryInterface;
use MongoDB\Builder\Type\Sort;
use MongoDB\Collection as MongoCollection;

final readonly class ApiLogRepository extends AbstractApiLogRepository
{
    private const int LOOKAHEAD = 1;

    private const string KEY_IP = 'ip';
    private const string KEY_FAILURE_REASON = 'failureReason';
    private const string KEY_USER_AGENT = 'userAgent';
    private const string PATH_ID_IP = MongoHelper::FIELD_ID . '.' . self::KEY_IP;
    private const string PATH_ID_FAILURE_REASON = MongoHelper::FIELD_ID . '.' . self::KEY_FAILURE_REASON;
    private const string PATH_ID_USER_AGENT = MongoHelper::FIELD_ID . '.' . self::KEY_USER_AGENT;

    private const string RESULT_LAST_AT = 'lastAt';
    private const string RESULT_COUNTRY = 'country';
    private const string RESULT_ASN = 'asn';
    private const string RESULT_REASONS = 'reasons';
    private const string RESULT_USER_AGENTS = 'userAgents';

    public function __construct(
        MongoCollection $apiLogCollection,
        private int $queryMaxTimeMs = ApiQueryMongo::DEFAULT_QUERY_MAX_TIME_MS,
    ) {
        parent::__construct($apiLogCollection);
    }

    /**
     * @return Collection<int, ApiLog> limit + 1 records, newest first
     */
    public function findAllByCallFilter(
        AbstractApiLogCallFilter $filter,
        ?int $userId,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
    ): Collection {
        $documents = $this->apiLogCollection->find(Query::query(
            ...$this->createWindowQueries(from: $from, until: $until, untilIncluded: true),
            ...$this->createFilterQueries([
                ApiLog::FIELD_CHANNEL => $filter->channel,
                ApiLog::FIELD_USER_ID => $userId,
                ApiLog::FIELD_CREDENTIAL_TYPE => $filter->credentialType,
                ApiLog::FIELD_CREDENTIAL_ID => $filter->credentialId,
                ApiLog::FIELD_CREDENTIAL_NAME => $filter->credentialName,
                ApiLog::FIELD_OPERATION => $filter->operation,
                ApiLog::FIELD_IP => $filter->ip,
                ApiLog::FIELD_OUTCOME => $filter->outcomes,
                ApiLog::FIELD_EVENT => $filter->events,
                ApiLog::FIELD_CONTEXT_ID => $filter->contextIds,
            ]),
        ), [
            'sort' => [
                MongoHelper::FIELD_ID => MongoHelper::SORT_DESC,
            ],
            'skip' => $filter->offset,
            'limit' => $filter->limit + self::LOOKAHEAD,
            'maxTimeMS' => $this->queryMaxTimeMs,
            'typeMap' => MongoHelper::RAW_ARRAY_TYPE_MAP,
        ]);

        return $this->createApiLogs($documents);
    }

    /**
     * @return Collection<int, ApiLogAuthFailureIpGroup> limit + 1 groups
     */
    public function findAllAuthFailureIpGroupsByFilter(
        ApiLogAuthFailureFilter $filter,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
    ): Collection {
        $queries = [
            ...$this->createWindowQueries(from: $from, until: $until, untilIncluded: true),
            ...$this->createFilterQueries([
                ApiLog::FIELD_EVENT => ApiLogEvent::AuthFailure,
                ApiLog::FIELD_CHANNEL => $filter->channel,
                ApiLog::FIELD_USER_ID => $filter->userId,
            ]),
            ApiLog::FIELD_FAILURE_REASON => empty($filter->failureReasons)
                ? Query::ne(ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON)
                : Query::in($filter->failureReasons),
        ];
        $results = $this->aggregate(pipeline: new Pipeline(
            Stage::match(Query::query(...$queries, ...[ApiLog::FIELD_IP => Query::ne(null)])),
            Stage::sort(...[ApiLog::FIELD_DATETIME => Sort::Asc]),
            Stage::group(
                [
                    self::KEY_IP => Expression::stringFieldPath(ApiLog::FIELD_IP),
                    self::KEY_FAILURE_REASON => Expression::stringFieldPath(ApiLog::FIELD_FAILURE_REASON),
                ],
                ...[
                    self::RESULT_COUNT => Accumulator::sum(1),
                    self::RESULT_LAST_AT => Accumulator::max(Expression::dateFieldPath(ApiLog::FIELD_DATETIME)),
                    self::RESULT_COUNTRY => Accumulator::last(Expression::stringFieldPath(ApiLog::FIELD_COUNTRY)),
                    self::RESULT_ASN => Accumulator::last(Expression::intFieldPath(ApiLog::FIELD_ASN)),
                ],
            ),
            Stage::sort(...[self::RESULT_LAST_AT => Sort::Asc]),
            Stage::group(
                Expression::stringFieldPath(self::PATH_ID_IP),
                ...[
                    self::RESULT_COUNT => Accumulator::sum(Expression::intFieldPath(self::RESULT_COUNT)),
                    self::RESULT_LAST_AT => Accumulator::max(Expression::dateFieldPath(self::RESULT_LAST_AT)),
                    self::RESULT_COUNTRY => Accumulator::last(Expression::stringFieldPath(self::RESULT_COUNTRY)),
                    self::RESULT_ASN => Accumulator::last(Expression::intFieldPath(self::RESULT_ASN)),
                    self::RESULT_REASONS => $this->createTopValues(limit: ApiLogAuthFailureIpGroup::REASONS_MAX, valuePath: self::PATH_ID_FAILURE_REASON),
                ],
            ),
            Stage::sort(...[self::RESULT_COUNT => Sort::Desc, self::RESULT_LAST_AT => Sort::Desc, MongoHelper::FIELD_ID => Sort::Asc]),
            Stage::skip($filter->offset),
            Stage::limit($filter->limit + self::LOOKAHEAD),
        ), maxTimeMs: $this->queryMaxTimeMs);
        if (empty($results)) {
            return new ArrayCollection();
        }
        $ips = array_map(static fn (array $result): string => (string) $result[MongoHelper::FIELD_ID], $results);
        $userAgents = $this->findAuthFailureUserAgentsByIps(queries: $queries, ips: $ips);

        return new ArrayCollection(array_map(
            fn (array $result): ApiLogAuthFailureIpGroup => new ApiLogAuthFailureIpGroup(
                ip: (string) $result[MongoHelper::FIELD_ID],
                country: ApiLogResultHelper::readString($result, self::RESULT_COUNTRY),
                asn: ApiLogResultHelper::readInt($result, self::RESULT_ASN),
                count: (int) $result[self::RESULT_COUNT],
                lastAt: ApiLogResultHelper::createDatetime($result[self::RESULT_LAST_AT]),
                reasons: $this->createValueCounts($result[self::RESULT_REASONS]),
                userAgents: $userAgents[(string) $result[MongoHelper::FIELD_ID]] ?? [],
            ),
            $results,
        ));
    }

    /**
     * @return Collection<int, ApiLog>
     */
    public function findAllToolCallsByContextId(string $contextId, DateTimeImmutable $from, int $limit): Collection
    {
        $documents = $this->apiLogCollection->find(Query::query(...[
            ApiLog::FIELD_CONTEXT_ID => Query::eq($contextId),
            ApiLog::FIELD_EVENT => Query::eq(ApiLogEvent::ToolCall->value),
            ApiLog::FIELD_CHANNEL => Query::eq(ApiLogChannel::Mcp->value),
            ApiLog::FIELD_DATETIME => Query::gte($from),
            MongoHelper::FIELD_ID => Query::gte(MongoHelper::minObjectIdFor($from->modify(MongoHelper::ID_LOWER_BOUND_SLACK))),
        ]), [
            'sort' => [
                ApiLog::FIELD_DATETIME => MongoHelper::SORT_DESC,
                MongoHelper::FIELD_ID => MongoHelper::SORT_DESC,
            ],
            'limit' => $limit,
            'maxTimeMS' => $this->queryMaxTimeMs,
            'typeMap' => MongoHelper::RAW_ARRAY_TYPE_MAP,
        ]);

        return $this->createApiLogs($documents);
    }

    /**
     * @param array<string, FieldQueryInterface> $queries
     * @param list<string> $ips
     *
     * @return array<string, list<ApiLogValueCount>> user agents by IP
     */
    private function findAuthFailureUserAgentsByIps(array $queries, array $ips): array
    {
        $results = $this->aggregate(pipeline: new Pipeline(
            Stage::match(Query::query(...$queries, ...[ApiLog::FIELD_IP => Query::in($ips)])),
            Stage::group(
                [
                    self::KEY_IP => Expression::stringFieldPath(ApiLog::FIELD_IP),
                    self::KEY_USER_AGENT => Expression::stringFieldPath(ApiLog::FIELD_USER_AGENT),
                ],
                ...[self::RESULT_COUNT => Accumulator::sum(1)],
            ),
            Stage::group(
                Expression::stringFieldPath(self::PATH_ID_IP),
                ...[self::RESULT_USER_AGENTS => $this->createTopValues(limit: ApiLogAuthFailureIpGroup::USER_AGENTS_MAX, valuePath: self::PATH_ID_USER_AGENT)],
            ),
        ), maxTimeMs: $this->queryMaxTimeMs);
        $userAgents = [];
        foreach ($results as $result) {
            $userAgents[(string) $result[MongoHelper::FIELD_ID]] = $this->createValueCounts($result[self::RESULT_USER_AGENTS]);
        }

        return $userAgents;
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
     * @param array<string, BackedEnum|list<BackedEnum|string>|int|string|null> $values
     *
     * @return array<string, FieldQueryInterface>
     */
    private function createFilterQueries(array $values): array
    {
        return array_map(
            fn (BackedEnum|array|int|string $value): FieldQueryInterface => is_array($value)
                ? Query::in(array_map($this->createQueryValue(...), $value))
                : Query::eq($this->createQueryValue($value)),
            array_filter($values, static fn (mixed $value): bool => null !== $value && [] !== $value),
        );
    }

    private function createQueryValue(BackedEnum|int|string $value): int|string
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
