<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Messenger\Handler;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Messenger\Handler\ApiLogMessageHandler;
use AnzuSystems\CommonBundle\Messenger\Message\ApiLogMessage;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use DateTimeImmutable;
use MongoDB\BSON\UTCDateTime;

final class ApiLogMessageHandlerTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string UNKNOWN_FIELD = 'fieldOfANewerRelease';

    protected function setUp(): void
    {
        $this->clearApiLogs();
    }

    public function testRepeatedMessageWritesOneDocument(): void
    {
        $apiLog = $this->createApiLog(datetime: new DateTimeImmutable(), event: ApiLogEvent::AccessDenied);
        $handler = self::getContainer()->get(ApiLogMessageHandler::class);
        $message = new ApiLogMessage(id: $apiLog->id, record: $apiLog->toRecord());

        $handler($message);
        $handler($message);

        $documents = $this->findApiLogDocuments();
        self::assertCount(1, $documents);
        self::assertSame($apiLog->id, (string) $documents[0][ApiLog::FIELD_ID]);
        self::assertInstanceOf(UTCDateTime::class, $documents[0][ApiLog::FIELD_DATETIME]);
        self::assertSame(
            $apiLog->datetime->format('Y-m-d\TH:i:s.v'),
            $documents[0][ApiLog::FIELD_DATETIME]->toDateTime()->format('Y-m-d\TH:i:s.v'),
        );
    }

    public function testFieldUnknownToThisReleaseIsWritten(): void
    {
        $apiLog = $this->createApiLog(datetime: new DateTimeImmutable());

        self::getContainer()->get(ApiLogMessageHandler::class)(new ApiLogMessage(
            id: $apiLog->id,
            record: [...$apiLog->toRecord(), self::UNKNOWN_FIELD => 1],
        ));

        self::assertSame(1, $this->findApiLogDocuments()[0][self::UNKNOWN_FIELD]);
    }
}
