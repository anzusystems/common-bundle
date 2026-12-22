<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Log;

use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Log\Model\ApiLogSubject;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Messenger\Handler\ApiLogMessageHandler;
use AnzuSystems\CommonBundle\Messenger\Message\ApiLogMessage;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use DateTimeImmutable;
use MongoDB\Collection;
use MongoDB\Database;

trait ApiLogTestTrait
{
    private const string API_LOG_DATABASE = 'anzu_mongo_api_log_database';
    private const string API_LOG_COLLECTION = 'anzu_mongo_api_log_collection';
    private const string OBJECT_ID_FORMAT = '%08x%s';

    private function createApiLog(
        DateTimeImmutable $datetime,
        ApiLogEvent $event = ApiLogEvent::ToolCall,
        ApiLogOutcome $outcome = ApiLogOutcome::Ok,
        ?int $userId = null,
        ?McpConnection $connection = null,
        ApiLogChannel $channel = ApiLogChannel::Mcp,
        ?string $contextId = null,
        ?DateTimeImmutable $idDatetime = null,
    ): ApiLog {
        $apiLog = new ApiLog(
            id: sprintf(self::OBJECT_ID_FORMAT, ($idDatetime ?? $datetime)->getTimestamp(), random_bytes(8) |> bin2hex(...)),
            datetime: $datetime,
            channel: $channel,
            event: $event,
            outcome: $outcome,
            contextId: $contextId ?? uuid_create(),
        );
        $apiLog->userId = $userId;
        if (is_int($userId)) {
            $apiLog->subject = new ApiLogSubject(type: ApiLogSubjectType::User, id: $userId);
        }
        if ($connection instanceof McpConnection) {
            $apiLog->credential = ApiLogCredential::createFromConnection($connection);
        }

        return $apiLog;
    }

    private function insertApiLogs(ApiLog ...$apiLogs): void
    {
        $handler = self::getContainer()->get(ApiLogMessageHandler::class);
        foreach ($apiLogs as $apiLog) {
            $handler(new ApiLogMessage(id: $apiLog->id, record: $apiLog->toRecord()));
        }
    }

    private function clearApiLogs(): void
    {
        $this->getApiLogCollection()->deleteMany([]);
    }

    private function getApiLogDatabase(): Database
    {
        $database = self::getContainer()->get(self::API_LOG_DATABASE);
        self::assertInstanceOf(Database::class, $database);

        return $database;
    }

    private function getApiLogCollection(): Collection
    {
        $collection = self::getContainer()->get(self::API_LOG_COLLECTION);
        self::assertInstanceOf(Collection::class, $collection);

        return $collection;
    }

    /**
     * @phpstan-impure
     *
     * @return list<array<string, mixed>>
     */
    private function findApiLogDocuments(): array
    {
        return $this->getApiLogCollection()
            ->find([], ['sort' => [ApiLog::FIELD_ID => MongoHelper::SORT_ASC], 'typeMap' => MongoHelper::RAW_ARRAY_TYPE_MAP])
            ->toArray();
    }
}
