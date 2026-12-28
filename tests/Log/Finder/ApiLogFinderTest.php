<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Finder;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Exception\ValidationException;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailureIpGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Log\Model\Filter\AbstractApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogMyCallFilter;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogConnectionOperation;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use AnzuSystems\SerializerBundle\Serializer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

final class ApiLogFinderTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const int USER_ONE = 1;
    private const int USER_TWO = 2;
    private const int USER_HOURLY = 3;
    private const int USER_BOUNDARY = 4;
    private const string IP_ONE = '10.0.0.1';
    private const string IP_TWO = '10.0.0.2';
    private const string IP_THREE = '10.0.0.3';
    private const string TOOL_A = 'tool_a';
    private const string TOOL_B = 'tool_b';
    private const string TOKEN_A = 'Token A';
    private const string CLIENT_B = 'Client B';
    private const string UNKNOWN_TOKEN = 'unknownToken';
    private const string REVOKED_TOKEN = 'revokedToken';
    private const string USER_AGENT_CURL = 'curl/8';
    private const string USER_AGENT_PYTHON = 'python/3';
    private const string COUNTRY_SK = 'SK';
    private const string COUNTRY_CZ = 'CZ';
    private const int ASN = 13_335;
    private const string PARAM_EVENTS = 'events';
    private const string TIMEZONE_UTC = 'UTC';
    private const string QUERY_DATETIME_FORMAT = 'Y-m-d\TH:i:s.u\Z';
    private const array QUERY_DATETIME_FIELDS = ['from', 'to'];
    private const string HOUR_FORMAT = 'Y-m-d H:00:00';
    private const string TEN_MINUTES_AGO = '-10 minutes';

    private ApiLogFinder $finder;

    /**
     * @var array<string, string>
     */
    private array $idsByLabel = [];

    protected function setUp(): void
    {
        $this->finder = self::getContainer()->get(ApiLogFinder::class);
        $this->clearApiLogs();
        $this->idsByLabel = [];
    }

    /**
     * @dataProvider callFilterProvider
     *
     * @param array<string, string> $query
     * @param list<string> $expectedLabels
     */
    public function testCallsByFilter(array $query, array $expectedLabels): void
    {
        $this->insertCalls();

        $list = $this->finder->findCalls($this->createFilter(query: $query, filterClass: ApiLogCallFilter::class));

        self::assertSame($this->resolveIds($expectedLabels), $this->collectIds($list->getData()));
        self::assertFalse($list->isHasNextPage());
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function callFilterProvider(): array
    {
        return [
            'no filter' => [[], ['e', 'd', 'c', 'b', 'a']],
            'outcomes' => [['outcomes' => implode(',', [ApiLogOutcome::Ok->value, ApiLogOutcome::Error->value])], ['e', 'b', 'a']],
            'from and to' => [['from' => '-45 minutes', 'to' => '-25 minutes'], ['c', 'b']],
        ];
    }

    public function testLimitOffsetAndNextPage(): void
    {
        $this->insertCalls();
        $filter = new ApiLogCallFilter();
        $filter->limit = 2;

        $firstPage = $this->finder->findCalls($filter);
        $filter->offset = 2;
        $secondPage = $this->finder->findCalls($filter);
        $filter->offset = 4;
        $lastPage = $this->finder->findCalls($filter);

        self::assertSame($this->resolveIds(['e', 'd']), $this->collectIds($firstPage->getData()));
        self::assertTrue($firstPage->isHasNextPage());
        self::assertSame($this->resolveIds(['c', 'b']), $this->collectIds($secondPage->getData()));
        self::assertTrue($secondPage->isHasNextPage());
        self::assertSame($this->resolveIds(['a']), $this->collectIds($lastPage->getData()));
        self::assertFalse($lastPage->isHasNextPage());
    }

    /**
     * @dataProvider invalidFilterProvider
     *
     * @param Closure(ApiLogFinder): mixed $find
     */
    public function testInvalidFilterIsRejected(Closure $find): void
    {
        $this->expectException(ValidationException::class);

        $find($this->finder);
    }

    /**
     * @return array<string, array{Closure(ApiLogFinder): mixed}>
     */
    public static function invalidFilterProvider(): array
    {
        $callFilter = new ApiLogCallFilter();
        $callFilter->limit = ApiLogFinder::LIMIT_MAX + 1;
        $myCallFilter = new ApiLogMyCallFilter();
        $myCallFilter->offset = -1;
        $contextFilter = new ApiLogCallFilter();
        $contextFilter->contextIds = array_map(strval(...), range(1, AbstractApiLogCallFilter::CONTEXT_IDS_MAX + 1));
        $authFailureFilter = new ApiLogAuthFailureFilter();
        $authFailureFilter->limit = ApiLogFinder::LIMIT_MIN - 1;

        return [
            'calls' => [static fn (ApiLogFinder $finder): mixed => $finder->findCalls($callFilter)],
            'calls of a user' => [static fn (ApiLogFinder $finder): mixed => $finder->findCallsByUser(filter: $myCallFilter, userId: self::USER_ONE)],
            'too many context ids' => [static fn (ApiLogFinder $finder): mixed => $finder->findCalls($contextFilter)],
            'rejected authentications' => [static fn (ApiLogFinder $finder): mixed => $finder->findAuthFailureIpGroups($authFailureFilter)],
        ];
    }

    public function testCallsOfAUserAreOnlyHis(): void
    {
        $this->insertCalls();

        $all = $this->finder->findCallsByUser(new ApiLogMyCallFilter(), self::USER_TWO);
        $withUserInQuery = $this->finder->findCallsByUser(
            $this->createFilter(query: ['userId' => (string) self::USER_ONE], filterClass: ApiLogMyCallFilter::class),
            self::USER_TWO,
        );
        $byOperation = $this->finder->findCallsByUser(
            $this->createFilter(query: ['operation' => self::TOOL_A], filterClass: ApiLogMyCallFilter::class),
            self::USER_TWO,
        );

        self::assertSame($this->resolveIds(['b']), $this->collectIds($all->getData()));
        self::assertSame($this->resolveIds(['b']), $this->collectIds($withUserInQuery->getData()));
        self::assertSame([], $this->collectIds($byOperation->getData()));
    }

    /**
     * @dataProvider userEventsProvider
     *
     * @param array<string, string> $query
     * @param list<string> $expectedEvents
     */
    public function testCallsOfAUserHoldOnlyTheEventsOfThatUser(array $query, array $expectedEvents): void
    {
        $now = new DateTimeImmutable();
        $this->insertApiLogs(...array_map(
            fn (ApiLogEvent $event): ApiLog => $this->createApiLog(datetime: $now->modify(self::TEN_MINUTES_AGO), event: $event, userId: self::USER_ONE),
            ApiLogEvent::cases(),
        ));

        $list = $this->finder->findCallsByUser($this->createFilter(query: $query, filterClass: ApiLogMyCallFilter::class), self::USER_ONE);

        self::assertEqualsCanonicalizing(
            $expectedEvents,
            array_map(static fn (ApiLog $apiLog): string => $apiLog->event->value, $list->getData()),
        );
        self::assertFalse($list->isHasNextPage());
    }

    /**
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function userEventsProvider(): array
    {
        return [
            'no events' => [[], [ApiLogEvent::ToolCall->value, ApiLogEvent::Confirmation->value, ApiLogEvent::RateLimited->value, ApiLogEvent::AccessDenied->value]],
            'only events of others' => [[self::PARAM_EVENTS => ApiLogEvent::Connection->value . ',' . ApiLogEvent::AuthFailure->value], []],
            'a connection and a tool call' => [[self::PARAM_EVENTS => ApiLogEvent::Connection->value . ',' . ApiLogEvent::ToolCall->value], [ApiLogEvent::ToolCall->value]],
        ];
    }

    public function testAuthFailuresAreGroupedByIp(): void
    {
        $this->insertAuthFailures();

        $group = $this->finder->findAuthFailureIpGroups(new ApiLogAuthFailureFilter())->getData()[1];

        self::assertSame(self::IP_ONE, $group->ip);
        self::assertSame([[self::UNKNOWN_TOKEN, 2], [self::REVOKED_TOKEN, 1]], $this->toPairs($group->reasons));
        self::assertSame([[self::USER_AGENT_CURL, 2], [self::USER_AGENT_PYTHON, 1]], $this->toPairs($group->userAgents));
    }

    /**
     * @dataProvider authFailureFilterProvider
     *
     * @param array<string, string> $query
     * @param list<array{string, int}> $expectedIpCounts
     */
    public function testAuthFailuresByFilter(array $query, array $expectedIpCounts): void
    {
        $this->insertAuthFailures();

        $groups = $this->finder->findAuthFailureIpGroups($this->createFilter(query: $query, filterClass: ApiLogAuthFailureFilter::class))->getData();

        self::assertSame(
            $expectedIpCounts,
            array_map(static fn (ApiLogAuthFailureIpGroup $group): array => [$group->ip, $group->count], $groups),
        );
    }

    /**
     * @return array<string, array{array<string, string>, list<array{string, int}>}>
     */
    public static function authFailureFilterProvider(): array
    {
        return [
            'no filter' => [[], [[self::IP_TWO, 3], [self::IP_ONE, 3], [self::IP_THREE, 1]]],
            'failure reasons' => [['failureReasons' => self::REVOKED_TOKEN], [[self::IP_THREE, 1], [self::IP_ONE, 1]]],
            'user' => [['userId' => (string) self::USER_ONE], [[self::IP_ONE, 1]]],
        ];
    }

    public function testRejectedTokensAddOnlyTheirIpsToTheOriginOfTheConnection(): void
    {
        $hour = $this->createRecentHour();
        $connection = $this->createConnection(authMethod: McpAuthMethod::OAuth, id: 20, name: self::CLIENT_B);
        $call = $this->createCall(datetime: $hour->modify('+1 minute'), ip: self::IP_ONE, userId: self::USER_HOURLY, connection: $connection);
        $call->country = self::COUNTRY_SK;
        $call->asn = self::ASN;
        $call->userAgent = self::USER_AGENT_CURL;
        $revoked = $this->createAuthFailure(
            datetime: $hour->modify('+3 minutes'),
            ip: self::IP_THREE,
            reason: self::REVOKED_TOKEN,
            userAgent: self::USER_AGENT_PYTHON,
            userId: self::USER_HOURLY,
            connection: $connection,
        );
        $rejected = $this->createAuthFailure(
            datetime: $hour->modify('+2 minutes'),
            ip: self::IP_TWO,
            reason: ApiUsageHourlyFactory::INVALID_SECRET_FAILURE_REASON,
            userAgent: self::USER_AGENT_PYTHON,
            userId: self::USER_HOURLY,
            connection: $connection,
        );
        $rejected->country = self::COUNTRY_CZ;
        $rejected->asn = 64_500;
        $created = $this->createApiLog(datetime: $hour, event: ApiLogEvent::Connection, userId: self::USER_HOURLY, connection: $connection);
        $created->operation = ApiLogConnectionOperation::Created->value;
        $created->country = self::COUNTRY_CZ;
        $created->asn = 64_501;
        $created->userAgent = self::USER_AGENT_PYTHON;
        $created->ip = self::IP_THREE;
        $this->insertApiLogs($created, $call, $rejected, $revoked);

        $groups = $this->finder->findHourlyGroups(from: $hour, until: $hour->modify('+1 hour'));

        $callGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY, operation: self::TOOL_A);
        self::assertSame([[self::COUNTRY_SK, 1]], $this->toPairs($callGroup->countries));
        self::assertSame([[self::ASN, 1]], $this->toPairs($callGroup->asns));
        self::assertSame([[self::USER_AGENT_CURL, 1]], $this->toPairs($callGroup->userAgents));
        self::assertSame([[self::IP_ONE, 1]], $this->toPairs($callGroup->ips));
        self::assertSame([$call->contextId], $callGroup->contextIds);
        self::assertSame([], $callGroup->invalidSecretIps);

        $rejectedGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY, operation: null);
        self::assertSame($connection->getKey(), $callGroup->credential?->getKey());
        self::assertSame($connection->getKey(), $rejectedGroup->credential?->getKey());
        self::assertSame(
            [[ApiUsageHourlyFactory::INVALID_SECRET_FAILURE_REASON, 1], [self::REVOKED_TOKEN, 1]],
            $this->toPairs($rejectedGroup->failureReasons),
        );
        self::assertSame([[], [], []], [$rejectedGroup->countries, $rejectedGroup->asns, $rejectedGroup->userAgents]);
        self::assertSame([[self::IP_TWO, 1], [self::IP_THREE, 1]], $this->toPairs($rejectedGroup->ips));
        self::assertSame([[self::IP_TWO, 1]], $this->toPairs($rejectedGroup->invalidSecretIps));

        $createdGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY, operation: ApiLogConnectionOperation::Created->value);
        self::assertSame([[], [], [], []], [$createdGroup->countries, $createdGroup->asns, $createdGroup->userAgents, $createdGroup->ips]);
    }

    public function testRecordWithAnIdOlderThanItsDatetimeIsInTheHourOfTheDatetime(): void
    {
        $hour = $this->createRecentHour();
        $this->insertApiLogs($this->createApiLog(
            datetime: $hour->modify('+1 millisecond'),
            userId: self::USER_BOUNDARY,
            idDatetime: $hour->modify('-1 second'),
        ));

        $previousHourGroups = $this->finder->findHourlyGroups(from: $hour->modify('-1 hour'), until: $hour);
        $hourGroups = $this->finder->findHourlyGroups(from: $hour, until: $hour->modify('+1 hour'));

        self::assertCount(0, $previousHourGroups);
        self::assertSame(1, $this->findGroup(groups: $hourGroups, hour: $hour, userId: self::USER_BOUNDARY, operation: null)->toolCalls);
    }

    private function createRecentHour(): DateTimeImmutable
    {
        $timezone = new DateTimeZone(self::TIMEZONE_UTC);

        return new DateTimeImmutable(new DateTimeImmutable('-2 hours', $timezone)->format(self::HOUR_FORMAT), $timezone);
    }

    private function insertAuthFailures(): void
    {
        $now = new DateTimeImmutable();
        $this->insertApiLogs(
            $this->createAuthFailure(datetime: $now->modify('-30 minutes'), ip: self::IP_ONE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-20 minutes'), ip: self::IP_ONE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify(self::TEN_MINUTES_AGO), ip: self::IP_ONE, reason: self::REVOKED_TOKEN, userAgent: self::USER_AGENT_PYTHON, userId: self::USER_ONE),
            $this->createAuthFailure(datetime: $now->modify('-9 minutes'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-8 minutes'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-7 minutes'), ip: self::IP_ONE, reason: ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON, userAgent: self::USER_AGENT_PYTHON),
            $this->createAuthFailure(datetime: $now->modify('-1 minute'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-2 minutes'), ip: self::IP_THREE, reason: self::REVOKED_TOKEN, userAgent: self::USER_AGENT_CURL, userId: self::USER_TWO),
            $this->createCall(datetime: $now->modify('-3 minutes'), ip: self::IP_THREE),
            $this->createAuthFailure(datetime: $now->modify('-32 days'), ip: self::IP_THREE, reason: self::REVOKED_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('+30 minutes'), ip: self::IP_THREE, reason: self::REVOKED_TOKEN, userAgent: self::USER_AGENT_CURL),
        );
    }

    private function insertCalls(): void
    {
        $now = new DateTimeImmutable();
        $tokenA = $this->createConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 10, name: self::TOKEN_A);
        $clientB = $this->createConnection(authMethod: McpAuthMethod::OAuth, id: 20, name: self::CLIENT_B);
        $tokenC = $this->createConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 30, name: 'Token C');

        $a = $this->createCall(datetime: $now->modify('-50 minutes'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA);
        $b = $this->createCall(datetime: $now->modify('-40 minutes'), ip: self::IP_TWO, userId: self::USER_TWO, connection: $clientB, outcome: ApiLogOutcome::Error);
        $b->operation = self::TOOL_B;
        $c = $this->createApiLog(datetime: $now->modify('-30 minutes'), event: ApiLogEvent::AccessDenied, outcome: ApiLogOutcome::Denied, userId: self::USER_ONE, connection: $clientB);
        $c->ip = self::IP_ONE;
        $d = $this->createAuthFailure(datetime: $now->modify('-20 minutes'), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL);
        $e = $this->createApiLog(datetime: $now->modify(self::TEN_MINUTES_AGO), event: ApiLogEvent::Connection, userId: self::USER_TWO, connection: $tokenC);
        $e->operation = ApiLogConnectionOperation::Created->value;
        $f = $this->createCall(datetime: $now->modify('+30 minutes'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA);
        $old = $this->createCall(datetime: $now->modify('-32 days'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA);
        $this->insertApiLogs($a, $b, $c, $d, $e, $f, $old);
        $this->idsByLabel = ['a' => $a->id, 'b' => $b->id, 'c' => $c->id, 'd' => $d->id, 'e' => $e->id];
    }

    private function createCall(
        DateTimeImmutable $datetime,
        ?string $ip,
        ?int $userId = null,
        ?McpConnection $connection = null,
        ApiLogOutcome $outcome = ApiLogOutcome::Ok,
    ): ApiLog {
        $apiLog = $this->createApiLog(datetime: $datetime, outcome: $outcome, userId: $userId, connection: $connection);
        $apiLog->operation = self::TOOL_A;
        $apiLog->ip = $ip;

        return $apiLog;
    }

    private function createAuthFailure(
        DateTimeImmutable $datetime,
        string $ip,
        string $reason,
        string $userAgent,
        ?int $userId = null,
        ?McpConnection $connection = null,
    ): ApiLog {
        $apiLog = $this->createApiLog(
            datetime: $datetime,
            event: ApiLogEvent::AuthFailure,
            outcome: ApiLogOutcome::Unauthenticated,
            userId: $userId,
            connection: $connection,
        );
        $apiLog->ip = $ip;
        $apiLog->failureReason = $reason;
        $apiLog->userAgent = $userAgent;

        return $apiLog;
    }

    private function createConnection(McpAuthMethod $authMethod, int $id, string $name): McpConnection
    {
        return new McpConnection(authMethod: $authMethod, id: $id, clientId: null, clientName: $name);
    }

    /**
     * @param iterable<ApiLogHourlyGroup> $groups
     */
    private function findGroup(iterable $groups, DateTimeImmutable $hour, ?int $userId, ?string $operation): ApiLogHourlyGroup
    {
        foreach ($groups as $group) {
            if ($group->hour->getTimestamp() === $hour->getTimestamp() && $group->userId === $userId && $group->operation === $operation) {
                return $group;
            }
        }
        self::fail(sprintf('No group of user "%s" and operation "%s" in hour %s.', $userId, $operation, $hour->format(self::HOUR_FORMAT)));
    }

    /**
     * @param list<ApiLogValueCount> $valueCounts
     *
     * @return list<array{int|string|null, int}>
     */
    private function toPairs(array $valueCounts): array
    {
        return array_map(static fn (ApiLogValueCount $valueCount): array => [$valueCount->value, $valueCount->count], $valueCounts);
    }

    /**
     * @template T of object
     *
     * @param array<string, string> $query
     * @param class-string<T> $filterClass
     *
     * @return T
     */
    private function createFilter(array $query, string $filterClass): object
    {
        foreach (self::QUERY_DATETIME_FIELDS as $field) {
            if (isset($query[$field])) {
                $query[$field] = new DateTimeImmutable($query[$field], new DateTimeZone(self::TIMEZONE_UTC))->format(self::QUERY_DATETIME_FORMAT);
            }
        }
        $filter = self::getContainer()->get(Serializer::class)->fromArray($query, $filterClass);
        self::assertInstanceOf($filterClass, $filter);

        return $filter;
    }

    /**
     * @param list<string> $labels
     *
     * @return list<string>
     */
    private function resolveIds(array $labels): array
    {
        return array_map(fn (string $label): string => $this->idsByLabel[$label], $labels);
    }

    /**
     * @param iterable<ApiLog> $apiLogs
     *
     * @return list<string>
     */
    private function collectIds(iterable $apiLogs): array
    {
        $ids = [];
        foreach ($apiLogs as $apiLog) {
            $ids[] = $apiLog->id;
        }

        return $ids;
    }
}
