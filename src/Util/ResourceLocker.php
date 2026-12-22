<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Util;

use AnzuSystems\CommonBundle\Exception\ResourceLockedException;
use AnzuSystems\Contracts\Entity\Interfaces\BaseIdentifiableInterface;
use Doctrine\ORM\EntityManagerInterface;
use Redis;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\RedisStore;

final class ResourceLocker
{
    public const string REDIS_LOCK_PREFIX = 'res_lock_';
    public const float DEFAULT_TTL = 60.0;

    /**
     * @var array<string, LockInterface>
     */
    private array $locks = [];
    private ?RedisStore $redisStore = null;
    private ?LockFactory $lockFactory = null;

    public function __construct(
        private readonly Redis $appRedis,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * A name this process still holds is not locked again, because a second lock would wait for its own TTL; its TTL
     * is set to $ttl again instead. One unLock() then releases it for every caller in this process.
     */
    public function lock(BaseIdentifiableInterface|string $resource, bool $blocking = true, float $ttl = self::DEFAULT_TTL): bool
    {
        $lockName = $this->getLockName($resource);
        $held = $this->locks[$lockName] ?? null;
        if (null !== $held) {
            try {
                $held->refresh($ttl);

                return true;
            } catch (LockConflictedException) {
                unset($this->locks[$lockName]);
            }
        }

        $lock = $this->createLock($resource, $ttl);
        $acquired = $lock->acquire();
        $resourceDirty = false;
        if (false === $acquired) {
            if (false === $blocking) {
                throw new ResourceLockedException(ResourceLockedException::ERROR_MESSAGE);
            }
            $acquired = $lock->acquire(true);
            $resourceDirty = true;
        }
        if ($resourceDirty && $resource instanceof BaseIdentifiableInterface) {
            $this->entityManager->refresh($resource);
        }
        $this->locks[$lockName] = $lock;

        return $acquired;
    }

    public function unLock(BaseIdentifiableInterface|string $resource): void
    {
        $lockName = $this->getLockName($resource);
        if (array_key_exists($lockName, $this->locks)) {
            $this->locks[$lockName]->release();
            unset($this->locks[$lockName]);
        }
    }

    public function unlockAll(): void
    {
        foreach ($this->locks as $lockName => $lock) {
            $lock->release();
            unset($this->locks[$lockName]);
        }
    }

    private function getLockName(BaseIdentifiableInterface|string $resource): string
    {
        if ($resource instanceof BaseIdentifiableInterface) {
            return self::REDIS_LOCK_PREFIX . $resource::getResourceName() . '_' . ((string) $resource->getId());
        }

        return self::REDIS_LOCK_PREFIX . $resource;
    }

    private function createLock(BaseIdentifiableInterface|string $resource, float $ttl): LockInterface
    {
        return $this->getLockFactory()
            ->createLock($this->getLockName($resource), $ttl);
    }

    private function getRedisStore(): RedisStore
    {
        if (null === $this->redisStore) {
            $this->redisStore = new RedisStore($this->appRedis);
        }

        return $this->redisStore;
    }

    private function getLockFactory(): LockFactory
    {
        if (null === $this->lockFactory) {
            $this->lockFactory = new LockFactory($this->getRedisStore());
        }

        return $this->lockFactory;
    }
}
