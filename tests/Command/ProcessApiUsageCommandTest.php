<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Command;

use AnzuSystems\CommonBundle\Command\ProcessApiUsageCommand;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageProcessLock;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Facade\ApiUsageProcessFacade;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Finder\ApiUsageHourlyFinder;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageBreakdown;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageKeySeries;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageProcessResult;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageValueCount;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\DataObject\ApiUsagePoint;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Enum\ApiUsageSeriesBy;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\Filter\ApiUsageHourlyFilter;
use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use AnzuSystems\CommonBundle\Exception\InvalidApiUsageRangeException;
use AnzuSystems\CommonBundle\Helper\StringHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogConnectionOperation;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Domain\ApiUsage\RecordingApiUsageAnomalyDetector;
use AnzuSystems\CommonBundle\Tests\Data\Entity\ApiUsageHourly;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use AnzuSystems\CommonBundle\Util\ResourceLocker;
use AnzuSystems\SerializerBundle\Serializer;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\Order;
use Doctrine\ORM\EntityManagerInterface;
use Redis;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\RedisStore;

final class ProcessApiUsageCommandTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string ANCHOR_HOUR = 'hour';
    private const string ANCHOR_DAY = 'day';
    private const string OPTION_FROM = '--from';
    private const string OPTION_TO = '--to';
    private const string OPTION_YESTERDAY = '--yesterday';
    private const string DAY_FORMAT = 'Y-m-d';
    private const string HOUR_FORMAT = 'Y-m-d H:00:00';
    private const string TOOL_A = 'tool_a';
    private const string TOOL_B = 'tool_b';
    private const string UNKNOWN_TOKEN = 'unknownToken';
    private const int USER_ID = 1;
    private const int OTHER_USER_ID = 2;
    private const int CONNECTION_ID = 10;
    private const int OTHER_CONNECTION_ID = 11;
    private const string TOKEN_NEW = 'Token new';
    private const string VARIANT_WITHOUT_RETENTION = '.withoutRetention';
    private const string VARIANT_WITHOUT_ANOMALY_DETECTOR = '.withoutAnomalyDetector';
    private const string LOCK_KEY = ResourceLocker::REDIS_LOCK_PREFIX . ApiUsageProcessLock::LOCK_NAME;

    private EntityManagerInterface $entityManager;
    private RecordingApiUsageAnomalyDetector $anomalyDetector;
    private ?LockInterface $otherLock = null;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->createQueryBuilder()
            ->delete(ApiUsageHourly::class, 'row')
            ->getQuery()
            ->execute();
        $this->entityManager->clear();
        $this->clearApiLogs();
        $anomalyDetector = self::getContainer()->get(RecordingApiUsageAnomalyDetector::class);
        self::assertInstanceOf(RecordingApiUsageAnomalyDetector::class, $anomalyDetector);
        $this->anomalyDetector = $anomalyDetector;
    }

    protected function tearDown(): void
    {
        $this->anomalyDetector->reset();
        $this->otherLock?->release();
        $this->otherLock = null;
    }

    /**
     * @dataProvider optionsDataProvider
     *
     * @param array<string, string|bool> $options
     * @param list<string> $recordModifiers
     * @param list<string> $expectedHourModifiers
     */
    public function testOptionsChooseTheRecomputedHours(
        array $options,
        string $anchor,
        array $recordModifiers,
        array $expectedHourModifiers,
        string $expectedOutput,
    ): void {
        $anchorTime = $this->createAnchor($anchor);
        foreach ($recordModifiers as $modifier) {
            $this->insertApiLogs($this->createToolCall($anchorTime->modify($modifier)));
        }

        $tester = $this->executeCommand($this->resolveOptions($options));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString($expectedOutput, $this->normalizeDisplay($tester));
        self::assertSame(
            array_map(static fn (string $modifier): string => $anchorTime->modify($modifier)->format(self::HOUR_FORMAT), $expectedHourModifiers),
            array_map(static fn (AbstractApiUsageHourly $row): string => $row->getHour()->format(self::HOUR_FORMAT), $this->findRows()),
        );
    }

    /**
     * @return array<string, array{array<string, string|bool>, string, list<string>, list<string>, string}>
     */
    public static function optionsDataProvider(): array
    {
        return [
            'recent hours' => [
                [],
                self::ANCHOR_HOUR,
                ['-3 hours +1 minute', '-2 hours +1 minute', '-1 hour +1 minute', '+0 minutes'],
                ['-2 hours +1 minute', '-1 hour +1 minute', '+0 minutes'],
                'Recomputed 3 hourly API usage rows.',
            ],
            'yesterday' => [
                [self::OPTION_YESTERDAY => true],
                self::ANCHOR_DAY,
                ['-1 day +30 minutes', '-1 day +23 hours +30 minutes', '+0 minutes'],
                ['-1 day +30 minutes', '-1 day +23 hours +30 minutes'],
                'Recomputed 2 hourly API usage rows, deleted 0 expired rows.',
            ],
            'range of days' => [
                [self::OPTION_FROM => '-3 days', self::OPTION_TO => '-2 days'],
                self::ANCHOR_DAY,
                ['-3 days +1 hour', '-2 days +22 hours', '-1 day +1 hour'],
                ['-3 days +1 hour', '-2 days +22 hours'],
                'Recomputed 2 hourly API usage rows.',
            ],
            'oldest day whole in the API log' => [
                [self::OPTION_FROM => '-30 days', self::OPTION_TO => '-30 days'],
                self::ANCHOR_DAY,
                ['-30 days +1 hour'],
                ['-30 days +1 hour'],
                'Recomputed 1 hourly API usage rows.',
            ],
            'today' => [
                [self::OPTION_FROM => '+0 days', self::OPTION_TO => '+0 days'],
                self::ANCHOR_DAY,
                ['+0 minutes'],
                ['+0 minutes'],
                'Recomputed 1 hourly API usage rows.',
            ],
        ];
    }

    /**
     * @dataProvider invalidOptionsDataProvider
     *
     * @param array<string, string|bool> $options
     */
    public function testInvalidOptionsAreRefused(array $options, string $expectedError): void
    {
        $this->insertApiLogs($this->createToolCall($this->createAnchor(self::ANCHOR_DAY)->modify('-1 day +1 hour')));

        $tester = $this->executeCommand($this->resolveOptions($options));

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString($expectedError, $this->normalizeDisplay($tester));
        self::assertSame([], $this->findRows());
    }

    /**
     * @return array<string, array{array<string, string|bool>, string}>
     */
    public static function invalidOptionsDataProvider(): array
    {
        return [
            'yesterday with a range' => [[self::OPTION_YESTERDAY => true, self::OPTION_FROM => '-1 day'], ProcessApiUsageCommand::ERROR_YESTERDAY_WITH_RANGE],
            'only from' => [[self::OPTION_FROM => '-1 day'], ProcessApiUsageCommand::ERROR_INVALID_RANGE],
            'only to' => [[self::OPTION_TO => '-1 day'], ProcessApiUsageCommand::ERROR_INVALID_RANGE],
            'to before from' => [[self::OPTION_FROM => '-1 day', self::OPTION_TO => '-2 days'], ProcessApiUsageCommand::ERROR_INVALID_RANGE],
            'from already partly deleted from the API log' => [[self::OPTION_FROM => '-31 days', self::OPTION_TO => '-1 day'], ProcessApiUsageCommand::ERROR_INVALID_RANGE],
            'to after today' => [[self::OPTION_FROM => '-1 day', self::OPTION_TO => '+1 day'], ProcessApiUsageCommand::ERROR_INVALID_RANGE],
            'invalid day' => [[self::OPTION_FROM => '2026-13-01', self::OPTION_TO => '2026-13-01'], ProcessApiUsageCommand::ERROR_INVALID_RANGE],
        ];
    }

    public function testRepeatedRunReplacesOnlyTheChangedHour(): void
    {
        $hour = $this->createAnchor(self::ANCHOR_HOUR);
        $this->insertApiLogs(
            $this->createToolCall($hour->modify('-2 hours +1 minute')),
            $this->createToolCall($hour->modify('-1 hour +1 minute')),
        );
        $this->executeCommand([]);
        $ids = $this->findRowIdsByHour();

        $tester = $this->executeCommand([]);

        self::assertStringContainsString('Recomputed 0 hourly API usage rows.', $this->normalizeDisplay($tester));
        self::assertSame($ids, $this->findRowIdsByHour());

        $this->insertApiLogs($this->createToolCall($hour->modify('-1 hour +2 minutes')));
        $tester = $this->executeCommand([]);

        self::assertStringContainsString('Recomputed 1 hourly API usage rows.', $this->normalizeDisplay($tester));
        $newIds = $this->findRowIdsByHour();
        $changedHour = $hour->modify('-1 hour')->format(self::HOUR_FORMAT);
        $unchangedHour = $hour->modify('-2 hours')->format(self::HOUR_FORMAT);
        self::assertSame($ids[$unchangedHour], $newIds[$unchangedHour]);
        self::assertNotSame($ids[$changedHour], $newIds[$changedHour]);
        self::assertSame([1, 2], array_map(static fn (AbstractApiUsageHourly $row): int => $row->getCalls(), $this->findRows()));
    }

    public function testCountersOfTheRecordsAreMappedToTheRow(): void
    {
        $hour = $this->createAnchor(self::ANCHOR_HOUR)->modify('-1 hour');
        $at = static fn (int $minutes): DateTimeImmutable => $hour->modify(sprintf('+%d minutes', $minutes));
        $oldName = $this->createConnection('Token old');
        $newName = $this->createConnection(self::TOKEN_NEW);
        $write = $this->createToolCall(datetime: $at(1), connection: $oldName, write: true, durationMs: 10, responseBytes: 100, ip: '10.0.0.1');
        $write->country = 'SK';
        $apiLogs = [
            $write,
            $this->createToolCall(datetime: $at(2), connection: $newName, durationMs: 30, responseBytes: 50, ip: '10.0.0.2'),
            $this->createToolCall(datetime: $at(3), connection: $newName, write: true, durationMs: 5, outcome: ApiLogOutcome::Error),
            $this->createToolCall(datetime: $at(4), connection: $newName, outcome: ApiLogOutcome::Denied),
            $this->createToolCall(datetime: $at(5), connection: $newName, outcome: ApiLogOutcome::Limited),
            $this->createConfirmation($at(6), $newName),
            $this->createApiLog(datetime: $at(7), event: ApiLogEvent::AccessDenied, outcome: ApiLogOutcome::Denied, userId: self::USER_ID, connection: $newName),
            $this->createApiLog(datetime: $at(8), event: ApiLogEvent::RateLimited, outcome: ApiLogOutcome::Limited, userId: self::USER_ID, connection: $newName),
            $this->createAuthFailure($at(9), self::UNKNOWN_TOKEN),
            $this->createAuthFailure($at(10), self::UNKNOWN_TOKEN),
            $this->createAuthFailure($at(11), 'malformedToken'),
            $this->createAuthFailure($at(12), 'revokedToken'),
            $this->createAuthFailure($at(13), ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON),
            $this->createConnectionEvent($at(14), $newName),
            $this->createAuthFailure($at(15), ApiUsageHourlyFactory::EXPIRED_TOKEN_FAILURE_REASON),
            $this->createAuthFailure($hour->modify('-1 hour +1 minute'), ApiUsageHourlyFactory::MISSING_TOKEN_FAILURE_REASON),
            ...$this->createBreakdownRecords($at(20)),
        ];
        $this->insertApiLogs(...$apiLogs);

        $this->executeCommand([]);

        $rows = $this->findRows();
        self::assertCount(4, $rows);
        $toolRow = $this->findRow(rows: $rows, subjectId: self::USER_ID, operation: self::TOOL_A);
        self::assertSame(
            [5, 1, 1, 1, 1, 1, 0, 0, 0, 2, 45, 30, 150, self::TOKEN_NEW],
            [
                $toolRow->getCalls(),
                $toolRow->getWrites(),
                $toolRow->getConfirmations(),
                $toolRow->getErrors(),
                $toolRow->getDenied(),
                $toolRow->getLimited(),
                $toolRow->getAuthFailures(),
                $toolRow->getUnknownTokenFailures(),
                $toolRow->getExpiredTokenFailures(),
                $toolRow->getDistinctIps(),
                $toolRow->getDurationMsSum(),
                $toolRow->getDurationMsMax(),
                $toolRow->getResponseBytesSum(),
                $toolRow->getCredentialName(),
            ],
        );
        self::assertSame([[null, 5], ['SK', 1]], $this->toPairs($this->readBreakdown($toolRow)->countries));

        $rejectedRow = $this->findRow(rows: $rows, subjectId: self::USER_ID, operation: null);
        self::assertSame([0, 1, 1], [$rejectedRow->getCalls(), $rejectedRow->getDenied(), $rejectedRow->getLimited()]);

        $authFailureRow = $this->findRow(rows: $rows, subjectId: null, operation: null);
        self::assertSame(
            [5, 3, 1],
            [$authFailureRow->getAuthFailures(), $authFailureRow->getUnknownTokenFailures(), $authFailureRow->getExpiredTokenFailures()],
        );
        self::assertSame($hour->format(self::HOUR_FORMAT), $authFailureRow->getHour()->format(self::HOUR_FORMAT));

        $breakdown = $this->readBreakdown($this->findRow(rows: $rows, subjectId: self::OTHER_USER_ID, operation: self::TOOL_B));
        self::assertCount(ApiUsageBreakdown::COUNTRIES_MAX, $breakdown->countries);
        self::assertSame(['AA', 2], $this->toPairs($breakdown->countries)[0]);
        self::assertSame([[null, 11], ['13335', 1]], $this->toPairs($breakdown->asns));
        self::assertSame(
            [['claude-code', 3], ['unknown', 3], ['curl', 2], ['browser', 1], ['go-http-client', 1]],
            $this->toPairs($breakdown->userAgentFamilies),
        );
    }

    /**
     * @dataProvider lockedDataProvider
     *
     * @param array<string, string|bool> $options
     */
    public function testLockOfAnotherProcess(array $options, int $expectedStatus): void
    {
        $this->insertApiLogs(
            $this->createToolCall($this->createAnchor(self::ANCHOR_HOUR)->modify('-1 hour')),
            $this->createToolCall($this->createAnchor(self::ANCHOR_DAY)->modify('-1 day')),
        );
        $this->otherLock = $this->createOtherLock();
        $this->otherLock->acquire();

        $tester = $this->executeCommand($this->resolveOptions($options));

        self::assertSame($expectedStatus, $tester->getStatusCode());
        self::assertStringContainsString(ProcessApiUsageCommand::LOG_LOCKED, $this->normalizeDisplay($tester));
        self::assertSame([], $this->findRows());
    }

    /**
     * @return array<string, array{array<string, string|bool>, int}>
     */
    public static function lockedDataProvider(): array
    {
        return [
            'recent hours' => [[], Command::SUCCESS],
            'yesterday' => [[self::OPTION_YESTERDAY => true], Command::FAILURE],
            'range of days' => [[self::OPTION_FROM => '-1 day', self::OPTION_TO => '-1 day'], Command::FAILURE],
        ];
    }

    public function testStoredNamesThatDifferOnlyInSpacesAroundThemAreOneClientOfTheSeries(): void
    {
        $hour = $this->createAnchor(self::ANCHOR_HOUR);
        $olderCall = $this->createToolCall($hour->modify('-2 hours +1 minute'));
        $olderCall->credential = new ApiLogCredential(type: McpAuthMethod::PersonalAccessToken, id: self::CONNECTION_ID, name: self::TOKEN_NEW . ' ', clientId: null);
        $newerCall = $this->createToolCall($hour->modify('-1 hour +1 minute'));
        $newerCall->credential = new ApiLogCredential(type: McpAuthMethod::PersonalAccessToken, id: self::OTHER_CONNECTION_ID, name: self::TOKEN_NEW, clientId: null);
        $this->insertApiLogs($olderCall, $newerCall);

        $this->executeCommand([]);

        $keySeries = self::getContainer()->get(ApiUsageHourlyFinder::class . '.test')->findSeries(
            filter: new ApiUsageHourlyFilter(channel: ApiLogChannel::Mcp, from: $hour->modify('-2 hours'), until: $hour->modify('+1 hour')),
            seriesBy: ApiUsageSeriesBy::Client,
            limit: 10,
        )->keySeries;
        self::assertSame(
            [[self::TOKEN_NEW, [1, 1]]],
            $keySeries->map(static fn (ApiUsageKeySeries $series): array => [
                $series->credentialName,
                $series->points->map(static fn (ApiUsagePoint $point): int => $point->calls)->getValues(),
            ])->getValues(),
        );
    }

    public function testYesterdayDeletesTheExpiredRows(): void
    {
        $today = $this->createAnchor(self::ANCHOR_DAY);
        $this->persistRow($today->modify('-32 days'));
        $kept = $this->persistRow($today->modify('-31 days'));

        $this->executeCommand([self::OPTION_FROM => $today->modify('-2 days')->format(self::DAY_FORMAT), self::OPTION_TO => $today->modify('-2 days')->format(self::DAY_FORMAT)]);
        $this->executeCommand([]);
        self::assertCount(2, $this->findRows());

        $tester = $this->executeCommand([self::OPTION_YESTERDAY => true]);

        self::assertStringContainsString('deleted 1 expired rows', $this->normalizeDisplay($tester));
        self::assertSame([$kept], array_map(static fn (AbstractApiUsageHourly $row): ?int => $row->getId(), $this->findRows()));
    }

    public function testYesterdayWithoutARetentionDeletesNothing(): void
    {
        $kept = $this->persistRow($this->createAnchor(self::ANCHOR_DAY)->modify('-32 days'));
        $facade = $this->getProcessFacade(self::VARIANT_WITHOUT_RETENTION);

        $result = $facade->processYesterday();

        self::assertEquals(new ApiUsageProcessResult(locked: false, hourlyRows: 0), $result);
        self::assertSame([$kept], array_map(static fn (AbstractApiUsageHourly $row): ?int => $row->getId(), $this->findRows()));
    }

    public function testFacadeKeepsTheHoursOfADayTheApiLogNoLongerHoldsWhole(): void
    {
        $day = $this->createAnchor(self::ANCHOR_DAY)->modify(sprintf('-%d days', ApiLog::RETENTION_DAYS));
        $kept = $this->persistRow($day);
        $facade = $this->getProcessFacade(self::VARIANT_WITHOUT_RETENTION);

        try {
            $facade->processDays(firstDay: $day, lastDay: $day);
            self::fail('The range must be refused.');
        } catch (InvalidApiUsageRangeException $exception) {
            self::assertSame(InvalidApiUsageRangeException::ERROR_MESSAGE, $exception->getMessage());
        }

        self::assertSame([$kept], array_map(static fn (AbstractApiUsageHourly $row): ?int => $row->getId(), $this->findRows()));
    }

    public function testAnomalyDetectorGetsTheRecentHoursAfterTheRowsAreWritten(): void
    {
        $hour = $this->createAnchor(self::ANCHOR_HOUR);
        $this->insertApiLogs($this->createToolCall($hour->modify('-1 hour +1 minute')));

        $this->executeCommand([]);
        $this->executeCommand([self::OPTION_YESTERDAY => true]);
        $day = $hour->modify('-1 day')->format(self::DAY_FORMAT);
        $this->executeCommand([self::OPTION_FROM => $day, self::OPTION_TO => $day]);

        $detectedHours = $this->anomalyDetector->detectedHours;
        self::assertCount(1, $detectedHours);
        self::assertSame($hour->modify('-2 hours')->getTimestamp(), $detectedHours[0]->from->getTimestamp());
        self::assertSame($hour->modify('+1 hour')->getTimestamp(), $detectedHours[0]->until->getTimestamp());
        self::assertCount(1, $detectedHours[0]->groups);
        self::assertSame([1], $this->anomalyDetector->storedRowCounts);
        self::assertSame([true], $this->anomalyDetector->heldLocks);
        self::assertSame([true], $this->anomalyDetector->lockRenewals);
    }

    public function testRenewalFailsAfterAnotherProcessTookTheLockOver(): void
    {
        $processLock = self::getContainer()->get(ApiUsageProcessLock::class);
        self::assertInstanceOf(ApiUsageProcessLock::class, $processLock);
        self::assertTrue($processLock->renew());
        $this->getTestRedis()->del(self::LOCK_KEY);
        $this->otherLock = $this->createOtherLock();
        $this->otherLock->acquire();

        self::assertFalse($processLock->renew());
    }

    public function testFailingAnomalyDetectorFailsTheCommandAndKeepsTheRows(): void
    {
        $this->insertApiLogs($this->createToolCall($this->createAnchor(self::ANCHOR_HOUR)->modify('-1 hour +1 minute')));
        $this->anomalyDetector->isFailing = true;

        try {
            $this->executeCommand([]);
            self::fail('The command must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(RecordingApiUsageAnomalyDetector::ERROR_DETECTION_FAILED, $exception->getMessage());
        }

        self::assertCount(1, $this->findRows());
        self::assertSame(0, $this->getTestRedis()->exists(self::LOCK_KEY));
    }

    public function testFailedWriteOfAnHourKeepsTheRowsOfAllHours(): void
    {
        $hour = $this->createAnchor(self::ANCHOR_HOUR);
        $this->insertApiLogs($this->createToolCall($hour->modify('-2 hours +1 minute')));
        $this->executeCommand([]);
        $ids = $this->findRowIdsByHour();
        $tooLongOperation = $this->createToolCall($hour->modify('-1 hour +1 minute'));
        $tooLongOperation->operation = str_repeat('x', AbstractApiUsageHourly::OPERATION_MAX_LENGTH + 1);
        $this->insertApiLogs($this->createToolCall($hour->modify('-2 hours +2 minutes')), $tooLongOperation);

        try {
            $this->executeCommand([]);
            self::fail('The command must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame(ApiUsageProcessFacade::ERROR_REPLACE_FAILED, $exception->getMessage());
        }

        $this->entityManager->clear();
        self::assertCount(1, $ids);
        self::assertSame($ids, $this->findRowIdsByHour());
        self::assertSame(1, $this->findRows()[0]->getCalls());
    }

    public function testRecentHoursAreProcessedWithoutAnAnomalyDetector(): void
    {
        $this->insertApiLogs($this->createToolCall($this->createAnchor(self::ANCHOR_HOUR)->modify('-1 hour +1 minute')));
        $facade = $this->getProcessFacade(self::VARIANT_WITHOUT_ANOMALY_DETECTOR);

        $result = $facade->processRecentHours();

        self::assertEquals(new ApiUsageProcessResult(locked: false, hourlyRows: 1), $result);
        self::assertCount(1, $this->findRows());
        self::assertSame([], $this->anomalyDetector->detectedHours);
        self::assertSame(0, $this->getTestRedis()->exists(self::LOCK_KEY));
    }

    private function getProcessFacade(string $variant): ApiUsageProcessFacade
    {
        $facade = self::getContainer()->get(ApiUsageProcessFacade::class . $variant);
        self::assertInstanceOf(ApiUsageProcessFacade::class, $facade);

        return $facade;
    }

    private function createAnchor(string $anchor): DateTimeImmutable
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (StringHelper::isSame(self::ANCHOR_DAY, $anchor)) {
            return $now->setTime(hour: 0, minute: 0);
        }

        return $now->setTime(hour: (int) $now->format('G'), minute: 0);
    }

    /**
     * @param array<string, string|bool> $options
     *
     * @return array<string, string|bool>
     */
    private function resolveOptions(array $options): array
    {
        $today = $this->createAnchor(self::ANCHOR_DAY);
        foreach ([self::OPTION_FROM, self::OPTION_TO] as $option) {
            $value = $options[$option] ?? null;
            if (is_string($value) && str_contains($value, ' day')) {
                $options[$option] = $today->modify($value)->format(self::DAY_FORMAT);
            }
        }

        return $options;
    }

    private function normalizeDisplay(CommandTester $tester): string
    {
        return preg_replace(pattern: '~\s+~', replacement: ' ', subject: $tester->getDisplay()) ?? '';
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function executeCommand(array $options): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('anzu:api-usage:process'));
        $tester->execute($options);
        $this->entityManager->clear();

        return $tester;
    }

    /**
     * @return list<AbstractApiUsageHourly>
     */
    private function findRows(): array
    {
        return $this->entityManager->getRepository(ApiUsageHourly::class)->findBy([], ['hour' => Order::Ascending->value, 'id' => Order::Ascending->value]);
    }

    /**
     * @return array<string, int|null>
     */
    private function findRowIdsByHour(): array
    {
        $ids = [];
        foreach ($this->findRows() as $row) {
            $ids[$row->getHour()->format(self::HOUR_FORMAT)] = $row->getId();
        }

        return $ids;
    }

    /**
     * @param list<AbstractApiUsageHourly> $rows
     */
    private function findRow(array $rows, ?int $subjectId, ?string $operation): AbstractApiUsageHourly
    {
        foreach ($rows as $row) {
            if ($row->getSubjectId() === $subjectId && $row->getOperation() === $operation) {
                return $row;
            }
        }
        self::fail(sprintf('No row of subject "%s" and operation "%s".', $subjectId, $operation));
    }

    private function readBreakdown(AbstractApiUsageHourly $row): ApiUsageBreakdown
    {
        $breakdown = self::getContainer()->get(Serializer::class)->fromArray($row->getBreakdown(), ApiUsageBreakdown::class);
        self::assertInstanceOf(ApiUsageBreakdown::class, $breakdown);

        return $breakdown;
    }

    /**
     * @param list<ApiUsageValueCount> $valueCounts
     *
     * @return list<array{string|null, int}>
     */
    private function toPairs(array $valueCounts): array
    {
        return array_map(static fn (ApiUsageValueCount $valueCount): array => [$valueCount->value, $valueCount->count], $valueCounts);
    }

    private function persistRow(DateTimeImmutable $hour): ?int
    {
        $row = new ApiUsageHourly()
            ->setHour($hour)
            ->setLastSeenAt($hour)
            ->setSubjectId(self::USER_ID)
            ->setCalls(1);
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $row->getId();
    }

    private function createOtherLock(): LockInterface
    {
        return new LockFactory(new RedisStore($this->getTestRedis()))
            ->createLock(self::LOCK_KEY);
    }

    private function getTestRedis(): Redis
    {
        $redis = self::getContainer()->get('TestRedis');
        self::assertInstanceOf(Redis::class, $redis);

        return $redis;
    }

    private function createConnection(string $name): McpConnection
    {
        return new McpConnection(authMethod: McpAuthMethod::PersonalAccessToken, id: self::CONNECTION_ID, clientId: null, clientName: $name);
    }

    private function createToolCall(
        DateTimeImmutable $datetime,
        ?McpConnection $connection = null,
        bool $write = false,
        ?int $durationMs = null,
        ?int $responseBytes = null,
        ?string $ip = null,
        ApiLogOutcome $outcome = ApiLogOutcome::Ok,
    ): ApiLog {
        $apiLog = $this->createApiLog(
            datetime: $datetime,
            outcome: $outcome,
            userId: self::USER_ID,
            connection: $connection ?? $this->createConnection('Token'),
        );
        $apiLog->operation = self::TOOL_A;
        $apiLog->write = $write;
        $apiLog->durationMs = $durationMs;
        $apiLog->responseBytes = $responseBytes;
        $apiLog->ip = $ip;

        return $apiLog;
    }

    private function createConfirmation(DateTimeImmutable $datetime, McpConnection $connection): ApiLog
    {
        $apiLog = $this->createApiLog(
            datetime: $datetime,
            event: ApiLogEvent::Confirmation,
            outcome: ApiLogOutcome::Confirmation,
            userId: self::USER_ID,
            connection: $connection,
        );
        $apiLog->operation = self::TOOL_A;
        $apiLog->write = true;
        $apiLog->durationMs = 99;

        return $apiLog;
    }

    private function createAuthFailure(DateTimeImmutable $datetime, string $reason): ApiLog
    {
        $apiLog = $this->createApiLog(datetime: $datetime, event: ApiLogEvent::AuthFailure, outcome: ApiLogOutcome::Unauthenticated);
        $apiLog->failureReason = $reason;

        return $apiLog;
    }

    private function createConnectionEvent(DateTimeImmutable $datetime, McpConnection $connection): ApiLog
    {
        $apiLog = $this->createApiLog(datetime: $datetime, event: ApiLogEvent::Connection, userId: self::USER_ID, connection: $connection);
        $apiLog->operation = ApiLogConnectionOperation::Created->value;

        return $apiLog;
    }

    /**
     * @return list<ApiLog>
     */
    private function createBreakdownRecords(DateTimeImmutable $datetime): array
    {
        $userAgents = [
            'claude-code/2.1', 'claude-code/2.2', 'claude-code/2.3', 'curl/8', 'curl/8', 'python-requests/2.32',
            'Go-http-client 1.1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'okhttp/4', null, null, null,
        ];
        $countries = ['AA', 'AA', 'AB', 'AC', 'AD', 'AE', 'AF', 'AG', 'AH', 'AI', 'AJ', 'AK'];
        $apiLogs = [];
        foreach ($userAgents as $index => $userAgent) {
            $apiLog = $this->createApiLog(datetime: $datetime->modify(sprintf('+%d seconds', $index)), userId: self::OTHER_USER_ID);
            $apiLog->operation = self::TOOL_B;
            $apiLog->userAgent = $userAgent;
            $apiLog->country = $countries[$index];
            $apiLog->asn = 0 === $index ? 13_335 : null;
            $apiLogs[] = $apiLog;
        }

        return $apiLogs;
    }
}
