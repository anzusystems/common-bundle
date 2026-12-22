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
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogMyCallFilter;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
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
    private const string IP_REPEATED = '10.1.0.0';
    private const string TOOL_A = 'tool_a';
    private const string TOOL_B = 'tool_b';
    private const string TOKEN_A = 'Token A';
    private const string CLIENT_B = 'Client B';
    private const string UNKNOWN_TOKEN = 'unknownToken';
    private const string REVOKED_TOKEN = 'revokedToken';
    private const string USER_AGENT_CURL = 'curl/8';
    private const string USER_AGENT_PYTHON = 'python/3';
    private const string USER_AGENT_REPEATED = 'agent-00';
    private const string COUNTRY_SK = 'SK';
    private const string COUNTRY_CZ = 'CZ';
    private const int ASN = 13_335;
    private const string CONTEXT_A = 'context-a';
    private const string CONTEXT_D = 'context-d';
    private const string TIMEZONE_UTC = 'UTC';
    private const string QUERY_DATETIME_FORMAT = 'Y-m-d\TH:i:s.u\Z';
    private const array QUERY_DATETIME_FIELDS = ['from', 'to'];
    private const string HOUR_FORMAT = 'Y-m-d H:00:00';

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
            'channel' => [['channel' => ApiLogChannel::Mcp->value], ['e', 'd', 'c', 'b', 'a']],
            'user' => [['userId' => (string) self::USER_ONE], ['c', 'a']],
            'credential type' => [['credentialType' => McpAuthMethod::OAuth->value], ['c', 'b']],
            'credential id' => [['credentialId' => '20'], ['c', 'b']],
            'credential name' => [['credentialName' => self::TOKEN_A], ['a']],
            'operation' => [['operation' => self::TOOL_B], ['b']],
            'ip' => [['ip' => self::IP_ONE], ['c', 'a']],
            'outcomes' => [['outcomes' => implode(',', [ApiLogOutcome::Ok->value, ApiLogOutcome::Error->value])], ['e', 'b', 'a']],
            'events' => [['events' => ApiLogEvent::ToolCall->value], ['b', 'a']],
            'context ids' => [['contextIds' => self::CONTEXT_A . ',' . self::CONTEXT_D], ['d', 'a']],
            'from' => [['from' => '-35 minutes'], ['e', 'd', 'c']],
            'to' => [['to' => '-35 minutes'], ['b', 'a']],
            'from and to' => [['from' => '-45 minutes', 'to' => '-25 minutes'], ['c', 'b']],
            'from older than the retention' => [['from' => '-40 days'], ['e', 'd', 'c', 'b', 'a']],
            'to in the future' => [['to' => '+1 hour'], ['f', 'e', 'd', 'c', 'b', 'a']],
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
        $authFailureFilter = new ApiLogAuthFailureFilter();
        $authFailureFilter->limit = ApiLogFinder::LIMIT_MIN - 1;

        return [
            'calls' => [static fn (ApiLogFinder $finder): mixed => $finder->findCalls($callFilter)],
            'calls of a user' => [static fn (ApiLogFinder $finder): mixed => $finder->findCallsByUser(filter: $myCallFilter, userId: self::USER_ONE)],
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
            fn (ApiLogEvent $event): ApiLog => $this->createApiLog(datetime: $now->modify('-10 minutes'), event: $event, userId: self::USER_ONE),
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
            'only events of others' => [['events' => ApiLogEvent::Connection->value . ',' . ApiLogEvent::AuthFailure->value], []],
            'only a connection' => [['events' => ApiLogEvent::Connection->value], []],
            'a connection and a tool call' => [['events' => ApiLogEvent::Connection->value . ',' . ApiLogEvent::ToolCall->value], [ApiLogEvent::ToolCall->value]],
            'an access denied' => [['events' => ApiLogEvent::AccessDenied->value], [ApiLogEvent::AccessDenied->value]],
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
            'requests without a token' => [['failureReasons' => ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON], [[self::IP_ONE, 1]]],
            'from' => [['from' => '-5 minutes'], [[self::IP_TWO, 1], [self::IP_THREE, 1]]],
            'to' => [['to' => '-15 minutes'], [[self::IP_ONE, 2]]],
        ];
    }

    public function testAuthFailureUserAgentsOfAnIpAreCapped(): void
    {
        $now = new DateTimeImmutable();
        $apiLogs = [$this->createAuthFailure(datetime: $now->modify('-30 minutes'), ip: self::IP_ONE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_REPEATED)];
        foreach (range(0, ApiLogAuthFailureIpGroup::USER_AGENTS_MAX) as $index) {
            $apiLogs[] = $this->createAuthFailure(
                datetime: $now->modify(sprintf('-%d minutes', 29 - $index)),
                ip: self::IP_ONE,
                reason: self::UNKNOWN_TOKEN,
                userAgent: sprintf('agent-%02d', $index),
            );
        }
        $this->insertApiLogs(...$apiLogs);

        $group = $this->finder->findAuthFailureIpGroups(new ApiLogAuthFailureFilter())->getData()[0];

        self::assertSame(ApiLogAuthFailureIpGroup::USER_AGENTS_MAX + 2, $group->count);
        self::assertSame([[self::UNKNOWN_TOKEN, ApiLogAuthFailureIpGroup::USER_AGENTS_MAX + 2]], $this->toPairs($group->reasons));
        self::assertCount(ApiLogAuthFailureIpGroup::USER_AGENTS_MAX, $group->userAgents);
        self::assertSame([self::USER_AGENT_REPEATED, 2], $this->toPairs($group->userAgents)[0]);
    }

    public function testHourlyGroupsCountTheRecordsOfEachKeyAndHour(): void
    {
        $hour = $this->createRecentHour();
        $connection = $this->createConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 10, name: self::TOKEN_A);
        $at = static fn (int $minutes): DateTimeImmutable => $hour->modify(sprintf('+%d minutes', $minutes));
        $successfulWrite = $this->createCall(datetime: $at(1), ip: self::IP_ONE, userId: self::USER_HOURLY, connection: $connection, write: true, durationMs: 10, responseBytes: 100);
        $successfulWrite->country = self::COUNTRY_SK;
        $read = $this->createCall(datetime: $at(2), ip: self::IP_TWO, userId: self::USER_HOURLY, connection: $connection, write: false, durationMs: 30, responseBytes: 50);
        $failedWrite = $this->createCall(datetime: $at(3), ip: null, userId: self::USER_HOURLY, connection: $connection, write: true, durationMs: 5, outcome: ApiLogOutcome::Error);
        $denied = $this->createCall(datetime: $at(4), ip: null, userId: self::USER_HOURLY, connection: $connection, outcome: ApiLogOutcome::Denied);
        $limited = $this->createCall(datetime: $at(5), ip: null, userId: self::USER_HOURLY, connection: $connection, outcome: ApiLogOutcome::Limited);
        $confirmation = $this->createApiLog(datetime: $at(6), event: ApiLogEvent::Confirmation, outcome: ApiLogOutcome::Confirmation, userId: self::USER_HOURLY, connection: $connection);
        $confirmation->operation = self::TOOL_A;
        $confirmation->write = true;
        $confirmation->durationMs = 99;
        $connectionCreated = $this->createApiLog(datetime: $at(0), event: ApiLogEvent::Connection, userId: self::USER_HOURLY, connection: $connection);
        $connectionCreated->operation = ApiLogConnectionOperation::Created->value;
        $connectionCreated->country = self::COUNTRY_CZ;
        $connectionCreated->asn = self::ASN;
        $connectionCreated->userAgent = self::USER_AGENT_CURL;
        $connectionCreated->ip = self::IP_THREE;
        $authFailures = [
            $this->createAuthFailure(datetime: $at(7), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $at(8), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_PYTHON),
            $this->createAuthFailure(datetime: $at(9), ip: self::IP_THREE, reason: ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON, userAgent: self::USER_AGENT_CURL),
        ];
        foreach ($authFailures as $authFailure) {
            $authFailure->country = self::COUNTRY_CZ;
        }
        $ips = [];
        foreach (range(0, 11) as $index) {
            $ips[] = $this->createCall(datetime: $at(10 + $index), ip: sprintf('10.1.0.%d', $index), userId: self::USER_TWO);
        }
        $ips[] = $this->createCall(datetime: $at(30), ip: self::IP_REPEATED, userId: self::USER_TWO);
        $ips[] = $this->createCall(datetime: $at(31), ip: null, userId: self::USER_TWO);
        $lastMillisecond = $this->createCall(
            datetime: $hour->setTime(hour: (int) $hour->format('G'), minute: 59, second: 59, microsecond: 999_000),
            ip: null,
            userId: self::USER_BOUNDARY,
        );
        $nextHour = $this->createCall(datetime: $hour->modify('+1 hour'), ip: null, userId: self::USER_BOUNDARY);
        $this->insertApiLogs($connectionCreated, $successfulWrite, $read, $failedWrite, $denied, $limited, $confirmation, $lastMillisecond, $nextHour, ...$authFailures, ...$ips);

        $groups = $this->finder->findHourlyGroups(from: $hour, until: $hour->modify('+2 hours'));

        $toolGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY, operation: self::TOOL_A);
        self::assertSame(5, $toolGroup->toolCalls);
        self::assertSame(1, $toolGroup->writes);
        self::assertSame(1, $toolGroup->confirmations);
        self::assertSame(1, $toolGroup->errors);
        self::assertSame(1, $toolGroup->denied);
        self::assertSame(1, $toolGroup->limited);
        self::assertSame(45, $toolGroup->durationMsSum);
        self::assertSame(30, $toolGroup->durationMsMax);
        self::assertSame(150, $toolGroup->responseBytesSum);
        self::assertSame([[null, 5], [self::COUNTRY_SK, 1]], $this->toPairs($toolGroup->countries));
        self::assertSame(2, $toolGroup->distinctIps);
        self::assertSame(
            [$confirmation->contextId, $limited->contextId, $denied->contextId, $failedWrite->contextId, $read->contextId],
            $toolGroup->contextIds,
        );
        self::assertSame(self::TOKEN_A, $toolGroup->credential?->name);

        $connectionGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY, operation: ApiLogConnectionOperation::Created->value);
        self::assertSame(0, $connectionGroup->distinctIps);
        self::assertSame([[], [], [], []], [$connectionGroup->countries, $connectionGroup->asns, $connectionGroup->userAgents, $connectionGroup->ips]);

        $authFailureGroup = $this->findGroup(groups: $groups, hour: $hour, userId: null, operation: null);
        self::assertSame([[self::UNKNOWN_TOKEN, 2], [ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON, 1]], $this->toPairs($authFailureGroup->failureReasons));
        self::assertSame([[], []], [$authFailureGroup->countries, $authFailureGroup->userAgents]);
        self::assertSame([[self::IP_THREE, 3]], $this->toPairs($authFailureGroup->ips));

        $ipGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_TWO, operation: self::TOOL_A);
        self::assertSame(12, $ipGroup->distinctIps);
        self::assertCount(ApiLogHourlyGroup::IPS_MAX, $ipGroup->ips);
        self::assertSame([self::IP_REPEATED, 2], $this->toPairs($ipGroup->ips)[0]);

        self::assertSame(1, $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_BOUNDARY, operation: self::TOOL_A)->toolCalls);
        self::assertSame(1, $this->findGroup(groups: $groups, hour: $hour->modify('+1 hour'), userId: self::USER_BOUNDARY, operation: self::TOOL_A)->toolCalls);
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
        $this->insertApiLogs($call, $rejected, $revoked);

        $groups = $this->finder->findHourlyGroups(from: $hour, until: $hour->modify('+1 hour'));

        $callGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY, operation: self::TOOL_A);
        self::assertSame([[self::COUNTRY_SK, 1]], $this->toPairs($callGroup->countries));
        self::assertSame([[self::ASN, 1]], $this->toPairs($callGroup->asns));
        self::assertSame([[self::USER_AGENT_CURL, 1]], $this->toPairs($callGroup->userAgents));
        self::assertSame([[self::IP_ONE, 1]], $this->toPairs($callGroup->ips));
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
            $this->createAuthFailure(datetime: $now->modify('-10 minutes'), ip: self::IP_ONE, reason: self::REVOKED_TOKEN, userAgent: self::USER_AGENT_PYTHON),
            $this->createAuthFailure(datetime: $now->modify('-9 minutes'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-8 minutes'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-7 minutes'), ip: self::IP_ONE, reason: ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON, userAgent: self::USER_AGENT_PYTHON),
            $this->createAuthFailure(datetime: $now->modify('-1 minute'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL),
            $this->createAuthFailure(datetime: $now->modify('-2 minutes'), ip: self::IP_THREE, reason: self::REVOKED_TOKEN, userAgent: self::USER_AGENT_CURL),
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

        $a = $this->createCall(datetime: $now->modify('-50 minutes'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA, contextId: self::CONTEXT_A);
        $b = $this->createCall(datetime: $now->modify('-40 minutes'), ip: self::IP_TWO, userId: self::USER_TWO, connection: $clientB, outcome: ApiLogOutcome::Error);
        $b->operation = self::TOOL_B;
        $c = $this->createApiLog(datetime: $now->modify('-30 minutes'), event: ApiLogEvent::AccessDenied, outcome: ApiLogOutcome::Denied, userId: self::USER_ONE, connection: $clientB);
        $c->ip = self::IP_ONE;
        $d = $this->createAuthFailure(datetime: $now->modify('-20 minutes'), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: self::USER_AGENT_CURL, contextId: self::CONTEXT_D);
        $e = $this->createApiLog(datetime: $now->modify('-10 minutes'), event: ApiLogEvent::Connection, userId: self::USER_TWO, connection: $tokenC);
        $e->operation = ApiLogConnectionOperation::Created->value;
        $f = $this->createCall(datetime: $now->modify('+30 minutes'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA);
        $old = $this->createCall(datetime: $now->modify('-32 days'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA);
        $this->insertApiLogs($a, $b, $c, $d, $e, $f, $old);
        $this->idsByLabel = ['a' => $a->id, 'b' => $b->id, 'c' => $c->id, 'd' => $d->id, 'e' => $e->id, 'f' => $f->id];
    }

    private function createCall(
        DateTimeImmutable $datetime,
        ?string $ip,
        ?int $userId = null,
        ?McpConnection $connection = null,
        bool $write = false,
        ?int $durationMs = null,
        ?int $responseBytes = null,
        ApiLogOutcome $outcome = ApiLogOutcome::Ok,
        ?string $contextId = null,
    ): ApiLog {
        $apiLog = $this->createApiLog(datetime: $datetime, outcome: $outcome, userId: $userId, connection: $connection, contextId: $contextId);
        $apiLog->operation = self::TOOL_A;
        $apiLog->ip = $ip;
        $apiLog->write = $write;
        $apiLog->durationMs = $durationMs;
        $apiLog->responseBytes = $responseBytes;

        return $apiLog;
    }

    private function createAuthFailure(
        DateTimeImmutable $datetime,
        string $ip,
        string $reason,
        string $userAgent,
        ?int $userId = null,
        ?McpConnection $connection = null,
        ?string $contextId = null,
    ): ApiLog {
        $apiLog = $this->createApiLog(
            datetime: $datetime,
            event: ApiLogEvent::AuthFailure,
            outcome: ApiLogOutcome::Unauthenticated,
            userId: $userId,
            connection: $connection,
            contextId: $contextId,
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
