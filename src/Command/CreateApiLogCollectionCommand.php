<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Command;

use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use MongoDB\Database;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Model\IndexInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'anzu:api-log:create-collection',
    description: 'Create the MongoDB collection of the API log and its indexes.',
)]
final class CreateApiLogCollectionCommand extends Command
{
    public const int TTL_SECONDS = ApiLog::RETENTION_DAYS * self::SECONDS_PER_DAY;

    private const int SECONDS_PER_DAY = 86_400;
    private const string EXPIRE_AFTER_SECONDS = 'expireAfterSeconds';
    private const string INDEX_KEY = 'key';
    private const string PARTIAL_FILTER_EXPRESSION = 'partialFilterExpression';
    private const array TTL_KEY = [ApiLog::FIELD_DATETIME => MongoHelper::SORT_ASC];

    public function __construct(
        private readonly Database $apiLogDatabase,
        private readonly string $apiLogCollectionName,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->createCollection($io);
        $this->createTtlIndex($io);
        $this->createIndexes($io);

        return Command::SUCCESS;
    }

    private function createCollection(SymfonyStyle $io): void
    {
        if ($this->existsCollection()) {
            $this->reportExistingCollection($io);

            return;
        }
        try {
            $this->apiLogDatabase->createCollection($this->apiLogCollectionName);
        } catch (CommandException $exception) {
            if (MongoHelper::NAMESPACE_EXISTS_ERROR_CODE !== $exception->getCode()) {
                throw $exception;
            }
            $this->reportExistingCollection($io);

            return;
        }
        $io->writeln(sprintf('Created collection "%s".', $this->apiLogCollectionName));
    }

    private function reportExistingCollection(SymfonyStyle $io): void
    {
        $io->writeln(sprintf('Collection "%s" already exists.', $this->apiLogCollectionName));
    }

    private function createTtlIndex(SymfonyStyle $io): void
    {
        $ttlIndex = $this->findIndexByKey(self::TTL_KEY);
        if (null === $ttlIndex) {
            $name = $this->apiLogDatabase->selectCollection($this->apiLogCollectionName)
                ->createIndex(self::TTL_KEY, [self::EXPIRE_AFTER_SECONDS => self::TTL_SECONDS]);
            $io->writeln(sprintf('Created TTL index "%s" (%d seconds).', $name, self::TTL_SECONDS));

            return;
        }
        if (self::TTL_SECONDS === ($ttlIndex[self::EXPIRE_AFTER_SECONDS] ?? null)) {
            $io->writeln(sprintf('TTL index "%s" already exists.', $ttlIndex->getName()));

            return;
        }
        $this->apiLogDatabase->command([
            'collMod' => $this->apiLogCollectionName,
            'index' => [
                'keyPattern' => self::TTL_KEY,
                self::EXPIRE_AFTER_SECONDS => self::TTL_SECONDS,
            ],
        ]);
        $io->writeln(sprintf('Changed TTL index "%s" to %d seconds.', $ttlIndex->getName(), self::TTL_SECONDS));
    }

    private function createIndexes(SymfonyStyle $io): void
    {
        $existingNames = array_map(
            static fn (IndexInfo $index): string => $index->getName(),
            $this->listIndexes(),
        );
        $names = $this->apiLogDatabase->selectCollection($this->apiLogCollectionName)->createIndexes([
            [self::INDEX_KEY => [ApiLog::FIELD_USER_ID => MongoHelper::SORT_ASC, MongoHelper::FIELD_ID => MongoHelper::SORT_DESC]],
            [self::INDEX_KEY => [
                ApiLog::FIELD_CREDENTIAL_TYPE => MongoHelper::SORT_ASC,
                ApiLog::FIELD_CREDENTIAL_ID => MongoHelper::SORT_ASC,
                MongoHelper::FIELD_ID => MongoHelper::SORT_DESC,
            ]],
            [self::INDEX_KEY => [ApiLog::FIELD_CONTEXT_ID => MongoHelper::SORT_ASC]],
            [self::INDEX_KEY => [ApiLog::FIELD_IP => MongoHelper::SORT_ASC, MongoHelper::FIELD_ID => MongoHelper::SORT_DESC]],
            [self::INDEX_KEY => [ApiLog::FIELD_CHANNEL => MongoHelper::SORT_ASC, MongoHelper::FIELD_ID => MongoHelper::SORT_DESC]],
            [
                self::INDEX_KEY => [ApiLog::FIELD_DATETIME => MongoHelper::SORT_DESC],
                self::PARTIAL_FILTER_EXPRESSION => [ApiLog::FIELD_EVENT => ApiLogEvent::AuthFailure->value],
            ],
        ]);
        $createdNames = array_diff($names, $existingNames);
        if (empty($createdNames)) {
            $io->writeln('All indexes already exist.');

            return;
        }
        foreach ($createdNames as $name) {
            $io->writeln(sprintf('Created index "%s".', $name));
        }
    }

    private function existsCollection(): bool
    {
        $names = $this->apiLogDatabase->listCollectionNames(['filter' => ['name' => $this->apiLogCollectionName]]);

        return iterator_count($names) > 0;
    }

    /**
     * @param array<string, int> $key
     */
    private function findIndexByKey(array $key): ?IndexInfo
    {
        foreach ($this->listIndexes() as $index) {
            if ($key === $index->getKey()) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @return list<IndexInfo>
     */
    private function listIndexes(): array
    {
        return iterator_to_array(
            $this->apiLogDatabase->selectCollection($this->apiLogCollectionName)->listIndexes(),
            preserve_keys: false,
        );
    }
}
