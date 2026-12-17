<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Messenger\Handler;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Messenger\Message\ApiLogMessage;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

final readonly class ApiLogMessageHandler
{
    private const int DUPLICATE_KEY_ERROR_CODE = 11_000;

    public function __construct(
        private Collection $apiLogCollection,
    ) {
    }

    public function __invoke(ApiLogMessage $message): void
    {
        try {
            $this->apiLogCollection->insertOne(ApiLog::createDocument($message->id, $message->record));
        } catch (BulkWriteException $exception) {
            // Pub/Sub delivers a message again when its acknowledgement got lost; the record is already written.
            if ($this->isDuplicateKey($exception)) {
                return;
            }

            throw $exception;
        }
    }

    private function isDuplicateKey(BulkWriteException $exception): bool
    {
        $writeErrors = $exception->getWriteResult()->getWriteErrors();
        if (empty($writeErrors)) {
            return false;
        }
        foreach ($writeErrors as $writeError) {
            if (self::DUPLICATE_KEY_ERROR_CODE !== $writeError->getCode()) {
                return false;
            }
        }

        return true;
    }
}
