<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Util;

use AnzuSystems\CommonBundle\Exception\ResourceLockedException;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Util\ResourceLocker;
use Redis;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

final class ResourceLockerTest extends AnzuKernelTestCase
{
    private const string RESOURCE = 'resource_locker_test';
    private const float GIVEN_TTL = 1_800.0;
    private const int MILLISECONDS_IN_SECOND = 1_000;
    private const int TOLERANCE_MILLISECONDS = 5_000;

    private ResourceLocker $resourceLocker;
    private Redis $redis;

    protected function setUp(): void
    {
        $this->resourceLocker = static::getContainer()->get(ResourceLocker::class . '.test');
        $this->redis = static::getContainer()->get('TestRedis');
    }

    protected function tearDown(): void
    {
        $this->resourceLocker->unLock(self::RESOURCE);
    }

    public function testLockWithoutTtlExpiresAfterDefaultTtl(): void
    {
        $this->resourceLocker->lock(self::RESOURCE, blocking: false);

        $this->assertRemainingTtl(ResourceLocker::DEFAULT_TTL);
    }

    public function testLockExpiresAfterGivenTtl(): void
    {
        $this->resourceLocker->lock(resource: self::RESOURCE, blocking: false, ttl: self::GIVEN_TTL);

        $this->assertRemainingTtl(self::GIVEN_TTL);
    }

    public function testLockOfANameThisProcessHoldsReturnsWithoutWaiting(): void
    {
        $this->resourceLocker->lock(self::RESOURCE, blocking: false);

        self::assertTrue($this->resourceLocker->lock(self::RESOURCE, blocking: false));
        $this->resourceLocker->unLock(self::RESOURCE);
        self::assertSame(0, $this->redis->exists(ResourceLocker::REDIS_LOCK_PREFIX . self::RESOURCE));
    }

    public function testLockOfANameThisProcessHoldsSetsTheGivenTtlAgain(): void
    {
        $this->resourceLocker->lock(self::RESOURCE, blocking: false);

        $this->resourceLocker->lock(resource: self::RESOURCE, blocking: false, ttl: self::GIVEN_TTL);

        $this->assertRemainingTtl(self::GIVEN_TTL);
    }

    public function testLockOfANameWhoseHeldLockExpiredMeanwhileTakesItAgain(): void
    {
        $this->resourceLocker->lock(self::RESOURCE, blocking: false);
        $this->redis->del(ResourceLocker::REDIS_LOCK_PREFIX . self::RESOURCE);

        self::assertTrue($this->resourceLocker->lock(self::RESOURCE, blocking: false));
        $this->assertRemainingTtl(ResourceLocker::DEFAULT_TTL);
    }

    public function testLockOfANameAnotherProcessHoldsIsRefusedWithoutWaiting(): void
    {
        $otherLock = new LockFactory(new RedisStore($this->redis))
            ->createLock(ResourceLocker::REDIS_LOCK_PREFIX . self::RESOURCE);
        $otherLock->acquire();

        try {
            $this->resourceLocker->lock(self::RESOURCE, blocking: false);
            self::fail('The lock must be refused.');
        } catch (ResourceLockedException $exception) {
            self::assertSame(ResourceLockedException::ERROR_MESSAGE, $exception->getMessage());
        } finally {
            $otherLock->release();
        }
    }

    private function assertRemainingTtl(float $ttl): void
    {
        $remaining = $this->redis->pttl(ResourceLocker::REDIS_LOCK_PREFIX . self::RESOURCE);
        $expected = (int) ($ttl * self::MILLISECONDS_IN_SECOND);

        self::assertLessThanOrEqual($expected, $remaining);
        self::assertGreaterThan($expected - self::TOLERANCE_MILLISECONDS, $remaining);
    }
}
