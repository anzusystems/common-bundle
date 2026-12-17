<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Finder;

use AnzuSystems\CommonBundle\ApiFilter\ApiParams;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailureIpGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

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
    private const string MISSING_TOKEN = 'missingToken';
    private const string DATETIME_FORMAT = 'Y-m-d\TH:i:s.vP';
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
     * @param array<string, array<string, string>> $filter
     * @param list<string> $expectedLabels
     */
    public function testCallsByFilter(array $filter, array $expectedLabels): void
    {
        $this->insertCalls();

        $list = $this->finder->findCalls(new ApiParams()->setFilter(self::resolveDatetimes($filter)));

        self::assertSame($this->resolveIds($expectedLabels), $this->collectIds($list->getData()));
        self::assertFalse($list->isHasNextPage());
    }

    /**
     * @return array<string, array{array<string, array<string, string>>, list<string>}>
     */
    public static function callFilterProvider(): array
    {
        return [
            'no filter' => [[], ['e', 'd', 'c', 'b', 'a']],
            'channel' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_CHANNEL => 'mcp']], ['e', 'd', 'c', 'b', 'a']],
            'user' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_USER_ID => (string) self::USER_ONE]], ['c', 'a']],
            'credential type' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_CREDENTIAL_TYPE => McpAuthMethod::OAuth->value]], ['c', 'b']],
            'credential id' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_CREDENTIAL_ID => '20']], ['c', 'b']],
            'credential name' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_CREDENTIAL_NAME => self::TOKEN_A]], ['a']],
            'operation' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_OPERATION => self::TOOL_B]], ['b']],
            'ip' => [[ApiParams::FILTER_EQ => [ApiLog::FIELD_IP => self::IP_ONE]], ['c', 'a']],
            'outcomes' => [[ApiParams::FILTER_IN => [ApiLog::FIELD_OUTCOME => 'ok,error']], ['e', 'b', 'a']],
            'events' => [[ApiParams::FILTER_IN => [ApiLog::FIELD_EVENT => ApiLogEvent::ToolCall->value]], ['b', 'a']],
            'context ids' => [[ApiParams::FILTER_IN => [ApiLog::FIELD_CONTEXT_ID => 'context-a,context-d']], ['d', 'a']],
            'from' => [[ApiParams::FILTER_GTE => [ApiLog::FIELD_DATETIME => '-35 minutes']], ['e', 'd', 'c']],
            'until' => [[ApiParams::FILTER_LTE => [ApiLog::FIELD_DATETIME => '-35 minutes']], ['b', 'a']],
            'from older than the retention' => [[ApiParams::FILTER_GTE => [ApiLog::FIELD_DATETIME => '-40 days']], ['e', 'd', 'c', 'b', 'a']],
        ];
    }

    public function testLimitAndNextPage(): void
    {
        $this->insertCalls();

        $list = $this->finder->findCalls(new ApiParams()->setLimit(2)->setOrder([ApiLog::FIELD_ID => 'desc']));

        self::assertSame($this->resolveIds(['e', 'd']), $this->collectIds($list->getData()));
        self::assertTrue($list->isHasNextPage());
    }

    /**
     * @dataProvider invalidParamsProvider
     */
    public function testInvalidParamsAreRefused(ApiParams $apiParams): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->finder->findCalls($apiParams);
    }

    /**
     * @return array<string, array{ApiParams}>
     */
    public static function invalidParamsProvider(): array
    {
        return [
            'unknown field' => [new ApiParams()->setFilter([ApiParams::FILTER_EQ => ['unknown' => '1']])],
            'variant not allowed' => [new ApiParams()->setFilter([ApiParams::FILTER_CONTAINS => [ApiLog::FIELD_OPERATION => 'tool']])],
            'order by datetime' => [new ApiParams()->setOrder([ApiLog::FIELD_DATETIME => 'desc'])],
            'invalid date' => [new ApiParams()->setFilter([ApiParams::FILTER_GTE => [ApiLog::FIELD_DATETIME => 'yesterday-ish']])],
            'invalid enum value' => [new ApiParams()->setFilter([ApiParams::FILTER_IN => [ApiLog::FIELD_OUTCOME => 'nonsense']])],
            'too many context ids' => [new ApiParams()->setFilter([ApiParams::FILTER_IN => [ApiLog::FIELD_CONTEXT_ID => implode(',', range(1, 51))]])],
            'limit 0' => [new ApiParams()->setLimit(0)],
            'limit 101' => [new ApiParams()->setLimit(101)],
        ];
    }

    public function testCallsOfAUserAreOnlyHisAndRefuseTheUserFilter(): void
    {
        $this->insertCalls();

        $list = $this->finder->findCallsByUser(new ApiParams(), self::USER_TWO);

        self::assertSame($this->resolveIds(['e', 'b']), $this->collectIds($list->getData()));
        $this->expectException(BadRequestHttpException::class);
        $this->finder->findCallsByUser(
            new ApiParams()->setFilter([ApiParams::FILTER_EQ => [ApiLog::FIELD_USER_ID => (string) self::USER_ONE]]),
            self::USER_TWO,
        );
    }

    public function testAuthFailuresAreGroupedByIp(): void
    {
        $now = new DateTimeImmutable();
        $this->insertApiLogs(
            $this->createAuthFailure(datetime: $now->modify('-30 minutes'), ip: self::IP_ONE, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8'),
            $this->createAuthFailure(datetime: $now->modify('-20 minutes'), ip: self::IP_ONE, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8'),
            $this->createAuthFailure(datetime: $now->modify('-10 minutes'), ip: self::IP_ONE, reason: self::REVOKED_TOKEN, userAgent: 'python/3'),
            $this->createAuthFailure(datetime: $now->modify('-9 minutes'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8'),
            $this->createAuthFailure(datetime: $now->modify('-8 minutes'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8'),
            $this->createAuthFailure(datetime: $now->modify('-1 minute'), ip: self::IP_TWO, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8'),
            $this->createAuthFailure(datetime: $now->modify('-2 minutes'), ip: self::IP_THREE, reason: self::REVOKED_TOKEN, userAgent: 'curl/8'),
            $this->createCall(datetime: $now->modify('-3 minutes'), ip: self::IP_THREE),
        );

        $groups = $this->finder->findAuthFailureIpGroups(new ApiParams())->getData();

        self::assertSame(
            [[self::IP_TWO, 3], [self::IP_ONE, 3], [self::IP_THREE, 1]],
            array_map(static fn (ApiLogAuthFailureIpGroup $group): array => [$group->ip, $group->count], $groups),
        );
        self::assertSame(
            [[self::UNKNOWN_TOKEN, 2], [self::REVOKED_TOKEN, 1]],
            self::toPairs($groups[1]->reasons),
        );
        self::assertSame([['curl/8', 2], ['python/3', 1]], self::toPairs($groups[1]->userAgents));

        $filtered = $this->finder->findAuthFailureIpGroups(
            new ApiParams()->setFilter([ApiParams::FILTER_IN => [ApiLog::FIELD_FAILURE_REASON => self::REVOKED_TOKEN]]),
        )->getData();
        self::assertSame(
            [[self::IP_THREE, 1], [self::IP_ONE, 1]],
            array_map(static fn (ApiLogAuthFailureIpGroup $group): array => [$group->ip, $group->count], $filtered),
        );
    }

    public function testAuthFailureUserAgentsOfAnIpAreCapped(): void
    {
        $now = new DateTimeImmutable();
        $apiLogs = [$this->createAuthFailure(datetime: $now->modify('-30 minutes'), ip: self::IP_ONE, reason: self::UNKNOWN_TOKEN, userAgent: 'agent-00')];
        foreach (range(0, ApiLogAuthFailureIpGroup::USER_AGENTS_MAX) as $index) {
            $apiLogs[] = $this->createAuthFailure(
                datetime: $now->modify(sprintf('-%d minutes', 29 - $index)),
                ip: self::IP_ONE,
                reason: self::UNKNOWN_TOKEN,
                userAgent: sprintf('agent-%02d', $index),
            );
        }
        $this->insertApiLogs(...$apiLogs);

        $group = $this->finder->findAuthFailureIpGroups(new ApiParams())->getData()[0];

        self::assertSame(ApiLogAuthFailureIpGroup::USER_AGENTS_MAX + 2, $group->count);
        self::assertSame([[self::UNKNOWN_TOKEN, ApiLogAuthFailureIpGroup::USER_AGENTS_MAX + 2]], self::toPairs($group->reasons));
        self::assertCount(ApiLogAuthFailureIpGroup::USER_AGENTS_MAX, $group->userAgents);
        self::assertSame(['agent-00', 2], self::toPairs($group->userAgents)[0]);
    }

    public function testHourlyGroupsCountTheRecordsOfEachKeyAndHour(): void
    {
        $hour = new DateTimeImmutable(new DateTimeImmutable('-2 hours', new DateTimeZone('UTC'))->format(self::HOUR_FORMAT), new DateTimeZone('UTC'));
        $connection = self::createConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 10, name: self::TOKEN_A);
        $at = static fn (int $minutes): DateTimeImmutable => $hour->modify(sprintf('+%d minutes', $minutes));
        $successfulWrite = $this->createCall(datetime: $at(1), ip: self::IP_ONE, userId: self::USER_HOURLY, connection: $connection, write: true, durationMs: 10, responseBytes: 100);
        $successfulWrite->country = 'SK';
        $read = $this->createCall(datetime: $at(2), ip: self::IP_TWO, userId: self::USER_HOURLY, connection: $connection, write: false, durationMs: 30, responseBytes: 50);
        $failedWrite = $this->createCall(datetime: $at(3), ip: null, userId: self::USER_HOURLY, connection: $connection, write: true, durationMs: 5, outcome: ApiLogOutcome::Error);
        $denied = $this->createCall(datetime: $at(4), ip: null, userId: self::USER_HOURLY, connection: $connection, outcome: ApiLogOutcome::Denied);
        $limited = $this->createCall(datetime: $at(5), ip: null, userId: self::USER_HOURLY, connection: $connection, outcome: ApiLogOutcome::Limited);
        $confirmation = $this->createApiLog(datetime: $at(6), event: ApiLogEvent::Confirmation, outcome: ApiLogOutcome::Confirmation, userId: self::USER_HOURLY, connection: $connection);
        $confirmation->operation = self::TOOL_A;
        $confirmation->write = true;
        $confirmation->durationMs = 99;
        $authFailures = [
            $this->createAuthFailure(datetime: $at(7), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8'),
            $this->createAuthFailure(datetime: $at(8), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: 'python/3'),
            $this->createAuthFailure(datetime: $at(9), ip: self::IP_THREE, reason: self::MISSING_TOKEN, userAgent: 'curl/8'),
        ];
        foreach ($authFailures as $authFailure) {
            $authFailure->country = 'CZ';
        }
        $ips = [];
        foreach (range(0, 11) as $index) {
            $ips[] = $this->createCall(datetime: $at(10 + $index), ip: sprintf('10.1.0.%d', $index), userId: self::USER_TWO);
        }
        $ips[] = $this->createCall(datetime: $at(30), ip: '10.1.0.0', userId: self::USER_TWO);
        $ips[] = $this->createCall(datetime: $at(31), ip: null, userId: self::USER_TWO);
        $lastMillisecond = $this->createCall(
            datetime: $hour->setTime(hour: (int) $hour->format('G'), minute: 59, second: 59, microsecond: 999_000),
            ip: null,
            userId: self::USER_BOUNDARY,
        );
        $nextHour = $this->createCall(datetime: $hour->modify('+1 hour'), ip: null, userId: self::USER_BOUNDARY);
        $this->insertApiLogs($successfulWrite, $read, $failedWrite, $denied, $limited, $confirmation, ...$authFailures, ...$ips, ...[$lastMillisecond, $nextHour]);

        $groups = $this->finder->findHourlyGroups(from: $hour, until: $hour->modify('+2 hours'));

        $toolGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_HOURLY);
        self::assertSame(5, $toolGroup->toolCalls);
        self::assertSame(1, $toolGroup->writes);
        self::assertSame(1, $toolGroup->confirmations);
        self::assertSame(1, $toolGroup->errors);
        self::assertSame(1, $toolGroup->denied);
        self::assertSame(1, $toolGroup->limited);
        self::assertSame(0, $toolGroup->authFailures);
        self::assertSame(45, $toolGroup->durationMsSum);
        self::assertSame(30, $toolGroup->durationMsMax);
        self::assertSame(150, $toolGroup->responseBytesSum);
        self::assertSame([[null, 5], ['SK', 1]], self::toPairs($toolGroup->countries));
        self::assertSame(2, $toolGroup->distinctIps);
        self::assertCount(ApiLogHourlyGroup::CONTEXT_IDS_MAX, $toolGroup->contextIds);
        self::assertSame(self::TOKEN_A, $toolGroup->credential?->name);

        $authFailureGroup = $this->findGroup(groups: $groups, hour: $hour, userId: null);
        self::assertSame(3, $authFailureGroup->authFailures);
        self::assertSame([[self::UNKNOWN_TOKEN, 2], [self::MISSING_TOKEN, 1]], self::toPairs($authFailureGroup->failureReasons));
        self::assertSame([['CZ', 3]], self::toPairs($authFailureGroup->countries));
        self::assertSame([['curl/8', 2], ['python/3', 1]], self::toPairs($authFailureGroup->userAgents));

        $ipGroup = $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_TWO);
        self::assertSame(12, $ipGroup->distinctIps);
        self::assertCount(ApiLogHourlyGroup::IPS_MAX, $ipGroup->ips);
        self::assertSame(['10.1.0.0', 2], self::toPairs($ipGroup->ips)[0]);

        self::assertSame(1, $this->findGroup(groups: $groups, hour: $hour, userId: self::USER_BOUNDARY)->toolCalls);
        self::assertSame(1, $this->findGroup(groups: $groups, hour: $hour->modify('+1 hour'), userId: self::USER_BOUNDARY)->toolCalls);
    }

    private function insertCalls(): void
    {
        $now = new DateTimeImmutable();
        $tokenA = self::createConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 10, name: self::TOKEN_A);
        $clientB = self::createConnection(authMethod: McpAuthMethod::OAuth, id: 20, name: self::CLIENT_B);
        $tokenC = self::createConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: 30, name: 'Token C');

        $a = $this->createCall(datetime: $now->modify('-50 minutes'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA, contextId: 'context-a');
        $b = $this->createCall(datetime: $now->modify('-40 minutes'), ip: self::IP_TWO, userId: self::USER_TWO, connection: $clientB, outcome: ApiLogOutcome::Error);
        $b->operation = self::TOOL_B;
        $c = $this->createApiLog(datetime: $now->modify('-30 minutes'), event: ApiLogEvent::AccessDenied, outcome: ApiLogOutcome::Denied, userId: self::USER_ONE, connection: $clientB);
        $c->ip = self::IP_ONE;
        $d = $this->createAuthFailure(datetime: $now->modify('-20 minutes'), ip: self::IP_THREE, reason: self::UNKNOWN_TOKEN, userAgent: 'curl/8', contextId: 'context-d');
        $e = $this->createApiLog(datetime: $now->modify('-10 minutes'), event: ApiLogEvent::Connection, userId: self::USER_TWO, connection: $tokenC);
        $e->operation = 'created';
        $old = $this->createCall(datetime: $now->modify('-32 days'), ip: self::IP_ONE, userId: self::USER_ONE, connection: $tokenA);
        $this->insertApiLogs($a, $b, $c, $d, $e, $old);
        $this->idsByLabel = ['a' => $a->id, 'b' => $b->id, 'c' => $c->id, 'd' => $d->id, 'e' => $e->id];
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
        ?string $contextId = null,
    ): ApiLog {
        $apiLog = $this->createApiLog(datetime: $datetime, event: ApiLogEvent::AuthFailure, outcome: ApiLogOutcome::Unauthenticated, contextId: $contextId);
        $apiLog->ip = $ip;
        $apiLog->failureReason = $reason;
        $apiLog->userAgent = $userAgent;

        return $apiLog;
    }

    private static function createConnection(McpAuthMethod $authMethod, int $id, string $name): McpConnection
    {
        return new McpConnection(authMethod: $authMethod, id: $id, clientId: null, clientName: $name);
    }

    /**
     * @param iterable<ApiLogHourlyGroup> $groups
     */
    private function findGroup(iterable $groups, DateTimeImmutable $hour, ?int $userId): ApiLogHourlyGroup
    {
        foreach ($groups as $group) {
            if ($group->hour->getTimestamp() === $hour->getTimestamp() && $group->userId === $userId) {
                return $group;
            }
        }
        self::fail(sprintf('No group of user "%s" in hour %s.', $userId, $hour->format(self::HOUR_FORMAT)));
    }

    /**
     * @param list<ApiLogValueCount> $valueCounts
     *
     * @return list<array{int|string|null, int}>
     */
    private static function toPairs(array $valueCounts): array
    {
        return array_map(static fn (ApiLogValueCount $valueCount): array => [$valueCount->value, $valueCount->count], $valueCounts);
    }

    /**
     * @param array<string, array<string, string>> $filter
     *
     * @return array<string, array<string, string>>
     */
    private static function resolveDatetimes(array $filter): array
    {
        foreach ([ApiParams::FILTER_GTE, ApiParams::FILTER_LTE] as $variant) {
            $modifier = $filter[$variant][ApiLog::FIELD_DATETIME] ?? null;
            if (is_string($modifier)) {
                $filter[$variant][ApiLog::FIELD_DATETIME] = new DateTimeImmutable($modifier)->format(self::DATETIME_FORMAT);
            }
        }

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
