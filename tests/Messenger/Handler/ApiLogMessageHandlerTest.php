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
use MongoDB\Database;
use MongoDB\Driver\Exception\BulkWriteException;

final class ApiLogMessageHandlerTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string PARAM_FILTER = 'filter';
    private const string UNKNOWN_FIELD = 'fieldOfANewerRelease';
    private const string DATETIME_FORMAT = 'Y-m-d\TH:i:s.v';
    private const string VALIDATED_COLLECTION = 'apiLogsMessageHandlerTest';

    private Database $database;

    protected function setUp(): void
    {
        $this->database = $this->getApiLogDatabase();
        $this->database->dropCollection(self::VALIDATED_COLLECTION);
        $this->clearApiLogs();
    }

    protected function tearDown(): void
    {
        $this->database->dropCollection(self::VALIDATED_COLLECTION);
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
            $apiLog->datetime->format(self::DATETIME_FORMAT),
            $documents[0][ApiLog::FIELD_DATETIME]->toDateTime()->format(self::DATETIME_FORMAT),
        );
    }

    /**
     * @dataProvider unstorableParamsProvider
     *
     * @param array<array-key, mixed> $params
     * @param array<array-key, mixed> $expectedParams
     */
    public function testParamsMongoWouldRefuseAreWrittenInAStorableForm(array $params, array $expectedParams): void
    {
        $apiLog = $this->createApiLog(datetime: new DateTimeImmutable());
        $apiLog->params = $params;

        $this->insertApiLogs($apiLog);

        self::assertSame($expectedParams, $this->findApiLogDocuments()[0][ApiLog::FIELD_PARAMS]);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, array<array-key, mixed>}>
     */
    public static function unstorableParamsProvider(): array
    {
        $deepestParams = self::createNestedParams(ApiLog::PARAMS_MAX_DEPTH);
        $tooDeepParams = self::createNestedParams(ApiLog::PARAMS_MAX_DEPTH + 1);

        return [
            'null byte in a nested key next to the key without it' => [[self::PARAM_FILTER => ["\0" => 1, 'a' => 2, "a\0" => 3]], [self::PARAM_FILTER => ["\u{FFFD}" => 1, 'a' => 2, "a\u{FFFD}" => 3]]],
            'nested empty key' => [[self::PARAM_FILTER => ['' => 1, 'a' => 2]], [self::PARAM_FILTER => ["\u{FFFD}" => 1, 'a' => 2]]],
            'infinite numbers' => [['limit' => INF, 'range' => ['min' => -INF, 'max' => 1.5]], ['limit' => 'INF', 'range' => ['min' => '-INF', 'max' => 1.5]]],
            'too deep nesting' => [$tooDeepParams, [ApiLog::PARAMS_TRUNCATED_KEY => json_encode($tooDeepParams, JSON_THROW_ON_ERROR) |> strlen(...)]],
        ];
    }

    public function testOtherWriteErrorThanARepeatedMessageIsThrown(): void
    {
        $this->database->createCollection(self::VALIDATED_COLLECTION, [
            'validator' => [
                self::UNKNOWN_FIELD => [
                    '$exists' => true,
                ],
            ],
        ]);
        $apiLog = $this->createApiLog(datetime: new DateTimeImmutable());
        $handler = new ApiLogMessageHandler($this->database->selectCollection(self::VALIDATED_COLLECTION));

        $this->expectException(BulkWriteException::class);

        $handler(new ApiLogMessage(id: $apiLog->id, record: $apiLog->toRecord()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function createNestedParams(int $levels): array
    {
        $params = [];
        for ($level = 1; $level < $levels; ++$level) {
            $params = ['child' => $params];
        }

        return $params;
    }
}
