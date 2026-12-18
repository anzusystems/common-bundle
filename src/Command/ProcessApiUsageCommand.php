<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Command;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Facade\ApiUsageProcessFacade;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageProcessResult;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\Contracts\AnzuApp;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'anzu:api-usage:process',
    description: 'Recompute the hourly API usage summary from the API log.',
)]
final class ProcessApiUsageCommand extends Command
{
    public const string ERROR_YESTERDAY_WITH_RANGE = 'Use --yesterday or --from and --to, not both.';
    public const string ERROR_INVALID_RANGE = 'Both --from and --to must be UTC days YYYY-MM-DD, --to not before --from and not after today, --from not before the first day the API log still holds whole.';
    public const string LOG_LOCKED = 'API usage process skipped: another run holds the lock.';

    private const string DAY_FORMAT = 'Y-m-d';
    private const string TIMEZONE_UTC = 'UTC';

    public function __construct(
        private readonly ApiUsageProcessFacade $apiUsageProcessFacade,
        private readonly LoggerInterface $appLogger,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Recompute the whole previous UTC day.')]
        bool $yesterday = false,
        #[Option(description: 'First UTC day to recompute, YYYY-MM-DD.')]
        ?string $from = null,
        #[Option(description: 'Last UTC day to recompute, YYYY-MM-DD, inclusive.')]
        ?string $to = null,
    ): int {
        AnzuApp::throwOnReadOnlyMode();
        $hasRange = is_string($from) || is_string($to);
        if ($yesterday && $hasRange) {
            $io->error(self::ERROR_YESTERDAY_WITH_RANGE);

            return Command::INVALID;
        }
        if ($yesterday) {
            $result = $this->apiUsageProcessFacade->processYesterday();

            return $this->finish(io: $io, result: $result, failOnLocked: true, successMessage: sprintf(
                'Recomputed %d hourly API usage rows, deleted %d expired rows.',
                $result->hourlyRows,
                $result->deletedRows,
            ));
        }
        if (false === $hasRange) {
            $result = $this->apiUsageProcessFacade->processRecentHours();

            return $this->finish(io: $io, result: $result, failOnLocked: false, successMessage: $this->createRecomputedMessage($result));
        }
        $firstDay = $this->createDay($from);
        $lastDay = $this->createDay($to);
        if (null === $firstDay || null === $lastDay || false === $this->isRangeInApiLog(firstDay: $firstDay, lastDay: $lastDay)) {
            $io->error(self::ERROR_INVALID_RANGE);

            return Command::INVALID;
        }
        $result = $this->apiUsageProcessFacade->processDays(firstDay: $firstDay, lastDay: $lastDay);

        return $this->finish(io: $io, result: $result, failOnLocked: true, successMessage: $this->createRecomputedMessage($result));
    }

    private function finish(SymfonyStyle $io, ApiUsageProcessResult $result, bool $failOnLocked, string $successMessage): int
    {
        if ($result->locked) {
            $this->appLogger->warning(self::LOG_LOCKED);
            $io->warning(self::LOG_LOCKED);

            return $failOnLocked ? Command::FAILURE : Command::SUCCESS;
        }
        $io->success($successMessage);

        return Command::SUCCESS;
    }

    private function createRecomputedMessage(ApiUsageProcessResult $result): string
    {
        return sprintf('Recomputed %d hourly API usage rows.', $result->hourlyRows);
    }

    private function createDay(?string $value): ?DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }
        $day = DateTimeImmutable::createFromFormat(format: '!' . self::DAY_FORMAT, datetime: $value, timezone: new DateTimeZone(self::TIMEZONE_UTC));
        if (false === $day || $day->format(self::DAY_FORMAT) !== $value) {
            return null;
        }

        return $day;
    }

    private function isRangeInApiLog(DateTimeImmutable $firstDay, DateTimeImmutable $lastDay): bool
    {
        $today = new DateTimeImmutable('today', new DateTimeZone(self::TIMEZONE_UTC));
        $firstWholeDay = $today->modify(sprintf('-%d days', ApiLog::RETENTION_DAYS - 1));

        return $firstDay >= $firstWholeDay && $lastDay >= $firstDay && $lastDay <= $today;
    }
}
