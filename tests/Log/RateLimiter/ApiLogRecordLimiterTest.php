<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\RateLimiter;

use AnzuSystems\CommonBundle\Log\RateLimiter\ApiLogRecordLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;
use Throwable;

final class ApiLogRecordLimiterTest extends TestCase
{
    private const string KEY = 'accessDenied:7';

    public function testUnavailableLockOfTheRateLimiterAcceptsTheRecord(): void
    {
        $limiter = new ApiLogRecordLimiter($this->createFailingRateLimiterFactory(new LockAcquiringException()));

        self::assertTrue($limiter->isAccepted(self::KEY));
    }

    private function createFailingRateLimiterFactory(Throwable $lockError): RateLimiterFactoryInterface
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
