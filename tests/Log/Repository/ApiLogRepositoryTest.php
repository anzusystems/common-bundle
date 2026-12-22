<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Repository;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Repository\ApiLogRepository;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use DateTimeImmutable;

final class ApiLogRepositoryTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string MINUTE_AGO = '-1 minute';
    private const string CONTEXT_ID = 'context-of-one-second';
    private const string OBJECT_ID_FORMAT_OF_SECOND = '%08x%016x';

    protected function setUp(): void
    {
        $this->clearApiLogs();
    }

    public function testLimitedToolCallsOfAContextAreTheNewestWithinOneSecond(): void
    {
        $second = new DateTimeImmutable(new DateTimeImmutable(self::MINUTE_AGO)->format(DATE_ATOM));
        $oldest = $this->createToolCall(datetime: $second->modify('+100 milliseconds'), idSuffix: 3);
        $middle = $this->createToolCall(datetime: $second->modify('+200 milliseconds'), idSuffix: 1);
        $newest = $this->createToolCall(datetime: $second->modify('+300 milliseconds'), idSuffix: 2);
        $this->insertApiLogs($oldest, $middle, $newest);

        $apiLogs = self::getContainer()->get(ApiLogRepository::class)
            ->findAllToolCallsByContextId(contextId: self::CONTEXT_ID, from: $second, limit: 2);

        self::assertSame(
            [$newest->id, $middle->id],
            $apiLogs->map(static fn (ApiLog $apiLog): string => $apiLog->id)->getValues(),
        );
    }

    public function testToolCallWithAnIdOlderThanTheStartOfThePeriodIsFound(): void
    {
        $from = new DateTimeImmutable(self::MINUTE_AGO);
        $apiLog = $this->createApiLog(datetime: $from->modify('+1 millisecond'), contextId: self::CONTEXT_ID, idDatetime: $from->modify('-1 second'));
        $this->insertApiLogs($apiLog);

        $apiLogs = self::getContainer()->get(ApiLogRepository::class)
            ->findAllToolCallsByContextId(contextId: self::CONTEXT_ID, from: $from, limit: 2);

        self::assertSame([$apiLog->id], $apiLogs->map(static fn (ApiLog $apiLog): string => $apiLog->id)->getValues());
    }

    private function createToolCall(DateTimeImmutable $datetime, int $idSuffix): ApiLog
    {
        return new ApiLog(
            id: sprintf(self::OBJECT_ID_FORMAT_OF_SECOND, $datetime->getTimestamp(), $idSuffix),
            datetime: $datetime,
            channel: ApiLogChannel::Mcp,
            event: ApiLogEvent::ToolCall,
            outcome: ApiLogOutcome::Ok,
            contextId: self::CONTEXT_ID,
        );
    }
}
