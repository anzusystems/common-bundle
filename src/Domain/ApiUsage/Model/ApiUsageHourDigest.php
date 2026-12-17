<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Model;

use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageHourDigest
{
    public function __construct(
        public DateTimeImmutable $hour,
        public int $rows,
        public int $counters,
        public ?DateTimeImmutable $lastSeenAt,
    ) {
    }

    /**
     * @param Collection<int, AbstractApiUsageHourly> $rows rows of $hour
     */
    public static function createFromRows(DateTimeImmutable $hour, Collection $rows): self
    {
        $counters = 0;
        $lastSeenAt = null;
        foreach ($rows as $row) {
            $counters += $row->getCalls() + $row->getWrites() + $row->getConfirmations() + $row->getErrors()
                + $row->getDenied() + $row->getLimited() + $row->getAuthFailures() + $row->getUnknownTokenFailures()
                + $row->getDistinctIps();
            if (null === $lastSeenAt || $row->getLastSeenAt() > $lastSeenAt) {
                $lastSeenAt = $row->getLastSeenAt();
            }
        }

        return new self(hour: $hour, rows: $rows->count(), counters: $counters, lastSeenAt: $lastSeenAt);
    }

    public function equals(self $other): bool
    {
        return $this->hour->getTimestamp() === $other->hour->getTimestamp()
            && $this->rows === $other->rows
            && $this->counters === $other->counters
            && $this->lastSeenAt?->getTimestamp() === $other->lastSeenAt?->getTimestamp();
    }
}
