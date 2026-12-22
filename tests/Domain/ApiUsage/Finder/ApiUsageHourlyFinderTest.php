<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Domain\ApiUsage\Finder;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Finder\ApiUsageHourlyFinder;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageBreakdown;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageConnectionHour;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageKeySeries;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageValueCount;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageClientStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageConnectionStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageToolStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsageUserStats;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Enum\ApiUsageSeriesBy;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageDaySegment;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageHourlyFilter;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Entity\ApiUsageHourly;
use AnzuSystems\SerializerBundle\Serializer;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;

final class ApiUsageHourlyFinderTest extends AnzuKernelTestCase
{
    private const string DAY = '2026-11-10';
    private const string TIMEZONE_UTC = 'UTC';
    private const string DATETIME_FORMAT = 'Y-m-d H:i';
    private const string TOOL_A = 'tool_a';
    private const string TOOL_B = 'tool_b';
    private const string TOKEN_A = 'Token A';
    private const string CLIENT_B = 'Client B';
    private const string COUNTRY_SK = 'SK';
    private const string COUNTRY_CZ = 'CZ';
    private const string USER_AGENT_FAMILY_CLAUDE_CODE = 'claude-code';
    private const string USER_AGENT_FAMILY_CURL = 'curl';
    private const int USER_ONE = 1;
    private const int USER_TWO = 2;
    private const int USER_THREE = 3;

    private EntityManagerInterface $entityManager;
    private ApiUsageHourlyFinder $finder;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->createQueryBuilder()
            ->delete(ApiUsageHourly::class, 'row')
            ->getQuery()
            ->execute();
        $this->finder = self::getContainer()->get(ApiUsageHourlyFinder::class . '.test');
    }

    /**
     * @dataProvider totalsDataProvider
     *
     * @param array{userId?: int, credentialType?: McpAuthMethod, credentialId?: int, credentialName?: string} $filterValues
     * @param list<int|string|null> $expected
     */
    public function testTotals(array $filterValues, bool $emptyRange, array $expected): void
    {
        $this->insertTotalsRows();
        $fromHour = $emptyRange ? -48 : 0;
        $filter = new ApiUsageHourlyFilter(
            ...$filterValues,
            channel: ApiLogChannel::Mcp,
            from: $this->createHour($fromHour),
            until: $this->createHour($fromHour + 24),
        );

        $totals = $this->finder->findTotals($filter);

        self::assertSame($expected, [
            $totals->calls,
            $totals->writes,
            $totals->confirmations,
            $totals->errors,
            $totals->denied,
            $totals->limited,
            $totals->authFailures,
            $totals->unknownTokenFailures,
            $totals->expiredTokenFailures,
            $totals->activeUsers,
            $totals->activeConnections,
            $totals->activeOAuthConnections,
            $totals->activePersonalAccessTokens,
            $totals->lastUsedAt?->format(self::DATETIME_FORMAT),
            $totals->lastUsedCredentialName,
        ]);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, list<int|string|null>}>
     */
    public static function totalsDataProvider(): array
    {
        return [
            'no filter' => [[], false, [5, 1, 6, 1, 2, 7, 6, 3, 2, 2, 2, 1, 1, '2026-11-10 06:10', self::CLIENT_B]],
            'user' => [['userId' => self::USER_ONE], false, [3, 1, 6, 1, 2, 0, 0, 0, 0, 1, 1, 0, 1, '2026-11-10 05:10', self::TOKEN_A]],
            'credential type' => [['credentialType' => McpAuthMethod::OAuth], false, [2, 0, 0, 0, 2, 7, 0, 0, 0, 1, 1, 1, 0, '2026-11-10 06:10', self::CLIENT_B]],
            'connection' => [['credentialType' => McpAuthMethod::OAuth, 'credentialId' => 21], false, [0, 0, 0, 0, 2, 0, 0, 0, 0, 0, 0, 0, 0, null, null]],
            'credential name' => [['credentialName' => self::CLIENT_B], false, [2, 0, 0, 0, 2, 7, 0, 0, 0, 1, 1, 1, 0, '2026-11-10 06:10', self::CLIENT_B]],
            'range without rows' => [[], true, [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, null, null]],
        ];
    }

    /**
     * @dataProvider seriesDataProvider
     *
     * @param list<array{McpAuthMethod, int|null, string|null, int}> $expectedKeys
     */
    public function testSeriesKeys(ApiUsageSeriesBy $seriesBy, array $expectedKeys): void
    {
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 3);
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_TWO, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 11, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 2);
        $this->insertRow(hour: $this->createHour(6), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 4);

        $series = $this->finder->findSeries(filter: $this->createFilter(), seriesBy: $seriesBy, limit: 10);

        self::assertSame($expectedKeys, $series->keySeries->map(
            static fn (ApiUsageKeySeries $keySeries): array => [$keySeries->credentialType, $keySeries->credentialId, $keySeries->credentialName, $keySeries->calls],
        )->getValues());
        self::assertSame([], $series->otherPoints->getValues());
    }

    /**
     * @return array<string, array{ApiUsageSeriesBy, list<array{McpAuthMethod, int|null, string|null, int}>}>
     */
    public static function seriesDataProvider(): array
    {
        return [
            'client' => [
                ApiUsageSeriesBy::Client,
                [[McpAuthMethod::PersonalAccessToken, null, self::TOKEN_A, 5], [McpAuthMethod::OAuth, null, self::CLIENT_B, 4]],
            ],
            'connection' => [
                ApiUsageSeriesBy::Connection,
                [
                    [McpAuthMethod::OAuth, 20, self::CLIENT_B, 4],
                    [McpAuthMethod::PersonalAccessToken, 10, self::TOKEN_A, 3],
                    [McpAuthMethod::PersonalAccessToken, 11, self::TOKEN_A, 2],
                ],
            ],
        ];
    }

    /**
     * @dataProvider otherPointsDataProvider
     *
     * @param list<array{string, int}> $expectedOtherPoints
     */
    public function testKeysOverTheLimitAreSummedInTheOtherPoints(int $keys, array $expectedOtherPoints): void
    {
        foreach (range(0, $keys - 1) as $index) {
            $this->insertRow(
                hour: $this->createHour(2),
                userId: self::USER_ONE,
                credentialType: McpAuthMethod::PersonalAccessToken,
                credentialId: 100 + $index,
                credentialName: sprintf('Token %02d', $index),
                operation: self::TOOL_A,
                calls: 20 - $index,
            );
        }

        $series = $this->finder->findSeries(filter: $this->createFilter(), seriesBy: ApiUsageSeriesBy::Connection, limit: 10);

        self::assertCount(min($keys, 10), $series->keySeries);
        self::assertSame(100, $series->keySeries->first()->credentialId);
        self::assertSame([['2026-11-10 02:00', 20]], $this->toPointPairs($series->keySeries->first()->points->getValues()));
        self::assertSame($expectedOtherPoints, $this->toPointPairs($series->otherPoints->getValues()));
    }

    /**
     * @return array<string, array{int, list<array{string, int}>}>
     */
    public static function otherPointsDataProvider(): array
    {
        return [
            '11 keys' => [11, [['2026-11-10 02:00', 10]]],
            '10 keys' => [10, []],
        ];
    }

    public function testDaySegmentsMakeLocalDays(): void
    {
        $this->insertRow(hour: $this->createHour(-2), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 1);
        $this->insertRow(hour: $this->createHour(-1), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 4);
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 2);
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 21, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 3);
        $this->insertRow(hour: $this->createHour(30), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 21, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 1);
        $filter = new ApiUsageHourlyFilter(channel: ApiLogChannel::Mcp, from: $this->createHour(-2), until: $this->createHour(47));

        $oneOffset = $this->finder->findSeries(
            filter: $filter,
            seriesBy: ApiUsageSeriesBy::Connection,
            limit: 10,
            daySegments: [new ApiUsageDaySegment(from: $this->createHour(-1), until: $this->createHour(23), utcOffsetSeconds: 3_600)],
        );
        $twoOffsetSegments = [
            new ApiUsageDaySegment(from: $this->createHour(-2), until: $this->createHour(1), utcOffsetSeconds: 7_200),
            new ApiUsageDaySegment(from: $this->createHour(1), until: $this->createHour(47), utcOffsetSeconds: 3_600),
        ];
        $twoOffsets = $this->finder->findSeries(
            filter: $filter,
            seriesBy: ApiUsageSeriesBy::Connection,
            limit: 10,
            daySegments: $twoOffsetSegments,
        );
        $twoOffsetsOverTheLimit = $this->finder->findSeries(
            filter: $filter,
            seriesBy: ApiUsageSeriesBy::Connection,
            limit: 1,
            daySegments: $twoOffsetSegments,
        );

        self::assertSame([20, 21], $twoOffsets->keySeries->map(static fn (ApiUsageKeySeries $keySeries): ?int => $keySeries->credentialId)->getValues());
        self::assertSame([['2026-11-09 23:00', 6]], $this->toPointPairs($oneOffset->keySeries->first()->points->getValues()));
        self::assertSame([['2026-11-09 23:00', 3]], $this->toPointPairs($oneOffset->keySeries->last()->points->getValues()));
        self::assertSame([['2026-11-09 22:00', 7]], $this->toPointPairs($twoOffsets->keySeries->first()->points->getValues()));
        self::assertSame(
            [['2026-11-09 22:00', 3], ['2026-11-10 23:00', 1]],
            $this->toPointPairs($twoOffsets->keySeries->last()->points->getValues()),
        );
        self::assertSame(
            [['2026-11-09 22:00', 3], ['2026-11-10 23:00', 1]],
            $this->toPointPairs($twoOffsetsOverTheLimit->otherPoints->getValues()),
        );
    }

    public function testClientsWhoseNamesDifferOnlyInLetterCaseOrAccentsAreApart(): void
    {
        foreach (['Cursor' => 4, 'cursor' => 2, 'Cursór' => 1] as $credentialName => $calls) {
            $this->insertRow(hour: $this->createHour($calls), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: $calls, credentialName: $credentialName, operation: self::TOOL_A, calls: $calls);
        }

        $series = $this->finder->findSeries(filter: $this->createFilter(), seriesBy: ApiUsageSeriesBy::Client, limit: 2);

        self::assertSame(
            [['Cursor', [['2026-11-10 04:00', 4]]], ['cursor', [['2026-11-10 02:00', 2]]]],
            $series->keySeries->map(
                fn (ApiUsageKeySeries $keySeries): array => [$keySeries->credentialName, $this->toPointPairs($keySeries->points->getValues())],
            )->getValues(),
        );
        self::assertSame([['2026-11-10 01:00', 1]], $this->toPointPairs($series->otherPoints->getValues()));
    }

    public function testUserStats(): void
    {
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 3, writes: 2, errors: 1);
        $this->insertRow(hour: $this->createHour(6), userId: self::USER_TWO, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 2, errors: 2);
        $this->insertRow(hour: $this->createHour(7), userId: self::USER_THREE, credentialType: McpAuthMethod::OAuth, credentialId: 21, credentialName: self::CLIENT_B, operation: null, denied: 2);
        $this->insertRow(hour: $this->createHour(8), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: null, denied: 1);
        $this->insertRow(hour: $this->createHour(-20), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 7);
        $this->insertRow(hour: $this->createHour(-25), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 9);
        $filter = $this->createFilter();
        $previousFilter = $filter->createPreviousPeriodFilter();

        $userStats = $this->finder->findUserStats(filter: $filter, previousFilter: $previousFilter, limit: 10);
        $limitedUserStats = $this->finder->findUserStats(filter: $filter, previousFilter: $previousFilter, limit: 1);

        self::assertSame(
            [[self::USER_ONE, 3, 7, 2, 1, '2026-11-10 05:10'], [self::USER_TWO, 2, 0, 0, 2, '2026-11-10 06:10']],
            $userStats->map(static fn (ApiUsageUserStats $stats): array => [$stats->userId, $stats->calls, $stats->previousCalls, $stats->writes, $stats->errors, $stats->lastUsedAt->format(self::DATETIME_FORMAT)])->getValues(),
        );
        self::assertCount(1, $limitedUserStats);
    }

    public function testToolStats(): void
    {
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 3, errors: 2, durationMsSum: 30, durationMsMax: 20);
        $this->insertRow(hour: $this->createHour(6), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 1, errors: 1, durationMsSum: 10, durationMsMax: 10);
        $this->insertRow(hour: $this->createHour(6), userId: self::USER_TWO, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_B, calls: 2, errors: 1, durationMsSum: 50, durationMsMax: 40);
        $this->insertRow(hour: $this->createHour(7), authFailures: 3);

        $toolStats = $this->finder->findToolStats(filter: $this->createFilter(), limit: 10);

        self::assertSame(
            [[self::TOOL_A, 4, 3, 10, 20], [self::TOOL_B, 2, 1, 25, 40]],
            $toolStats->map(static fn (ApiUsageToolStats $stats): array => [$stats->operation, $stats->calls, $stats->errors, $stats->durationMsAvg, $stats->durationMsMax])->getValues(),
        );
    }

    public function testClientAndConnectionStats(): void
    {
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 3, errors: 1, countries: [[self::COUNTRY_SK, 3], [null, 2]]);
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_TWO, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 11, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 2, errors: 2);
        $this->insertRow(hour: $this->createHour(6), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 4, errors: 3, countries: [[self::COUNTRY_CZ, 5], [self::COUNTRY_SK, 1]]);
        $this->insertRow(hour: $this->createHour(7), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_B, calls: 1, errors: 1, countries: [[self::COUNTRY_SK, 6], [null, 9]]);
        $this->insertRow(hour: $this->createHour(9), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: null, denied: 1);
        $this->insertRow(hour: $this->createHour(8), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 22, credentialName: self::CLIENT_B, operation: null, denied: 2);

        $clientStats = $this->finder->findClientStats(filter: $this->createFilter(), limit: 10);
        $limitedClientStats = $this->finder->findClientStats(filter: $this->createFilter(), limit: 1);
        $connectionStats = $this->finder->findConnectionStats(new ApiUsageHourlyFilter(
            channel: ApiLogChannel::Mcp,
            from: $this->createHour(0),
            until: $this->createHour(24),
            userId: self::USER_ONE,
        ));

        self::assertSame(
            [[McpAuthMethod::OAuth, self::CLIENT_B, 2, 1, 5, 4], [McpAuthMethod::PersonalAccessToken, self::TOKEN_A, 2, 2, 5, 3]],
            $clientStats->map(static fn (ApiUsageClientStats $stats): array => [$stats->credentialType, $stats->credentialName, $stats->connections, $stats->users, $stats->calls, $stats->errors])->getValues(),
        );
        self::assertCount(1, $limitedClientStats);
        self::assertSame(
            [
                [McpAuthMethod::OAuth, 20, 5, 4, [self::COUNTRY_SK, self::COUNTRY_CZ], '2026-11-10 07:10'],
                [McpAuthMethod::PersonalAccessToken, 10, 3, 1, [self::COUNTRY_SK], '2026-11-10 05:10'],
                [McpAuthMethod::OAuth, 22, 0, 0, [], null],
            ],
            $connectionStats->map(static fn (ApiUsageConnectionStats $stats): array => [$stats->credentialType, $stats->credentialId, $stats->calls, $stats->errors, $stats->countries, $stats->lastUsedAt?->format(self::DATETIME_FORMAT)])->getValues(),
        );
    }

    public function testConnectionHistoriesKeepEveryConnectionApart(): void
    {
        $this->insertRow(hour: $this->createHour(1), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 2, countries: [[self::COUNTRY_SK, 2], [null, 1]], asns: [['13335', 2], [null, 1]], userAgentFamilies: [[self::USER_AGENT_FAMILY_CLAUDE_CODE, 3]]);
        $this->insertRow(hour: $this->createHour(1), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_B, calls: 1);
        $this->insertRow(hour: $this->createHour(2), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, limited: 2);
        $this->insertRow(hour: $this->createHour(3), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: null, denied: 4);
        $this->insertRow(hour: $this->createHour(4), userId: self::USER_TWO, credentialType: McpAuthMethod::OAuth, credentialId: 10, credentialName: self::CLIENT_B, operation: self::TOOL_A, calls: 5, countries: [[self::COUNTRY_CZ, 5]], asns: [['1', 5]], userAgentFamilies: [[self::USER_AGENT_FAMILY_CURL, 5]]);
        $this->insertRow(hour: $this->createHour(-30), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 1);
        $credentials = new ArrayCollection([
            $this->createCredential(McpAuthMethod::PersonalAccessToken, 10),
            $this->createCredential(McpAuthMethod::OAuth, 10),
            $this->createCredential(McpAuthMethod::PersonalAccessToken, 99),
        ]);

        $histories = $this->finder->findConnectionHistories(
            channel: ApiLogChannel::Mcp,
            credentials: $credentials,
            from: $this->createHour(0),
            until: $this->createHour(24),
            operations: [self::TOOL_A],
        );

        $tokenHistory = $histories->get(ApiLogCredential::createKey(type: McpAuthMethod::PersonalAccessToken, id: 10));
        self::assertNotNull($tokenHistory);
        self::assertSame(
            [['2026-11-10 01:00', 3, [self::TOOL_A => 2], 0], ['2026-11-10 02:00', 0, [], 2]],
            $this->toHourTuples($tokenHistory->hours),
        );
        self::assertSame([self::COUNTRY_SK, null], $tokenHistory->countries);
        self::assertSame([13_335, null], $tokenHistory->asns);
        self::assertSame([self::USER_AGENT_FAMILY_CLAUDE_CODE], $tokenHistory->userAgentFamilies);

        $oauthHistory = $histories->get(ApiLogCredential::createKey(type: McpAuthMethod::OAuth, id: 10));
        self::assertNotNull($oauthHistory);
        self::assertSame([['2026-11-10 04:00', 5, [self::TOOL_A => 5], 0]], $this->toHourTuples($oauthHistory->hours));
        self::assertSame([self::COUNTRY_CZ], $oauthHistory->countries);
        self::assertSame([1], $oauthHistory->asns);
        self::assertSame([self::USER_AGENT_FAMILY_CURL], $oauthHistory->userAgentFamilies);

        $emptyHistory = $histories->get(ApiLogCredential::createKey(type: McpAuthMethod::PersonalAccessToken, id: 99));
        self::assertNotNull($emptyHistory);
        self::assertSame([[], [], [], []], [$emptyHistory->hours, $emptyHistory->countries, $emptyHistory->asns, $emptyHistory->userAgentFamilies]);
    }

    private function insertTotalsRows(): void
    {
        $this->insertRow(hour: $this->createHour(5), userId: self::USER_ONE, credentialType: McpAuthMethod::PersonalAccessToken, credentialId: 10, credentialName: self::TOKEN_A, operation: self::TOOL_A, calls: 3, writes: 1, confirmations: 6, errors: 1);
        $this->insertRow(hour: $this->createHour(6), userId: self::USER_TWO, credentialType: McpAuthMethod::OAuth, credentialId: 20, credentialName: self::CLIENT_B, operation: self::TOOL_B, calls: 2, limited: 7);
        $this->insertRow(hour: $this->createHour(7), userId: self::USER_ONE, credentialType: McpAuthMethod::OAuth, credentialId: 21, credentialName: self::CLIENT_B, operation: null, denied: 2);
        $this->insertRow(hour: $this->createHour(8), authFailures: 6, unknownTokenFailures: 3, expiredTokenFailures: 2);
    }

    /**
     * @param list<array{string|null, int}> $countries
     * @param list<array{string|null, int}> $asns
     * @param list<array{string, int}> $userAgentFamilies
     */
    private function insertRow(
        DateTimeImmutable $hour,
        ?int $userId = null,
        ?McpAuthMethod $credentialType = null,
        ?int $credentialId = null,
        ?string $credentialName = null,
        ?string $operation = null,
        int $calls = 0,
        int $writes = 0,
        int $confirmations = 0,
        int $errors = 0,
        int $denied = 0,
        int $limited = 0,
        int $authFailures = 0,
        int $unknownTokenFailures = 0,
        int $expiredTokenFailures = 0,
        int $durationMsSum = 0,
        int $durationMsMax = 0,
        array $countries = [],
        array $asns = [],
        array $userAgentFamilies = [],
    ): void {
        $breakdown = self::getContainer()->get(Serializer::class)->toArray(new ApiUsageBreakdown(
            countries: $this->toValueCounts($countries),
            asns: $this->toValueCounts($asns),
            userAgentFamilies: $this->toValueCounts($userAgentFamilies),
        ));
        $row = new ApiUsageHourly()
            ->setHour($hour)
            ->setChannel(ApiLogChannel::Mcp)
            ->setSubjectType(is_int($userId) ? ApiLogSubjectType::User : null)
            ->setSubjectId($userId)
            ->setCredentialType($credentialType)
            ->setCredentialId($credentialId)
            ->setCredentialName($credentialName)
            ->setOperation($operation)
            ->setCalls($calls)
            ->setWrites($writes)
            ->setConfirmations($confirmations)
            ->setErrors($errors)
            ->setDenied($denied)
            ->setLimited($limited)
            ->setAuthFailures($authFailures)
            ->setUnknownTokenFailures($unknownTokenFailures)
            ->setExpiredTokenFailures($expiredTokenFailures)
            ->setDurationMsSum($durationMsSum)
            ->setDurationMsMax($durationMsMax)
            ->setBreakdown($breakdown)
            ->setLastSeenAt($hour->modify('+10 minutes'));
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function createHour(int $hours): DateTimeImmutable
    {
        return new DateTimeImmutable(self::DAY, new DateTimeZone(self::TIMEZONE_UTC))->modify(sprintf('%+d hours', $hours));
    }

    private function createFilter(): ApiUsageHourlyFilter
    {
        return new ApiUsageHourlyFilter(channel: ApiLogChannel::Mcp, from: $this->createHour(0), until: $this->createHour(24));
    }

    private function createCredential(McpAuthMethod $type, int $id): ApiLogCredential
    {
        return new ApiLogCredential(type: $type, id: $id, name: 'Connection', clientId: null);
    }

    /**
     * @param list<array{string|null, int}> $pairs
     *
     * @return list<ApiUsageValueCount>
     */
    private function toValueCounts(array $pairs): array
    {
        return array_map(static fn (array $pair): ApiUsageValueCount => new ApiUsageValueCount(value: $pair[0], count: $pair[1]), $pairs);
    }

    /**
     * @param list<ApiUsagePoint> $points
     *
     * @return list<array{string, int}>
     */
    private function toPointPairs(array $points): array
    {
        return array_map(
            static fn (ApiUsagePoint $point): array => [$point->at->setTimezone(new DateTimeZone(self::TIMEZONE_UTC))->format(self::DATETIME_FORMAT), $point->calls],
            $points,
        );
    }

    /**
     * @param list<ApiUsageConnectionHour> $hours
     *
     * @return list<array{string, int, array<string, int>, int}>
     */
    private function toHourTuples(array $hours): array
    {
        return array_map(
            static fn (ApiUsageConnectionHour $hour): array => [$hour->hour->format(self::DATETIME_FORMAT), $hour->calls, $hour->operationCalls, $hour->limited],
            $hours,
        );
    }
}
