<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\RateLimiter;

use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class ApiLogRecordLimiter
{
    public function __construct(
        private ?RateLimiterFactoryInterface $rateLimiterFactory = null,
    ) {
    }

    public function isAccepted(string $key): bool
    {
        if (null === $this->rateLimiterFactory) {
            return true;
        }
        try {
            return $this->rateLimiterFactory->create($key)->consume()->isAccepted();
        } catch (LockAcquiringException|LockReleasingException) {
            // The limit only guards the log; an unavailable lock must not drop the record.
            return true;
        }
    }
}
