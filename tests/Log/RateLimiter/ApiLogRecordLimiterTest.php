<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\RateLimiter;

use AnzuSystems\CommonBundle\Log\RateLimiter\ApiLogRecordLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Throwable;

final class ApiLogRecordLimiterTest extends TestCase
{
    private const string KEY = 'accessDenied:7';
    private const string OTHER_KEY = 'accessDenied:8';

    public function testWithoutRateLimiterEveryRecordIsAccepted(): void
    {
        $limiter = new ApiLogRecordLimiter();

        self::assertSame(
            [true, true, true],
            [$limiter->isAccepted(self::KEY), $limiter->isAccepted(self::KEY), $limiter->isAccepted(self::KEY)],
        );
    }

    public function testRateLimiterLimitsTheRecordsPerKey(): void
    {
        $limiter = new ApiLogRecordLimiter(new RateLimiterFactory(
            ['id' => 'api_log_record', 'policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 hour'],
            new InMemoryStorage(),
        ));

        self::assertSame(
            [true, true, false, true],
            [
                $limiter->isAccepted(self::KEY),
                $limiter->isAccepted(self::KEY),
                $limiter->isAccepted(self::KEY),
                $limiter->isAccepted(self::OTHER_KEY),
            ],
        );
    }

    /**
     * @dataProvider lockErrorProvider
     */
    public function testUnavailableLockOfTheRateLimiterAcceptsTheRecord(Throwable $lockError): void
    {
        $limiter = new ApiLogRecordLimiter(self::createFailingRateLimiterFactory($lockError));

        self::assertTrue($limiter->isAccepted(self::KEY));
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function lockErrorProvider(): array
    {
        return [
            'lock not acquired' => [new LockAcquiringException()],
            'lock not released' => [new LockReleasingException()],
        ];
    }

    private static function createFailingRateLimiterFactory(Throwable $lockError): RateLimiterFactoryInterface
    {
        return new readonly class($lockError) implements RateLimiterFactoryInterface {
            public function __construct(
                private Throwable $lockError,
            ) {
            }

            public function create(?string $key = null): LimiterInterface
            {
                return new readonly class($this->lockError) implements LimiterInterface {
                    public function __construct(
                        private Throwable $lockError,
                    ) {
                    }

                    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
                    {
                        throw $this->lockError;
                    }

                    public function consume(int $tokens = 1): RateLimit
                    {
                        throw $this->lockError;
                    }

                    public function reset(): void
                    {
                    }
                };
            }
        };
    }
}
