<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Command;

use AnzuSystems\CommonBundle\Command\CreateApiLogCollectionCommand;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use MongoDB\Database;
use MongoDB\Model\IndexInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CreateApiLogCollectionCommandTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string COLLECTION = 'apiLogsCommandTest';
    private const int OTHER_TTL_SECONDS = 60;
    private const string EXPIRE_AFTER_SECONDS = 'expireAfterSeconds';

    private Database $database;

    protected function setUp(): void
    {
        $this->database = $this->getApiLogDatabase();
        $this->database->dropCollection(self::COLLECTION);
    }

    protected function tearDown(): void
    {
        $this->database->dropCollection(self::COLLECTION);
    }

    public function testFirstRunCreatesTheCollectionAndItsIndexes(): void
    {
        $tester = $this->executeCommand();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString(sprintf('Created collection "%s".', self::COLLECTION), $tester->getDisplay());
        $indexes = $this->listIndexes();
        self::assertSame(
            [
                [ApiLog::FIELD_ID => 1],
                [ApiLog::FIELD_DATETIME => 1],
                [ApiLog::FIELD_USER_ID => 1, ApiLog::FIELD_ID => -1],
                [ApiLog::FIELD_CREDENTIAL_TYPE => 1, ApiLog::FIELD_CREDENTIAL_ID => 1, ApiLog::FIELD_ID => -1],
                [ApiLog::FIELD_CONTEXT_ID => 1],
                [ApiLog::FIELD_IP => 1, ApiLog::FIELD_ID => -1],
                [ApiLog::FIELD_DATETIME => -1],
            ],
            array_map(static fn (IndexInfo $index): array => $index->getKey(), $indexes),
        );
        self::assertSame(CreateApiLogCollectionCommand::TTL_SECONDS, $indexes[1][self::EXPIRE_AFTER_SECONDS]);
        self::assertSame(2_678_400, CreateApiLogCollectionCommand::TTL_SECONDS);
        self::assertSame([ApiLog::FIELD_EVENT => ApiLogEvent::AuthFailure->value], (array) $indexes[6]['partialFilterExpression']);
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->executeCommand();
        $indexes = $this->listIndexes();

        $tester = $this->executeCommand();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('All indexes already exist.', $tester->getDisplay());
        self::assertStringContainsString('already exists', $tester->getDisplay());
        self::assertEquals($indexes, $this->listIndexes());
    }

    public function testTtlIndexWithAnotherValueIsChanged(): void
    {
        $this->database->createCollection(self::COLLECTION);
        $this->database->selectCollection(self::COLLECTION)
            ->createIndex([ApiLog::FIELD_DATETIME => 1], [self::EXPIRE_AFTER_SECONDS => self::OTHER_TTL_SECONDS]);

        $tester = $this->executeCommand();

        self::assertStringContainsString('Changed TTL index', $tester->getDisplay());
        self::assertSame(CreateApiLogCollectionCommand::TTL_SECONDS, $this->listIndexes()[1][self::EXPIRE_AFTER_SECONDS]);
    }

    private function executeCommand(): CommandTester
    {
        $tester = new CommandTester(new CreateApiLogCollectionCommand(
            apiLogDatabase: $this->database,
            apiLogCollectionName: self::COLLECTION,
        ));
        $tester->execute([]);

        return $tester;
    }

    /**
     * @return list<IndexInfo>
     */
    private function listIndexes(): array
    {
        return iterator_to_array($this->database->selectCollection(self::COLLECTION)->listIndexes(), preserve_keys: false);
    }
}
