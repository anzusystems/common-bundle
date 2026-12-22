<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageHourDigest;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Entity\ApiUsageHourly;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;

final class ApiUsageHourDigestTest extends AnzuKernelTestCase
{
    private const string HOUR = '2026-11-10 05:00:00';
    private const string TIMEZONE_UTC = 'UTC';
    private const int ALL_COUNTERS = 1_023;

    public function testDigestOfTheRowsEqualsTheDigestOfTheDatabase(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->createQueryBuilder()
            ->delete(ApiUsageHourly::class, 'row')
            ->getQuery()
            ->execute();
        $repository = $entityManager->getRepository(ApiUsageHourly::class);
        self::assertInstanceOf(ApiUsageHourlyRepository::class, $repository);
        $hour = new DateTimeImmutable(self::HOUR, new DateTimeZone(self::TIMEZONE_UTC));
        $row = new ApiUsageHourly()
            ->setHour($hour)
            ->setChannel(ApiLogChannel::Mcp)
            ->setCalls(1)
            ->setWrites(2)
            ->setConfirmations(4)
            ->setErrors(8)
            ->setDenied(16)
            ->setLimited(32)
            ->setAuthFailures(64)
            ->setUnknownTokenFailures(128)
            ->setExpiredTokenFailures(256)
            ->setDistinctIps(512)
            ->setLastSeenAt($hour->modify('+10 minutes'));
        /** @var Collection<int, AbstractApiUsageHourly> $rows */
        $rows = new ArrayCollection([$row]);
        $repository->insertAll($rows);

        $databaseDigest = $repository->findAllHourDigestsByHourRange(from: $hour, until: $hour->modify('+1 hour'))->first();

        self::assertInstanceOf(ApiUsageHourDigest::class, $databaseDigest);
        self::assertSame(self::ALL_COUNTERS, $databaseDigest->counters);
        self::assertTrue(ApiUsageHourDigest::createFromRows(hour: $hour, rows: $rows)->equals($databaseDigest));
    }

    /**
     * @dataProvider differentDigestProvider
     */
    public function testDigestThatDiffersInOneValueIsNotEqual(ApiUsageHourDigest $different): void
    {
        self::assertTrue(self::createDigest()->equals(self::createDigest()));
        self::assertFalse(self::createDigest()->equals($different));
    }

    /**
     * @return array<string, array{ApiUsageHourDigest}>
     */
    public static function differentDigestProvider(): array
    {
        return [
            'rows' => [self::createDigest(rows: 2)],
            'counters' => [self::createDigest(counters: 6)],
            'last seen at' => [self::createDigest(lastSeenAt: '2026-11-10 05:11:00')],
        ];
    }

    private static function createDigest(int $rows = 1, int $counters = 5, string $lastSeenAt = '2026-11-10 05:10:00'): ApiUsageHourDigest
    {
        $timezone = new DateTimeZone(self::TIMEZONE_UTC);

        return new ApiUsageHourDigest(
            hour: new DateTimeImmutable(self::HOUR, $timezone),
            rows: $rows,
            counters: $counters,
            lastSeenAt: new DateTimeImmutable($lastSeenAt, $timezone),
        );
    }
}
