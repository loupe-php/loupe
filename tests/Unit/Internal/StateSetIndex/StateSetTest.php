<?php

declare(strict_types=1);

namespace Loupe\Loupe\Tests\Unit\Internal\StateSetIndex;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Tools\DsnParser;
use Loupe\Loupe\Configuration;
use Loupe\Loupe\Internal\ConnectionPool;
use Loupe\Loupe\Internal\Engine;
use Loupe\Loupe\Internal\Index\IndexInfo;
use Loupe\Loupe\Internal\StateSetIndex\StateSet;
use Loupe\Loupe\Tests\StorageFixturesTestTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class StateSetTest extends TestCase
{
    use StorageFixturesTestTrait;

    public function testStateSetIndexDeletedAfterAllDocumentsDeleted(): void
    {
        $engine = $this->createTestEngine();

        $this->assertStateSetContents($engine, []);

        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'You',
            ],
            [
                'id' => 2,
                'content' => 'Me',
            ],
        ]);

        $this->assertStateSetContents($engine, [
            // // You
            2, 12, 50,
            // Me
            2, 10,
        ]);

        $engine->deleteAllDocuments();

        $this->assertStateSetContents($engine, []);
    }

    public function testStateSetIndexEmpty(): void
    {
        $engine = $this->createTestEngine();

        $this->assertStateSetContents($engine, []);
    }

    public function testStateSetIndexFilledFromDocument(): void
    {
        $engine = $this->createTestEngine();

        $this->assertStateSetContents($engine, []);

        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'John Doe',
            ],
            [
                'id' => 2,
                'content' => 'Jane Doe',
            ],
        ]);

        $this->assertStateSetContents($engine, [
            // John
            3, 16, 65, 263,
            // Doe
            1, 8, 34,
            // Jane
            3, 14, 59, 238,
        ]);
    }

    public function testStateSetPersistsOnlyChangedStates(): void
    {
        $engine = $this->createTestEngine();
        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'Dog',
            ],
        ]);

        $stateSet = $engine->getStateSetIndex()->getStateSet();
        $this->assertInstanceOf(StateSet::class, $stateSet);

        $stateSet->remove(36);
        $stateSet->add(36);
        $stateSet->add(500);
        $stateSet->remove(500);
        $stateSet->remove(8);
        $stateSet->add(600);
        $stateSet->persist();

        $this->assertStateSetContents($engine, [1, 36, 600]);
    }

    public function testStateSetIsNotRewrittenWhenStatesAreAdded(): void
    {
        $engine = $this->createTestEngine();
        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'Dog',
            ],
        ]);

        $engine->getConnection()->executeStatement(
            'CREATE TRIGGER prevent_state_set_rewrite BEFORE DELETE ON '.IndexInfo::TABLE_NAME_STATE_SET.
            " BEGIN SELECT RAISE(ABORT, 'State set must not be rewritten.'); END",
        );

        $engine->addDocuments([
            [
                'id' => 2,
                'content' => 'Cat',
            ],
        ]);

        $this->assertStateSetContents($engine, [
            // Dog
            1, 8, 36,
            // Cat
            4, 18, 73,
        ]);
    }

    public function testStateSetIsNotPersistedWhenDocumentsAreUnchanged(): void
    {
        $engine = $this->createTestEngine();

        $documents = [
            [
                'id' => 1,
                'content' => 'John Doe',
            ],
        ];

        $engine->addDocuments($documents);
        $engine->getConnection()->executeStatement(
            'CREATE TRIGGER prevent_state_set_rewrite BEFORE DELETE ON '.IndexInfo::TABLE_NAME_STATE_SET.
            " BEGIN SELECT RAISE(ABORT, 'State set must not be rewritten.'); END",
        );

        $engine->addDocuments($documents);

        $this->assertStateSetContents($engine, [3, 16, 65, 263, 1, 8, 34]);
    }

    public function testStateSetIndexRevisedAfterDocumentDeleted(): void
    {
        $engine = $this->createTestEngine();

        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'Dog Car',
            ],
            [
                'id' => 2,
                'content' => 'Cat Car',
            ],
        ]);

        $this->assertStateSetContents($engine, [
            // Dog
            1, 8, 36,
            // Cat
            4, 18, 73,
            // (Dog) Car + (Cat) Car
            4, 18, 75,
        ]);

        $engine->deleteDocuments([1]);

        $this->assertStateSetContents($engine, [
            // Cat
            4, 18, 73,
            // (Cat) Car
            4, 18, 75,
        ]);

        $engine->addDocuments([
            [
                'id' => 3,
                'content' => 'Rat Car',
            ],
        ]);

        $engine->deleteDocuments([2]);

        $this->assertStateSetContents($engine, [
            // Rat
            3, 14, 57,
            // (Rat) Car
            4, 18, 75,
        ]);
    }

    public function testStateSetIndexRevisedAfterDocumentUpdated(): void
    {
        $engine = $this->createTestEngine();

        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'Dog Car',
            ],
            [
                'id' => 2,
                'content' => 'Cat Car',
            ],
        ]);

        $this->assertStateSetContents($engine, [
            // Dog
            1, 8, 36,
            // Cat
            4, 18, 73,
            // (Dog) Car + (Cat) Car
            4, 18, 75,
        ]);

        $engine->addDocuments([
            [
                'id' => 1,
                'content' => 'Dog Bus',
            ],
            [
                'id' => 2,
                'content' => 'Cat Van',
            ],
        ]);

        $this->assertStateSetContents($engine, [
            // Dog
            1, 8, 36,
            // Cat
            4, 18, 73,
            // (Dog) Bus
            3, 14, 60,
            // (Cat) Van
            3, 14, 59,
        ]);
    }

    /**
     * @param array<int> $expected
     */
    private function assertStateSetContents(Engine $engine, array $expected): void
    {
        $expected = array_unique($expected);
        sort($expected);

        $set = $engine->getStateSetIndex()->getStateSet();
        $all = $set->all();
        sort($all);

        $dump = (string) file_get_contents($engine->getDataDir().'/state_set.bin');
        $dump = (array) unpack('Q*', $dump);
        $dump = array_combine($dump, array_fill(0, \count($dump), true));
        ksort($dump);

        try {
            $stored = array_map(intval(...), $engine->getConnection()->fetchFirstColumn('SELECT state FROM '.IndexInfo::TABLE_NAME_STATE_SET.' ORDER BY state'));
        } catch (TableNotFoundException) {
            // Created on first indexing
            $stored = [];
        }

        $this->assertSame($expected, $all);
        $this->assertSame(array_keys($dump), $all);
        $this->assertSame($stored, $all);
    }

    private function createTestEngine(): Engine
    {
        $dir = $this->createTemporaryDirectory();
        $loupePath = $dir.'/loupe.db';
        $ticketPath = $dir.'/ticket.db';

        $dbConfig = new DbalConfiguration();
        $dbConfig->setMiddlewares([]);

        $configuration = Configuration::create()->withSearchableAttributes(['content']);

        $connection = DriverManager::getConnection(
            (new DsnParser())->parse('pdo-sqlite://notused:inthis@case/'.$loupePath),
        );

        $ticketConnection = DriverManager::getConnection(
            (new DsnParser())->parse('pdo-sqlite://notused:inthis@case/'.$ticketPath),
        );

        $engine = new Engine(new ConnectionPool($connection, $ticketConnection), $configuration, new NullLogger(), $dir);
        $indexInfo = $engine->getIndexInfo();
        if ($indexInfo->needsSetup()) {
            $indexInfo->setup([
                'id' => 0,
            ]);
        }

        return $engine;
    }
}
