<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Repository;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageBreakdown;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageConnectionHour;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageHourDigest;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageKeySeries;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageClientRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageConnectionRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageToolRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageTotals;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageUserRow;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Enum\ApiUsageSeriesBy;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageDaySegment;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageHourlyFilter;
use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Repository\AbstractAnzuRepository;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Order;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use UnexpectedValueException;

/**
 * @extends AbstractAnzuRepository<AbstractApiUsageHourly>
 */
final class ApiUsageHourlyRepository extends AbstractAnzuRepository
{
    public const int INSERT_BATCH_SIZE = 500;

    private const string ALIAS = 'apiUsageHourly';
    private const string DAY_EPOCH = '1970-01-01';
    private const string TIMEZONE_UTC = 'UTC';
    private const string BREAKDOWN_ITEM_VALUE_TYPE = 'VARCHAR(' . ApiLog::USER_AGENT_MAX_LENGTH . ')';

    private const string FIELD_ID = 'id';
    private const string FIELD_HOUR = 'hour';
    private const string FIELD_CHANNEL = 'channel';
    private const string FIELD_SUBJECT_TYPE = 'subjectType';
    private const string FIELD_SUBJECT_ID = 'subjectId';
    private const string FIELD_CREDENTIAL_TYPE = 'credentialType';
    private const string FIELD_CREDENTIAL_ID = 'credentialId';
    private const string FIELD_OPERATION = 'operation';
    private const string FIELD_CREDENTIAL_NAME = 'credentialName';
    private const string FIELD_CREDENTIAL_CLIENT_ID = 'credentialClientId';
    private const string FIELD_CLIENT_NAME = 'clientName';
    private const string FIELD_CALLS = 'calls';
    private const string FIELD_WRITES = 'writes';
    private const string FIELD_CONFIRMATIONS = 'confirmations';
    private const string FIELD_ERRORS = 'errors';
    private const string FIELD_DENIED = 'denied';
    private const string FIELD_LIMITED = 'limited';
    private const string FIELD_AUTH_FAILURES = 'authFailures';
    private const string FIELD_UNKNOWN_TOKEN_FAILURES = 'unknownTokenFailures';
    private const string FIELD_DISTINCT_IPS = 'distinctIps';
    private const string FIELD_DURATION_MS_MAX = 'durationMsMax';
    private const string FIELD_DURATION_MS_SUM = 'durationMsSum';
    private const string FIELD_RESPONSE_BYTES_SUM = 'responseBytesSum';
    private const string FIELD_BREAKDOWN = 'breakdown';
    private const string FIELD_LAST_SEEN_AT = 'lastSeenAt';

    private const array INSERT_FIELD_TYPES = [
        self::FIELD_HOUR => Types::DATETIME_IMMUTABLE,
        self::FIELD_CHANNEL => Types::STRING,
        self::FIELD_SUBJECT_TYPE => Types::STRING,
        self::FIELD_SUBJECT_ID => Types::INTEGER,
        self::FIELD_CREDENTIAL_TYPE => Types::STRING,
        self::FIELD_CREDENTIAL_ID => Types::INTEGER,
        self::FIELD_OPERATION => Types::STRING,
        self::FIELD_CREDENTIAL_NAME => Types::STRING,
        self::FIELD_CREDENTIAL_CLIENT_ID => Types::STRING,
        self::FIELD_CLIENT_NAME => Types::STRING,
        self::FIELD_CALLS => Types::INTEGER,
        self::FIELD_WRITES => Types::INTEGER,
        self::FIELD_CONFIRMATIONS => Types::INTEGER,
        self::FIELD_ERRORS => Types::INTEGER,
        self::FIELD_DENIED => Types::INTEGER,
        self::FIELD_LIMITED => Types::INTEGER,
        self::FIELD_AUTH_FAILURES => Types::INTEGER,
        self::FIELD_UNKNOWN_TOKEN_FAILURES => Types::INTEGER,
        self::FIELD_DISTINCT_IPS => Types::INTEGER,
        self::FIELD_DURATION_MS_MAX => Types::INTEGER,
        self::FIELD_DURATION_MS_SUM => Types::BIGINT,
        self::FIELD_RESPONSE_BYTES_SUM => Types::BIGINT,
        self::FIELD_BREAKDOWN => Types::JSON,
        self::FIELD_LAST_SEEN_AT => Types::DATETIME_IMMUTABLE,
    ];

    private const string RESULT_HOUR = 'hourValue';
    private const string RESULT_ROWS = 'rowCount';
    private const string RESULT_COUNTERS = 'counters';
    private const string RESULT_LAST_SEEN_AT = 'lastSeenAtValue';
    private const string RESULT_CREDENTIAL_TYPE = 'credentialTypeValue';
    private const string RESULT_CREDENTIAL_ID = 'credentialIdValue';
    private const string RESULT_CREDENTIAL_NAME = 'credentialNameValue';
    private const string RESULT_USER_ID = 'userIdValue';
    private const string RESULT_OPERATION = 'operationValue';
    private const string RESULT_CALLS = 'callsSum';
    private const string RESULT_WRITES = 'writesSum';
    private const string RESULT_ERRORS = 'errorsSum';
    private const string RESULT_LIMITED = 'limitedSum';
    private const string RESULT_DURATION_MS_SUM = 'durationMsSumValue';
    private const string RESULT_DURATION_MS_MAX = 'durationMsMaxValue';
    private const string RESULT_CONNECTIONS = 'connectionCount';
    private const string RESULT_USERS = 'userCount';
    private const string RESULT_LAST_USED_AT = 'lastUsedAtValue';
    private const string RESULT_POINT = 'pointValue';
    private const string RESULT_OPERATION_CALLS_FORMAT = 'operationCalls%d';
    private const string RESULT_ACTIVE_USERS = 'activeUsers';
    private const string RESULT_ACTIVE_OAUTH = 'activeOAuthConnections';
    private const string RESULT_ACTIVE_PATS = 'activePersonalAccessTokens';
    private const string NATIVE_CREDENTIAL_TYPE = 'credential_type';
    private const string NATIVE_CREDENTIAL_ID = 'credential_id';
    private const string NATIVE_ITEM_VALUE = 'item_value';

    /**
     * @param class-string<AbstractApiUsageHourly> $entityClass
     */
    public function __construct(
        ManagerRegistry $registry,
        private readonly string $entityClass,
    ) {
        parent::__construct($registry);
    }

    public function deleteAllByHourRange(DateTimeImmutable $from, DateTimeImmutable $until): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->delete($this->entityClass, self::ALIAS)
            ->where($this->field(self::FIELD_HOUR) . ' >= :from')
            ->andWhere($this->field(self::FIELD_HOUR) . ' < :until')
            ->setParameter(key: 'from', value: $from, type: Types::DATETIME_IMMUTABLE)
            ->setParameter(key: 'until', value: $until, type: Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * @param Collection<int, AbstractApiUsageHourly> $rows
     */
    public function insertAll(Collection $rows): int
    {
        $metadata = $this->getClassMetadata();
        $columns = array_map(
            static fn (string $field): string => $metadata->getColumnName($field),
            array_keys(self::INSERT_FIELD_TYPES),
        );
        $rowPlaceholders = sprintf('(%s)', implode(', ', array_fill(start_index: 0, count: count($columns), value: '?')));
        $connection = $this->getEntityManager()->getConnection();
        $inserted = 0;
        foreach (array_chunk($rows->getValues(), self::INSERT_BATCH_SIZE) as $batch) {
            $params = [];
            $types = [];
            foreach ($batch as $row) {
                array_push($params, ...array_values($this->createInsertValues($row)));
                array_push($types, ...array_values(self::INSERT_FIELD_TYPES));
            }
            $inserted += (int) $connection->executeStatement(
                sql: sprintf(
                    'INSERT INTO %s (%s) VALUES %s',
                    $metadata->getTableName(),
                    implode(', ', $columns),
                    implode(', ', array_fill(start_index: 0, count: count($batch), value: $rowPlaceholders)),
                ),
                params: $params,
                types: $types,
            );
        }

        return $inserted;
    }

    public function deleteBatchByHourBefore(DateTimeImmutable $before, int $batchSize): int
    {
        $metadata = $this->getClassMetadata();

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            sql: sprintf(
                'DELETE FROM %s WHERE %s < :before LIMIT :batchSize',
                $metadata->getTableName(),
                $metadata->getColumnName(self::FIELD_HOUR),
            ),
            params: ['before' => $before, 'batchSize' => $batchSize],
            types: ['before' => Types::DATETIME_IMMUTABLE, 'batchSize' => Types::INTEGER],
        );
    }

    /**
     * @return Collection<int, ApiUsageHourDigest> hours with at least one row
     */
    public function findAllHourDigestsByHourRange(DateTimeImmutable $from, DateTimeImmutable $until): Collection
    {
        $counters = implode(' + ', array_map($this->field(...), AbstractApiUsageHourly::DIGEST_COUNTER_FIELDS));
        $results = $this->createQueryBuilder(self::ALIAS)
            ->select($this->field(self::FIELD_HOUR) . ' AS ' . self::RESULT_HOUR)
            ->addSelect(sprintf('COUNT(%s) AS %s', $this->field(self::FIELD_ID), self::RESULT_ROWS))
            ->addSelect(sprintf('SUM(%s) AS %s', $counters, self::RESULT_COUNTERS))
            ->addSelect(sprintf('MAX(%s) AS %s', $this->field(self::FIELD_LAST_SEEN_AT), self::RESULT_LAST_SEEN_AT))
            ->where($this->field(self::FIELD_HOUR) . ' >= :from')
            ->andWhere($this->field(self::FIELD_HOUR) . ' < :until')
            ->setParameter(key: 'from', value: $from, type: Types::DATETIME_IMMUTABLE)
            ->setParameter(key: 'until', value: $until, type: Types::DATETIME_IMMUTABLE)
            ->groupBy($this->field(self::FIELD_HOUR))
            ->getQuery()
            ->getArrayResult();

        return new ArrayCollection(array_map(
            fn (array $result): ApiUsageHourDigest => new ApiUsageHourDigest(
                hour: $this->createDatetime($result[self::RESULT_HOUR]),
                rows: (int) $result[self::RESULT_ROWS],
                counters: (int) $result[self::RESULT_COUNTERS],
                lastSeenAt: $this->createNullableDatetime($result[self::RESULT_LAST_SEEN_AT]),
            ),
            $results,
        ));
    }

    public function findTotalsByFilter(ApiUsageHourlyFilter $filter): ApiUsageTotals
    {
        $queryBuilder = $this->createFilteredQueryBuilder($filter)
            ->select(sprintf(
                'COUNT(DISTINCT %s) AS %s',
                $this->createValueWhen(
                    condition: sprintf('%s > 0 AND %s = :userSubjectType', $this->field(self::FIELD_CALLS), $this->field(self::FIELD_SUBJECT_TYPE)),
                    value: $this->field(self::FIELD_SUBJECT_ID),
                ),
                self::RESULT_ACTIVE_USERS,
            ))
            ->addSelect($this->createActiveConnectionsSelect(parameter: 'oauthCredentialType', result: self::RESULT_ACTIVE_OAUTH))
            ->addSelect($this->createActiveConnectionsSelect(parameter: 'patCredentialType', result: self::RESULT_ACTIVE_PATS))
            ->setParameter('userSubjectType', ApiLogSubjectType::User->value)
            ->setParameter('oauthCredentialType', McpAuthMethod::OAuth->value)
            ->setParameter('patCredentialType', McpAuthMethod::PersonalAccessToken->value);
        foreach (AbstractApiUsageHourly::DIGEST_COUNTER_FIELDS as $field) {
            $queryBuilder->addSelect(sprintf('SUM(%s) AS %s', $this->field($field), $field));
        }
        /** @var array<string, mixed> $totals */
        $totals = $queryBuilder->getQuery()->getSingleResult();
        $lastUsed = $this->findLastUsedByFilter($filter);
        $activeOAuthConnections = (int) $totals[self::RESULT_ACTIVE_OAUTH];
        $activePersonalAccessTokens = (int) $totals[self::RESULT_ACTIVE_PATS];

        return new ApiUsageTotals(
            calls: (int) $totals[self::FIELD_CALLS],
            writes: (int) $totals[self::FIELD_WRITES],
            confirmations: (int) $totals[self::FIELD_CONFIRMATIONS],
            errors: (int) $totals[self::FIELD_ERRORS],
            denied: (int) $totals[self::FIELD_DENIED],
            limited: (int) $totals[self::FIELD_LIMITED],
            authFailures: (int) $totals[self::FIELD_AUTH_FAILURES],
            unknownTokenFailures: (int) $totals[self::FIELD_UNKNOWN_TOKEN_FAILURES],
            activeUsers: (int) $totals[self::RESULT_ACTIVE_USERS],
            activeConnections: $activeOAuthConnections + $activePersonalAccessTokens,
            activeOAuthConnections: $activeOAuthConnections,
            activePersonalAccessTokens: $activePersonalAccessTokens,
            lastUsedAt: $this->createNullableDatetime($lastUsed[self::RESULT_LAST_SEEN_AT] ?? null),
            lastUsedCredentialName: $this->readNullableString($lastUsed[self::RESULT_CREDENTIAL_NAME] ?? null),
        );
    }

    /**
     * @return Collection<int, ApiUsageKeySeries> keys without points
     */
    public function findAllSeriesKeysByFilter(ApiUsageHourlyFilter $filter, ApiUsageSeriesBy $seriesBy, int $limit): Collection
    {
        $queryBuilder = $this->createSeriesQueryBuilder($filter)
            ->orderBy(self::RESULT_CALLS, Order::Descending->value)
            ->setMaxResults($limit);
        $this->addSeriesKeySelect(queryBuilder: $queryBuilder, seriesBy: $seriesBy);

        return new ArrayCollection(array_map(
            $this->createKeySeries(...),
            $queryBuilder->getQuery()->getArrayResult(),
        ));
    }

    /**
     * @param Collection<int, ApiUsageKeySeries> $keySeries
     *
     * @return Collection<int, ApiUsageKeySeries> the same keys with the points of the segment
     */
    public function findAllSeriesPointsByFilter(
        ApiUsageHourlyFilter $filter,
        ApiUsageSeriesBy $seriesBy,
        Collection $keySeries,
        ?ApiUsageDaySegment $daySegment,
    ): Collection {
        if ($keySeries->isEmpty()) {
            return $keySeries;
        }
        $queryBuilder = $this->createSeriesQueryBuilder($filter)
            ->orderBy(self::RESULT_POINT, Order::Ascending->value);
        $this->addSeriesKeySelect(queryBuilder: $queryBuilder, seriesBy: $seriesBy);
        $this->addPointSelect(queryBuilder: $queryBuilder, daySegment: $daySegment);
        $queryBuilder->andWhere($this->addSeriesKeysCondition(queryBuilder: $queryBuilder, seriesBy: $seriesBy, keySeries: $keySeries));
        $pointsByKey = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $result) {
            $pointsByKey[$this->createKeySeries($result)->getKey()][] = $this->createPoint(result: $result, daySegment: $daySegment);
        }

        return $keySeries->map(
            static fn (ApiUsageKeySeries $series): ApiUsageKeySeries => $series->withPoints(
                new ArrayCollection($pointsByKey[$series->getKey()] ?? []),
            ),
        );
    }

    /**
     * @param Collection<int, ApiUsageKeySeries> $keySeries
     *
     * @return Collection<int, ApiUsagePoint>
     */
    public function findAllOtherPointsByFilter(
        ApiUsageHourlyFilter $filter,
        ApiUsageSeriesBy $seriesBy,
        Collection $keySeries,
        ?ApiUsageDaySegment $daySegment,
    ): Collection {
        $queryBuilder = $this->createSeriesQueryBuilder($filter)
            ->orderBy(self::RESULT_POINT, Order::Ascending->value);
        $this->addPointSelect(queryBuilder: $queryBuilder, daySegment: $daySegment);
        if (false === $keySeries->isEmpty()) {
            $queryBuilder->andWhere(sprintf(
                'NOT (%s)',
                $this->addSeriesKeysCondition(queryBuilder: $queryBuilder, seriesBy: $seriesBy, keySeries: $keySeries),
            ));
        }

        return new ArrayCollection(array_map(
            fn (array $result): ApiUsagePoint => $this->createPoint(result: $result, daySegment: $daySegment),
            $queryBuilder->getQuery()->getArrayResult(),
        ));
    }

    /**
     * @return Collection<int, ApiUsageUserRow>
     */
    public function findAllUserRowsByFilter(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        $results = $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_SUBJECT_ID) . ' AS ' . self::RESULT_USER_ID)
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_WRITES), self::RESULT_WRITES))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_ERRORS), self::RESULT_ERRORS))
            ->addSelect($this->createLastUsedAtSelect())
            ->andWhere($this->field(self::FIELD_SUBJECT_TYPE) . ' = :userSubjectType')
            ->setParameter('userSubjectType', ApiLogSubjectType::User->value)
            ->groupBy($this->field(self::FIELD_SUBJECT_ID))
            ->having(sprintf('SUM(%s) > 0', $this->field(self::FIELD_CALLS)))
            ->orderBy(self::RESULT_CALLS, Order::Descending->value)
            ->addOrderBy(self::RESULT_USER_ID, Order::Ascending->value)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return new ArrayCollection(array_map(
            fn (array $result): ApiUsageUserRow => new ApiUsageUserRow(
                userId: (int) $result[self::RESULT_USER_ID],
                calls: (int) $result[self::RESULT_CALLS],
                previousCalls: 0,
                writes: (int) $result[self::RESULT_WRITES],
                errors: (int) $result[self::RESULT_ERRORS],
                lastUsedAt: $this->createDatetime($result[self::RESULT_LAST_USED_AT]),
            ),
            $results,
        ));
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, int> calls by user id
     */
    public function findCallsByUserIds(ApiUsageHourlyFilter $filter, array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }
        $results = $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_SUBJECT_ID) . ' AS ' . self::RESULT_USER_ID)
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->andWhere($this->field(self::FIELD_SUBJECT_TYPE) . ' = :userSubjectType')
            ->andWhere($this->field(self::FIELD_SUBJECT_ID) . ' IN (:userIds)')
            ->setParameter('userSubjectType', ApiLogSubjectType::User->value)
            ->setParameter(key: 'userIds', value: $userIds, type: ArrayParameterType::INTEGER)
            ->groupBy($this->field(self::FIELD_SUBJECT_ID))
            ->getQuery()
            ->getArrayResult();
        $calls = [];
        foreach ($results as $result) {
            $calls[(int) $result[self::RESULT_USER_ID]] = (int) $result[self::RESULT_CALLS];
        }

        return $calls;
    }

    /**
     * @return Collection<int, ApiUsageToolRow>
     */
    public function findAllToolRowsByFilter(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        $results = $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_OPERATION) . ' AS ' . self::RESULT_OPERATION)
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_ERRORS), self::RESULT_ERRORS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_DURATION_MS_SUM), self::RESULT_DURATION_MS_SUM))
            ->addSelect(sprintf('MAX(%s) AS %s', $this->field(self::FIELD_DURATION_MS_MAX), self::RESULT_DURATION_MS_MAX))
            ->andWhere($this->field(self::FIELD_OPERATION) . ' IS NOT NULL')
            ->groupBy($this->field(self::FIELD_OPERATION))
            ->having(sprintf('SUM(%s) > 0', $this->field(self::FIELD_CALLS)))
            ->orderBy(self::RESULT_CALLS, Order::Descending->value)
            ->addOrderBy(self::RESULT_OPERATION, Order::Ascending->value)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return new ArrayCollection(array_map(
            static fn (array $result): ApiUsageToolRow => new ApiUsageToolRow(
                operation: (string) $result[self::RESULT_OPERATION],
                calls: (int) $result[self::RESULT_CALLS],
                errors: (int) $result[self::RESULT_ERRORS],
                durationMsAvg: intdiv((int) $result[self::RESULT_DURATION_MS_SUM], max(1, (int) $result[self::RESULT_CALLS])),
                durationMsMax: (int) $result[self::RESULT_DURATION_MS_MAX],
            ),
            $results,
        ));
    }

    /**
     * @return Collection<int, ApiUsageClientRow>
     */
    public function findAllClientRowsByFilter(ApiUsageHourlyFilter $filter, int $limit): Collection
    {
        $results = $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_CREDENTIAL_TYPE) . ' AS ' . self::RESULT_CREDENTIAL_TYPE)
            ->addSelect($this->field(self::FIELD_CREDENTIAL_NAME) . ' AS ' . self::RESULT_CREDENTIAL_NAME)
            ->addSelect(sprintf('COUNT(DISTINCT %s) AS %s', $this->field(self::FIELD_CREDENTIAL_ID), self::RESULT_CONNECTIONS))
            ->addSelect(sprintf('COUNT(DISTINCT %s) AS %s', $this->field(self::FIELD_SUBJECT_ID), self::RESULT_USERS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_ERRORS), self::RESULT_ERRORS))
            ->andWhere($this->field(self::FIELD_CREDENTIAL_TYPE) . ' IS NOT NULL')
            ->groupBy($this->field(self::FIELD_CREDENTIAL_TYPE))
            ->addGroupBy($this->field(self::FIELD_CREDENTIAL_NAME))
            ->orderBy(self::RESULT_CALLS, Order::Descending->value)
            ->addOrderBy(self::RESULT_CREDENTIAL_TYPE, Order::Ascending->value)
            ->addOrderBy(self::RESULT_CREDENTIAL_NAME, Order::Ascending->value)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return new ArrayCollection(array_map(
            fn (array $result): ApiUsageClientRow => new ApiUsageClientRow(
                credentialType: $this->createAuthMethod($result[self::RESULT_CREDENTIAL_TYPE]),
                credentialName: $this->readNullableString($result[self::RESULT_CREDENTIAL_NAME]),
                connections: (int) $result[self::RESULT_CONNECTIONS],
                users: (int) $result[self::RESULT_USERS],
                calls: (int) $result[self::RESULT_CALLS],
                errors: (int) $result[self::RESULT_ERRORS],
            ),
            $results,
        ));
    }

    /**
     * @return Collection<int, ApiUsageConnectionRow> with the countries of each connection
     */
    public function findAllConnectionRowsByFilter(ApiUsageHourlyFilter $filter): Collection
    {
        $results = $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_CREDENTIAL_TYPE) . ' AS ' . self::RESULT_CREDENTIAL_TYPE)
            ->addSelect($this->field(self::FIELD_CREDENTIAL_ID) . ' AS ' . self::RESULT_CREDENTIAL_ID)
            ->addSelect(sprintf('MAX(%s) AS %s', $this->field(self::FIELD_CREDENTIAL_NAME), self::RESULT_CREDENTIAL_NAME))
            ->addSelect(sprintf('MAX(%s) AS %s', $this->field(self::FIELD_SUBJECT_ID), self::RESULT_USER_ID))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_ERRORS), self::RESULT_ERRORS))
            ->addSelect($this->createLastUsedAtSelect())
            ->andWhere($this->field(self::FIELD_CREDENTIAL_TYPE) . ' IS NOT NULL')
            ->groupBy($this->field(self::FIELD_CREDENTIAL_TYPE))
            ->addGroupBy($this->field(self::FIELD_CREDENTIAL_ID))
            ->orderBy(self::RESULT_CALLS, Order::Descending->value)
            ->addOrderBy(self::RESULT_CREDENTIAL_TYPE, Order::Ascending->value)
            ->addOrderBy(self::RESULT_CREDENTIAL_ID, Order::Ascending->value)
            ->getQuery()
            ->getArrayResult();

        $rows = new ArrayCollection(array_map(
            fn (array $result): ApiUsageConnectionRow => new ApiUsageConnectionRow(
                credentialType: $this->createAuthMethod($result[self::RESULT_CREDENTIAL_TYPE]),
                credentialId: (int) $result[self::RESULT_CREDENTIAL_ID],
                credentialName: $this->readNullableString($result[self::RESULT_CREDENTIAL_NAME]),
                userId: $this->readNullableInt($result[self::RESULT_USER_ID]),
                calls: (int) $result[self::RESULT_CALLS],
                errors: (int) $result[self::RESULT_ERRORS],
                countries: [],
                lastUsedAt: $this->createNullableDatetime($result[self::RESULT_LAST_USED_AT]),
            ),
            $results,
        ));
        $credentialIdsByType = [];
        foreach ($rows as $row) {
            $credentialIdsByType[$row->credentialType->value][] = $row->credentialId;
        }
        $countries = $this->findBreakdownValuesByCredentialIds(
            channel: $filter->channel,
            credentialIdsByType: $credentialIdsByType,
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
     * @return Collection<string, Collection<int, ApiUsageConnectionHour>>
     */
    public function findConnectionHoursByCredentials(
        ApiLogChannel $channel,
        Collection $credentials,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        array $operations,
    ): Collection {
        if ($credentials->isEmpty()) {
            return new ArrayCollection();
        }
        $queryBuilder = $this->createChannelQueryBuilder($channel)
            ->select($this->field(self::FIELD_CREDENTIAL_TYPE) . ' AS ' . self::RESULT_CREDENTIAL_TYPE)
            ->addSelect($this->field(self::FIELD_CREDENTIAL_ID) . ' AS ' . self::RESULT_CREDENTIAL_ID)
            ->addSelect($this->field(self::FIELD_HOUR) . ' AS ' . self::RESULT_HOUR)
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->addSelect(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_LIMITED), self::RESULT_LIMITED))
            ->andWhere($this->field(self::FIELD_HOUR) . ' >= :from')
            ->andWhere($this->field(self::FIELD_HOUR) . ' < :until')
            ->setParameter(key: 'from', value: $from, type: Types::DATETIME_IMMUTABLE)
            ->setParameter(key: 'until', value: $until, type: Types::DATETIME_IMMUTABLE)
            ->groupBy($this->field(self::FIELD_CREDENTIAL_TYPE))
            ->addGroupBy($this->field(self::FIELD_CREDENTIAL_ID))
            ->addGroupBy($this->field(self::FIELD_HOUR))
            ->having(sprintf('SUM(%s) > 0 OR SUM(%s) > 0', $this->field(self::FIELD_CALLS), $this->field(self::FIELD_LIMITED)))
            ->orderBy(self::RESULT_HOUR, Order::Ascending->value);
        $queryBuilder->andWhere($this->addCredentialsCondition(queryBuilder: $queryBuilder, credentials: $credentials));
        foreach ($operations as $index => $operation) {
            $queryBuilder
                ->addSelect(sprintf(
                    'SUM(CASE WHEN %s = :operation%d THEN %s ELSE 0 END) AS %s',
                    $this->field(self::FIELD_OPERATION),
                    $index,
                    $this->field(self::FIELD_CALLS),
                    sprintf(self::RESULT_OPERATION_CALLS_FORMAT, $index),
                ))
                ->setParameter('operation' . $index, $operation);
        }
        $hoursByKey = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $result) {
            $key = ApiLogCredential::createKey(
                type: $this->createAuthMethod($result[self::RESULT_CREDENTIAL_TYPE]),
                id: (int) $result[self::RESULT_CREDENTIAL_ID],
            );
            $hoursByKey[$key][] = new ApiUsageConnectionHour(
                hour: $this->createDatetime($result[self::RESULT_HOUR]),
                calls: (int) $result[self::RESULT_CALLS],
                operationCalls: $this->createOperationCalls(result: $result, operations: $operations),
                limited: (int) $result[self::RESULT_LIMITED],
            );
        }

        /** @var Collection<string, Collection<int, ApiUsageConnectionHour>> $hoursByCredential */
        $hoursByCredential = new ArrayCollection(array_map(
            static fn (array $hours): Collection => new ArrayCollection($hours),
            $hoursByKey,
        ));

        return $hoursByCredential;
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, DateTimeImmutable>
     */
    public function findFirstHoursByCredentials(ApiLogChannel $channel, Collection $credentials): array
    {
        if ($credentials->isEmpty()) {
            return [];
        }
        $queryBuilder = $this->createChannelQueryBuilder($channel)
            ->select($this->field(self::FIELD_CREDENTIAL_TYPE) . ' AS ' . self::RESULT_CREDENTIAL_TYPE)
            ->addSelect($this->field(self::FIELD_CREDENTIAL_ID) . ' AS ' . self::RESULT_CREDENTIAL_ID)
            ->addSelect(sprintf('MIN(%s) AS %s', $this->field(self::FIELD_HOUR), self::RESULT_HOUR))
            ->groupBy($this->field(self::FIELD_CREDENTIAL_TYPE))
            ->addGroupBy($this->field(self::FIELD_CREDENTIAL_ID));
        $queryBuilder->andWhere($this->addCredentialsCondition(queryBuilder: $queryBuilder, credentials: $credentials));
        $firstHours = [];
        foreach ($queryBuilder->getQuery()->getArrayResult() as $result) {
            $key = ApiLogCredential::createKey(
                type: $this->createAuthMethod($result[self::RESULT_CREDENTIAL_TYPE]),
                id: (int) $result[self::RESULT_CREDENTIAL_ID],
            );
            $firstHours[$key] = $this->createDatetime($result[self::RESULT_HOUR]);
        }

        return $firstHours;
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, list<string|null>> countries by ApiLogCredential::getKey(), the most frequent first
     */
    public function findCountriesByCredentials(
        ApiLogChannel $channel,
        Collection $credentials,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
    ): array {
        return $this->findBreakdownValuesByCredentialIds(
            channel: $channel,
            credentialIdsByType: $this->groupCredentialIdsByType($credentials),
            from: $from,
            until: $until,
            field: ApiUsageBreakdown::FIELD_COUNTRIES,
        );
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, list<int|null>> ASNs by ApiLogCredential::getKey(), the most frequent first
     */
    public function findAsnsByCredentials(
        ApiLogChannel $channel,
        Collection $credentials,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
    ): array {
        $asns = $this->findBreakdownValuesByCredentialIds(
            channel: $channel,
            credentialIdsByType: $this->groupCredentialIdsByType($credentials),
            from: $from,
            until: $until,
            field: ApiUsageBreakdown::FIELD_ASNS,
        );

        return array_map(
            fn (array $values): array => array_map($this->readNullableInt(...), $values),
            $asns,
        );
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, list<string>> User-Agent families by ApiLogCredential::getKey(), the most frequent first
     */
    public function findUserAgentFamiliesByCredentials(
        ApiLogChannel $channel,
        Collection $credentials,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
    ): array {
        $userAgentFamilies = $this->findBreakdownValuesByCredentialIds(
            channel: $channel,
            credentialIdsByType: $this->groupCredentialIdsByType($credentials),
            from: $from,
            until: $until,
            field: ApiUsageBreakdown::FIELD_USER_AGENT_FAMILIES,
        );

        return array_map(
            static fn (array $values): array => array_map(strval(...), $values),
            $userAgentFamilies,
        );
    }

    /**
     * @return class-string<AbstractApiUsageHourly>
     */
    protected function getEntityClass(): string
    {
        return $this->entityClass;
    }

    /**
     * @param array<string, list<int>> $credentialIdsByType
     *
     * @return array<string, list<string|null>> values by ApiLogCredential::getKey(), the most frequent first
     */
    private function findBreakdownValuesByCredentialIds(
        ApiLogChannel $channel,
        array $credentialIdsByType,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        string $field,
    ): array {
        if (empty($credentialIdsByType)) {
            return [];
        }
        $metadata = $this->getClassMetadata();
        $column = static fn (string $field): string => 'h.' . $metadata->getColumnName($field);
        $params = [
            'channel' => $channel->value,
            'from' => $from,
            'until' => $until,
        ];
        $types = [
            'from' => Types::DATETIME_IMMUTABLE,
            'until' => Types::DATETIME_IMMUTABLE,
        ];
        $conditions = [];
        foreach (array_keys($credentialIdsByType) as $index => $credentialType) {
            $conditions[] = sprintf(
                '(%1$s = :type%2$d AND %3$s IN (:ids%2$d))',
                $column(self::FIELD_CREDENTIAL_TYPE),
                $index,
                $column(self::FIELD_CREDENTIAL_ID),
            );
            $params['type' . $index] = $credentialType;
            $params['ids' . $index] = $credentialIdsByType[$credentialType];
            $types['ids' . $index] = ArrayParameterType::INTEGER;
        }
        $sql = sprintf(
            "SELECT %1\$s AS %10\$s, %2\$s AS %11\$s, jt.%12\$s, SUM(jt.item_count) AS total
            FROM %3\$s h,
                JSON_TABLE(%4\$s, '$.%5\$s[*]' COLUMNS (
                    %12\$s %6\$s PATH '$.value',
                    item_count INT PATH '$.count'
                )) jt
            WHERE %7\$s = :channel AND %8\$s >= :from AND %8\$s < :until AND (%9\$s)
            GROUP BY %1\$s, %2\$s, jt.%12\$s
            ORDER BY total DESC, jt.%12\$s",
            $column(self::FIELD_CREDENTIAL_TYPE),
            $column(self::FIELD_CREDENTIAL_ID),
            $metadata->getTableName(),
            $column(self::FIELD_BREAKDOWN),
            $field,
            self::BREAKDOWN_ITEM_VALUE_TYPE,
            $column(self::FIELD_CHANNEL),
            $column(self::FIELD_HOUR),
            implode(' OR ', $conditions),
            self::NATIVE_CREDENTIAL_TYPE,
            self::NATIVE_CREDENTIAL_ID,
            self::NATIVE_ITEM_VALUE,
        );
        $values = [];
        foreach ($this->getEntityManager()->getConnection()->executeQuery(sql: $sql, params: $params, types: $types)->iterateAssociative() as $result) {
            $key = ApiLogCredential::createKey(
                type: McpAuthMethod::from((string) $result[self::NATIVE_CREDENTIAL_TYPE]),
                id: (int) $result[self::NATIVE_CREDENTIAL_ID],
            );
            $values[$key][] = $this->readNullableString($result[self::NATIVE_ITEM_VALUE]);
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function createInsertValues(AbstractApiUsageHourly $row): array
    {
        return [
            self::FIELD_HOUR => $row->getHour(),
            self::FIELD_CHANNEL => $row->getChannel()->value,
            self::FIELD_SUBJECT_TYPE => $row->getSubjectType()?->value,
            self::FIELD_SUBJECT_ID => $row->getSubjectId(),
            self::FIELD_CREDENTIAL_TYPE => $row->getCredentialType()?->value,
            self::FIELD_CREDENTIAL_ID => $row->getCredentialId(),
            self::FIELD_OPERATION => $row->getOperation(),
            self::FIELD_CREDENTIAL_NAME => $row->getCredentialName(),
            self::FIELD_CREDENTIAL_CLIENT_ID => $row->getCredentialClientId(),
            self::FIELD_CLIENT_NAME => $row->getClientName(),
            self::FIELD_CALLS => $row->getCalls(),
            self::FIELD_WRITES => $row->getWrites(),
            self::FIELD_CONFIRMATIONS => $row->getConfirmations(),
            self::FIELD_ERRORS => $row->getErrors(),
            self::FIELD_DENIED => $row->getDenied(),
            self::FIELD_LIMITED => $row->getLimited(),
            self::FIELD_AUTH_FAILURES => $row->getAuthFailures(),
            self::FIELD_UNKNOWN_TOKEN_FAILURES => $row->getUnknownTokenFailures(),
            self::FIELD_DISTINCT_IPS => $row->getDistinctIps(),
            self::FIELD_DURATION_MS_MAX => $row->getDurationMsMax(),
            self::FIELD_DURATION_MS_SUM => $row->getDurationMsSum(),
            self::FIELD_RESPONSE_BYTES_SUM => $row->getResponseBytesSum(),
            self::FIELD_BREAKDOWN => $row->getBreakdown(),
            self::FIELD_LAST_SEEN_AT => $row->getLastSeenAt(),
        ];
    }

    private function field(string $field): string
    {
        return self::ALIAS . '.' . $field;
    }

    private function createChannelQueryBuilder(ApiLogChannel $channel): QueryBuilder
    {
        return $this->createQueryBuilder(self::ALIAS)
            ->where($this->field(self::FIELD_CHANNEL) . ' = :channel')
            ->setParameter('channel', $channel->value);
    }

    private function createFilteredQueryBuilder(ApiUsageHourlyFilter $filter): QueryBuilder
    {
        $queryBuilder = $this->createChannelQueryBuilder($filter->channel)
            ->andWhere($this->field(self::FIELD_HOUR) . ' >= :from')
            ->andWhere($this->field(self::FIELD_HOUR) . ' < :until')
            ->setParameter(key: 'from', value: $filter->from, type: Types::DATETIME_IMMUTABLE)
            ->setParameter(key: 'until', value: $filter->until, type: Types::DATETIME_IMMUTABLE);
        if (is_int($filter->userId)) {
            $queryBuilder
                ->andWhere($this->field(self::FIELD_SUBJECT_TYPE) . ' = :filterSubjectType')
                ->andWhere($this->field(self::FIELD_SUBJECT_ID) . ' = :filterSubjectId')
                ->setParameter('filterSubjectType', ApiLogSubjectType::User->value)
                ->setParameter('filterSubjectId', $filter->userId);
        }
        if ($filter->credentialType instanceof McpAuthMethod) {
            $queryBuilder
                ->andWhere($this->field(self::FIELD_CREDENTIAL_TYPE) . ' = :filterCredentialType')
                ->setParameter('filterCredentialType', $filter->credentialType->value);
        }
        if (is_int($filter->credentialId)) {
            $queryBuilder
                ->andWhere($this->field(self::FIELD_CREDENTIAL_ID) . ' = :filterCredentialId')
                ->setParameter('filterCredentialId', $filter->credentialId);
        }
        if (is_string($filter->credentialName)) {
            $queryBuilder
                ->andWhere($this->field(self::FIELD_CREDENTIAL_NAME) . ' = :filterCredentialName')
                ->setParameter('filterCredentialName', $filter->credentialName);
        }

        return $queryBuilder;
    }

    private function createSeriesQueryBuilder(ApiUsageHourlyFilter $filter): QueryBuilder
    {
        return $this->createFilteredQueryBuilder($filter)
            ->select(sprintf('SUM(%s) AS %s', $this->field(self::FIELD_CALLS), self::RESULT_CALLS))
            ->andWhere($this->field(self::FIELD_CREDENTIAL_TYPE) . ' IS NOT NULL')
            ->andWhere($this->field(self::FIELD_CALLS) . ' > 0');
    }

    private function addSeriesKeySelect(QueryBuilder $queryBuilder, ApiUsageSeriesBy $seriesBy): void
    {
        $queryBuilder
            ->addSelect($this->field(self::FIELD_CREDENTIAL_TYPE) . ' AS ' . self::RESULT_CREDENTIAL_TYPE)
            ->addGroupBy($this->field(self::FIELD_CREDENTIAL_TYPE))
            ->addOrderBy(self::RESULT_CREDENTIAL_TYPE, Order::Ascending->value);
        if ($seriesBy->is(ApiUsageSeriesBy::Client)) {
            $queryBuilder
                ->addSelect($this->field(self::FIELD_CREDENTIAL_NAME) . ' AS ' . self::RESULT_CREDENTIAL_NAME)
                ->addGroupBy($this->field(self::FIELD_CREDENTIAL_NAME))
                ->addOrderBy(self::RESULT_CREDENTIAL_NAME, Order::Ascending->value);

            return;
        }
        $queryBuilder
            ->addSelect($this->field(self::FIELD_CREDENTIAL_ID) . ' AS ' . self::RESULT_CREDENTIAL_ID)
            ->addSelect(sprintf('MAX(%s) AS %s', $this->field(self::FIELD_CREDENTIAL_NAME), self::RESULT_CREDENTIAL_NAME))
            ->addGroupBy($this->field(self::FIELD_CREDENTIAL_ID))
            ->addOrderBy(self::RESULT_CREDENTIAL_ID, Order::Ascending->value);
    }

    private function addPointSelect(QueryBuilder $queryBuilder, ?ApiUsageDaySegment $daySegment): void
    {
        if (null === $daySegment) {
            $queryBuilder
                ->addSelect($this->field(self::FIELD_HOUR) . ' AS ' . self::RESULT_POINT)
                ->addGroupBy(self::RESULT_POINT);

            return;
        }
        $queryBuilder
            ->addSelect(sprintf(
                "DATE_DIFF(DATE_ADD(%s, :utcOffsetSeconds, 'second'), :dayEpoch) AS %s",
                $this->field(self::FIELD_HOUR),
                self::RESULT_POINT,
            ))
            ->andWhere($this->field(self::FIELD_HOUR) . ' >= :segmentFrom')
            ->andWhere($this->field(self::FIELD_HOUR) . ' < :segmentUntil')
            ->setParameter('utcOffsetSeconds', $daySegment->utcOffsetSeconds)
            ->setParameter('dayEpoch', self::DAY_EPOCH)
            ->setParameter(key: 'segmentFrom', value: $daySegment->from, type: Types::DATETIME_IMMUTABLE)
            ->setParameter(key: 'segmentUntil', value: $daySegment->until, type: Types::DATETIME_IMMUTABLE)
            ->addGroupBy(self::RESULT_POINT);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function createPoint(array $result, ?ApiUsageDaySegment $daySegment): ApiUsagePoint
    {
        $calls = (int) $result[self::RESULT_CALLS];
        if (null === $daySegment) {
            return new ApiUsagePoint(at: $this->createDatetime($result[self::RESULT_POINT]), calls: $calls);
        }
        $at = new DateTimeImmutable(self::DAY_EPOCH, new DateTimeZone(self::TIMEZONE_UTC))
            ->modify(sprintf('%+d days', (int) $result[self::RESULT_POINT]))
            ->modify(sprintf('%+d seconds', -$daySegment->utcOffsetSeconds));

        return new ApiUsagePoint(at: $at, calls: $calls);
    }

    /**
     * @param Collection<int, ApiUsageKeySeries> $keySeries
     *
     * @return string the condition, its parameters are set on the query builder
     */
    private function addSeriesKeysCondition(QueryBuilder $queryBuilder, ApiUsageSeriesBy $seriesBy, Collection $keySeries): string
    {
        $valuesByType = [];
        foreach ($keySeries as $series) {
            $valuesByType[$series->credentialType->value][] = $seriesBy->is(ApiUsageSeriesBy::Client)
                ? $series->credentialName
                : $series->credentialId;
        }
        $field = $seriesBy->is(ApiUsageSeriesBy::Client) ? self::FIELD_CREDENTIAL_NAME : self::FIELD_CREDENTIAL_ID;
        $conditions = [];
        foreach (array_keys($valuesByType) as $index => $credentialType) {
            $conditions[] = sprintf(
                '(%1$s = :keyType%2$d AND %3$s IN (:keyValues%2$d))',
                $this->field(self::FIELD_CREDENTIAL_TYPE),
                $index,
                $this->field($field),
            );
            $queryBuilder
                ->setParameter('keyType' . $index, $credentialType)
                ->setParameter('keyValues' . $index, $valuesByType[$credentialType]);
        }

        return implode(' OR ', $conditions);
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return string the condition, its parameters are set on the query builder
     */
    private function addCredentialsCondition(QueryBuilder $queryBuilder, Collection $credentials): string
    {
        $credentialIdsByType = $this->groupCredentialIdsByType($credentials);
        $conditions = [];
        foreach (array_keys($credentialIdsByType) as $index => $credentialType) {
            $conditions[] = sprintf(
                '(%1$s = :credentialType%2$d AND %3$s IN (:credentialIds%2$d))',
                $this->field(self::FIELD_CREDENTIAL_TYPE),
                $index,
                $this->field(self::FIELD_CREDENTIAL_ID),
            );
            $queryBuilder
                ->setParameter('credentialType' . $index, $credentialType)
                ->setParameter(key: 'credentialIds' . $index, value: $credentialIdsByType[$credentialType], type: ArrayParameterType::INTEGER);
        }

        return implode(' OR ', $conditions);
    }

    /**
     * @param Collection<int, ApiLogCredential> $credentials
     *
     * @return array<string, list<int>> ids by the value of the credential type
     */
    private function groupCredentialIdsByType(Collection $credentials): array
    {
        $idsByType = [];
        foreach ($credentials as $credential) {
            $idsByType[$credential->type->value][] = $credential->id;
        }

        return array_map(
            static fn (array $ids): array => array_unique($ids) |> array_values(...),
            $idsByType,
        );
    }

    private function createActiveConnectionsSelect(string $parameter, string $result): string
    {
        return sprintf(
            'COUNT(DISTINCT %s) AS %s',
            $this->createValueWhen(
                condition: sprintf('%s > 0 AND %s = :%s', $this->field(self::FIELD_CALLS), $this->field(self::FIELD_CREDENTIAL_TYPE), $parameter),
                value: $this->field(self::FIELD_CREDENTIAL_ID),
            ),
            $result,
        );
    }

    private function createLastUsedAtSelect(): string
    {
        return sprintf(
            'MAX(%s) AS %s',
            $this->createValueWhen(condition: $this->field(self::FIELD_CALLS) . ' > 0', value: $this->field(self::FIELD_LAST_SEEN_AT)),
            self::RESULT_LAST_USED_AT,
        );
    }

    /**
     * DQL before doctrine/orm 3.7 has no NULL literal; NULLIF of the value with itself gives NULL of its type.
     */
    private function createValueWhen(string $condition, string $value): string
    {
        return sprintf('CASE WHEN %1$s THEN %2$s ELSE NULLIF(%2$s, %2$s) END', $condition, $value);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLastUsedByFilter(ApiUsageHourlyFilter $filter): ?array
    {
        /** @var array<string, mixed>|null $lastHour */
        $lastHour = $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_HOUR) . ' AS ' . self::RESULT_HOUR)
            ->andWhere($this->field(self::FIELD_CALLS) . ' > 0')
            ->orderBy($this->field(self::FIELD_HOUR), Order::Descending->value)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if (null === $lastHour) {
            return null;
        }

        /** @var array<string, mixed>|null */
        return $this->createFilteredQueryBuilder($filter)
            ->select($this->field(self::FIELD_LAST_SEEN_AT) . ' AS ' . self::RESULT_LAST_SEEN_AT)
            ->addSelect($this->field(self::FIELD_CREDENTIAL_NAME) . ' AS ' . self::RESULT_CREDENTIAL_NAME)
            ->andWhere($this->field(self::FIELD_CALLS) . ' > 0')
            ->andWhere($this->field(self::FIELD_HOUR) . ' = :lastHour')
            ->setParameter(key: 'lastHour', value: $this->createDatetime($lastHour[self::RESULT_HOUR]), type: Types::DATETIME_IMMUTABLE)
            ->orderBy($this->field(self::FIELD_LAST_SEEN_AT), Order::Descending->value)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param array<string, mixed> $result
     * @param list<string> $operations
     *
     * @return array<string, int>
     */
    private function createOperationCalls(array $result, array $operations): array
    {
        $operationCalls = [];
        foreach ($operations as $index => $operation) {
            $calls = (int) $result[sprintf(self::RESULT_OPERATION_CALLS_FORMAT, $index)];
            if ($calls > 0) {
                $operationCalls[$operation] = $calls;
            }
        }

        return $operationCalls;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function createKeySeries(array $result): ApiUsageKeySeries
    {
        return new ApiUsageKeySeries(
            credentialType: $this->createAuthMethod($result[self::RESULT_CREDENTIAL_TYPE]),
            credentialId: $this->readNullableInt($result[self::RESULT_CREDENTIAL_ID] ?? null),
            credentialName: $this->readNullableString($result[self::RESULT_CREDENTIAL_NAME]),
            calls: (int) $result[self::RESULT_CALLS],
        );
    }

    private function createAuthMethod(mixed $value): McpAuthMethod
    {
        if ($value instanceof McpAuthMethod) {
            return $value;
        }

        return McpAuthMethod::from((string) $value);
    }

    private function createDatetime(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }
        if (is_string($value)) {
            return new DateTimeImmutable($value, new DateTimeZone(self::TIMEZONE_UTC));
        }

        throw new UnexpectedValueException(sprintf('Unsupported API usage date "%s".', get_debug_type($value)));
    }

    private function createNullableDatetime(mixed $value): ?DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        return $this->createDatetime($value);
    }

    private function readNullableString(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        return (string) $value;
    }

    private function readNullableInt(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }

        return (int) $value;
    }
}
