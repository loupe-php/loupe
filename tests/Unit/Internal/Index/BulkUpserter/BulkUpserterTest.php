<?php

declare(strict_types=1);

namespace Loupe\Loupe\Tests\Unit\Internal\Index\BulkUpserter;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Loupe\Loupe\Internal\Index\BulkUpserter\BulkUpsertConfig;
use Loupe\Loupe\Internal\Index\BulkUpserter\BulkUpserter;
use Loupe\Loupe\Internal\Index\BulkUpserter\ConflictMode;
use Loupe\Loupe\Logger\InMemoryLogger;
use PHPUnit\Framework\TestCase;

final class BulkUpserterTest extends TestCase
{
    public function testPreservesTypesAndConflictModes(): void
    {
        $connection = $this->createConnection();
        $connection->executeStatement(
            'CREATE TABLE test_values (id INTEGER PRIMARY KEY, boolean_value BOOLEAN, integer_value INTEGER, float_value REAL, numeric_string TEXT, plain_string TEXT, nullable_value TEXT)',
        );

        $columns = ['id', 'boolean_value', 'integer_value', 'float_value', 'numeric_string', 'plain_string', 'nullable_value'];

        $rows = [
            [1, false, 42, 1.25, '123', 'text', null],
            [2, true, -7, -2.5, '001', 'other', null],
        ];

        $insertConfig = BulkUpsertConfig::create('test_values', $columns, $rows, ['id'], ConflictMode::Update)
            ->withReturningColumns(['id', 'plain_string'])
        ;

        $results = (new BulkUpserter($connection, $insertConfig, 999))->execute();

        $this->assertSame([['id' => 1, 'plain_string' => 'text'], ['id' => 2, 'plain_string' => 'other']], $results);

        $storageTypes = $connection->fetchNumeric(
            'SELECT typeof(boolean_value), typeof(integer_value), typeof(float_value), typeof(numeric_string), typeof(plain_string), typeof(nullable_value) FROM test_values WHERE id = 1',
        );

        $this->assertSame(['integer', 'integer', 'real', 'text', 'text', 'null'], $storageTypes);

        $updateConfig = BulkUpsertConfig::create(
            'test_values',
            $columns,
            [[1, true, 84, 2.5, '456', 'updated', null]],
            ['id'],
            ConflictMode::Update,
        );

        (new BulkUpserter($connection, $updateConfig, 999))->execute();

        $updatedRow = $connection->fetchNumeric(
            'SELECT boolean_value, integer_value, float_value, numeric_string, plain_string, nullable_value FROM test_values WHERE id = 1',
        );

        $this->assertSame([1, 84, 2.5, '456', 'updated', null], $updatedRow);

        $ignoreConfig = BulkUpsertConfig::create(
            'test_values',
            $columns,
            [[1, false, 0, 0.0, '0', 'ignored', null]],
            ['id'],
            ConflictMode::Ignore,
        );
        (new BulkUpserter($connection, $ignoreConfig, 999))->execute();
        $this->assertSame('updated', $connection->fetchOne('SELECT plain_string FROM test_values WHERE id = 1'));
    }

    public function testIntegerRowsPreserveStringTypesAtTheParameterLimit(): void
    {
        $connection = $this->createConnection();
        $connection->executeStatement('CREATE TABLE entries (id INTEGER PRIMARY KEY, a, b, flag)');

        $rows = [
            [-1, "it's ?", "it's ?", false],
            [2, '002', '2', true],
            [-1, 'duplicate', 'ignored', true],
        ];

        $config = BulkUpsertConfig::create('entries', ['id', 'a', 'b', 'flag'], $rows, ['id'], ConflictMode::Ignore)
            ->withReturningColumns(['id'])
        ;

        $result = (new BulkUpserter($connection, $config, 4))->execute();
        $this->assertSame([-1, 2], array_column($result, 'id'));

        $this->assertSame(
            [[-1, "it's ?", "it's ?", 0], [2, '002', '2', 1]],
            $connection->fetchAllNumeric('SELECT * FROM entries ORDER BY id'),
        );
    }

    public function testSplitsOnDistinctBindingsAndKeepsMiddlewareActive(): void
    {
        $logger = new InMemoryLogger();

        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($logger)]);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $connection->executeStatement('CREATE TABLE entries (id INTEGER PRIMARY KEY, a, b)');

        $rows = [
            [1, 'same', 'same'],
            [2, 'same', 'same'],
            [3, 'new', 'third'],
            [2 => 'third', 0 => 4],
        ];

        $config = BulkUpsertConfig::create('entries', ['id', 'a', 'b'], $rows, ['id'], ConflictMode::Update);
        (new BulkUpserter($connection, $config, 2))->execute();

        $inserts = array_values(array_filter(
            $logger->getRecords(),
            static fn (array $record): bool => str_starts_with((string) ($record['context']['sql'] ?? ''), 'INSERT INTO entries'),
        ));

        $this->assertCount(2, $inserts);
        $this->assertStringContainsString('VALUES (1,?1,?1),(2,?1,?1)', (string) $inserts[0]['context']['sql']);
        $this->assertStringContainsString('VALUES (3,?1,?2),(4,null,?2)', (string) $inserts[1]['context']['sql']);

        $this->assertSame(
            [[1, 'same', 'same'], [2, 'same', 'same'], [3, 'new', 'third'], [4, null, 'third']],
            $connection->fetchAllNumeric('SELECT * FROM entries ORDER BY id'),
        );
    }

    public function testSingleRowWiderThanTheBindingLimit(): void
    {
        $connection = $this->createConnection();
        $connection->executeStatement('CREATE TABLE entries (id INTEGER PRIMARY KEY, a, b, c)');

        $text = "quote' and NUL\0";

        $encodedId = new class implements \JsonSerializable {
            public function jsonSerialize(): int
            {
                return 1;
            }
        };

        $rows = [[$encodedId, '001', $text, 0.125], [2, 'next', '01', ['x' => 1]]];
        $config = BulkUpsertConfig::create('entries', ['id', 'a', 'b', 'c'], $rows, ['id'], ConflictMode::Ignore);
        (new BulkUpserter($connection, $config, 1))->execute();

        $this->assertSame(
            [[1, '001', $text, 0.125], [2, 'next', '01', '{"x":1}']],
            $connection->fetchAllNumeric('SELECT * FROM entries ORDER BY id'),
        );
    }

    private function createConnection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }
}
