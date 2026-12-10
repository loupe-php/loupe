<?php

declare(strict_types=1);

namespace Loupe\Loupe\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Loupe\Loupe\BrowseParameters;
use Loupe\Loupe\Config\TypoTolerance;
use Loupe\Loupe\Configuration;
use Loupe\Loupe\Exception\InvalidDocumentException;
use Loupe\Loupe\Indexing\DocumentSource;
use Loupe\Loupe\Internal\Index\IndexInfo;
use Loupe\Loupe\Internal\LoupeTypes;
use Loupe\Loupe\Logger\InMemoryLogger;
use Loupe\Loupe\SearchParameters;
use Loupe\Loupe\Tests\StorageFixturesTestTrait;
use Loupe\Loupe\Tests\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class IndexTest extends TestCase
{
    use FunctionalTestTrait;
    use StorageFixturesTestTrait;

    /**
     * @return iterable<array-key, array<mixed>>
     */
    public static function invalidSchemaChangesProvider(): iterable
    {
        yield 'Wrong array values' => [
            [
                self::getSandraDocument(),
                array_merge(self::getUtaDocument(), [
                    'departments' => [1, 3, 8],
                ]),
            ],
            InvalidDocumentException::class,
            'Document ID "2" ("{"age":29,"colors":["Red","Orange"],"departments":[1,3,8],"firstname":"Uta","gender":"female","id":2,"lastname":"Koertig"}") does not match schema: {"departments":"array<string>","firstname":"string","gender":"string","id":"number"}',
        ];

        yield 'Wrong array values when narrowed down' => [
            [
                array_merge(self::getSandraDocument(), [
                    'departments' => [],
                ]),
                self::getUtaDocument(),
                array_merge(self::getUtaDocument(), [
                    'id' => 3,
                    'departments' => [1, 3, 8],
                ]),
            ],
            InvalidDocumentException::class,
            'Document ID "3" ("{"age":29,"colors":["Red","Orange"],"departments":[1,3,8],"firstname":"Uta","gender":"female","id":3,"lastname":"Koertig"}") does not match schema: {"departments":"array<string>","firstname":"string","gender":"string","id":"number"}',
        ];
    }

    /**
     * @return iterable<array-key, array<mixed>>
     */
    public static function specialDataTypesAreEscapedProvider(): iterable
    {
        yield 'Check internal null value is escaped on single attribute (gender IS NULL)' => [
            [
                array_merge(self::getSandraDocument(), [
                    'gender' => null,
                ]),
                // Simulate an entry which by chance exactly matches our internal value for null
                array_merge(self::getUtaDocument(), [
                    'gender' => LoupeTypes::VALUE_NULL,
                ]),
            ],
            'gender IS NULL',
            // Should only return Sandra as this is the one document that really has a NULL value assigned
            [[
                'id' => 1,
                'firstname' => 'Sandra',
            ]],
        ];

        yield 'Check internal null value is escaped on single attribute (gender = <internal value>)' => [
            [
                array_merge(self::getSandraDocument(), [
                    'gender' => null,
                ]),
                // Simulate an entry which by chance exactly matches our internal value for null
                array_merge(self::getUtaDocument(), [
                    'gender' => LoupeTypes::VALUE_NULL,
                ]),
            ],
            \sprintf("gender = '%s'", LoupeTypes::VALUE_NULL),
            // Should only return Uta as this is the one document that really has the <internal value> assigned
            [[
                'id' => 2,
                'firstname' => 'Uta',
            ]],
        ];

        yield 'Check internal empty value is escaped on single attribute (gender IS EMPTY)' => [
            [
                array_merge(self::getSandraDocument(), [
                    'gender' => '',
                ]),
                // Simulate an entry which by chance exactly matches our internal value for empty
                array_merge(self::getUtaDocument(), [
                    'gender' => LoupeTypes::VALUE_EMPTY,
                ]),
            ],
            'gender IS EMPTY',
            // Should only return Sandra as this is the one document that really has an empty value assigned
            [[
                'id' => 1,
                'firstname' => 'Sandra',
            ]],
        ];

        yield 'Check internal empty value is escaped on single attribute (gender = <internal value>)' => [
            [
                array_merge(self::getSandraDocument(), [
                    'gender' => '',
                ]),
                // Simulate an entry which by chance exactly matches our internal value for null
                array_merge(self::getUtaDocument(), [
                    'gender' => LoupeTypes::VALUE_EMPTY,
                ]),
            ],
            \sprintf("gender = '%s'", LoupeTypes::VALUE_EMPTY),
            // Should only return Uta as this is the one document that really has the <internal value> assigned
            [[
                'id' => 2,
                'firstname' => 'Uta',
            ]],
        ];

        // No need to check  multi attribute cases because you cannot have a multi attribute with the internal
        // values for null or empty string.
    }

    public function testBatchWithMixOfUnchangedChangedAndNewDocuments(): void
    {
        // A single addDocuments() call that mixes an unchanged document (skip path) with a changed one and a brand new
        // one. The skip path runs inside the batching loop, so we make sure it does not interfere with its neighbours.
        $configuration = Configuration::create()
            ->withSearchableAttributes(['firstname', 'lastname'])
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocuments([self::getSandraDocument(), self::getUtaDocument()]);

        $unchangedDocument = self::getSandraDocument();

        $changedDocument = array_merge(self::getUtaDocument(), [
            'lastname' => 'Schmidt',
        ]);

        $newDocument = [
            'id' => 3,
            'firstname' => 'Nina',
            'lastname' => 'Neumann',
            'gender' => 'female',
            'departments' => ['Development'],
            'colors' => ['Blue'],
            'age' => 33,
        ];

        $loupe->addDocuments([
            $unchangedDocument, // unchanged -> skip path
            $changedDocument, // changed -> must be re-tokenized
            $newDocument, // new -> must be indexed
        ]);

        $this->assertSame(3, $loupe->countDocuments());

        // Sandra (unchanged) untouched
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('maier'))->getTotalHits());

        // Uta's old term is gone, new term is searchable
        $this->assertSame(0, $loupe->search(SearchParameters::create()->withQuery('koertig'))->getTotalHits());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('schmidt'))->getTotalHits());

        // New document searchable
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('neumann'))->getTotalHits());

        // Filtering across all three still works
        $params = SearchParameters::create()
            ->withFilter("departments = 'Development'")
            ->withAttributesToRetrieve(['id', 'firstname'])
            ->withSort(['firstname:asc'])
        ;

        $this->searchAndAssertResults(
            $loupe,
            $params,
            [
                'hits' => [
                    [
                        'id' => 3,
                        'firstname' => 'Nina',
                    ],
                    [
                        'id' => 1,
                        'firstname' => 'Sandra',
                    ],
                    [
                        'id' => 2,
                        'firstname' => 'Uta',
                    ],
                ],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 1,
                'totalHits' => 3,
            ],
        );
    }

    public function testCanFilterAndSortOnNonExistingSchema(): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $partialUtaDocument = array_filter(array_merge(self::getUtaDocument(), [
            'departments' => null,
            'firstname' => null,
        ]));

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocuments([$partialUtaDocument]);

        $this->assertSame(1, $loupe->countDocuments());

        $searchParameters = SearchParameters::create()
            ->withAttributesToRetrieve(['id', 'firstname', 'lastname', 'departments'])
            ->withSort(['firstname:asc'])
        ;

        // Not existing field on positive filter should return nothing as partial Uta does not have "Development" in "departments"
        $searchParameters = $searchParameters->withFilter('departments = \'Development\'');

        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => [],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 0,
                'totalHits' => 0,
            ],
        );

        // Not existing field on negative filter should return partial Uta as this matches
        $searchParameters = $searchParameters->withFilter('departments != \'Development\'');

        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => [[
                    'id' => 2,
                    'lastname' => 'Koertig',
                ]],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 1,
                'totalHits' => 1,
            ],
        );

        // Adding the entire document should allow to filter by it now
        $loupe->addDocument(self::getUtaDocument());

        $searchParameters = $searchParameters->withFilter('departments = \'Development\'');

        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => [[
                    'id' => 2,
                    'firstname' => 'Uta',
                    'lastname' => 'Koertig',
                    'departments' => ['Development', 'Backoffice'],
                ]],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 1,
                'totalHits' => 1,
            ],
        );

        $searchParameters = $searchParameters->withFilter('departments != \'Development\'');

        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => [],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 0,
                'totalHits' => 0,
            ],
        );
    }

    public function testCanUseUserIdAndDocumentProperties(): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['user_id', 'document'])
        ;

        $loupe = $this->createLoupe($configuration);

        $document = [
            'id' => 42,
            'user_id' => 'my-id',
            'document' => 'A38',
        ];

        $loupe->addDocument($document);

        $this->assertSame($document, $loupe->getDocument(42));
    }

    public function testDeleteAllDocuments(): void
    {
        $configuration = Configuration::create()
            ->withSearchableAttributes(['title', 'overview'])
            ->withSortableAttributes(['title'])
        ;

        $loupe = $this->createLoupe($configuration);
        $this->indexFixture($loupe, 'movies');

        foreach (range(11, 20) as $id) {
            $this->assertNotNull($loupe->getDocument($id));
        }

        // Delete all documents and assert they're gone
        $loupe->deleteAllDocuments();

        foreach (range(11, 20) as $id) {
            $this->assertNull($loupe->getDocument($id));
        }
    }

    public function testDeleteDocument(): void
    {
        $configuration = Configuration::create()
            ->withSearchableAttributes(['title', 'overview'])
            ->withSortableAttributes(['title'])
        ;

        $loupe = $this->createLoupe($configuration);
        $this->indexFixture($loupe, 'movies');

        $this->assertSame('Star Wars', $loupe->getDocument(11)['title'] ?? null);
        $this->assertSame('Finding Nemo', $loupe->getDocument(12)['title'] ?? null);

        // Delete document and assert it's gone
        $loupe->deleteDocument(11);
        $this->assertNull($loupe->getDocument(11)['title'] ?? null);

        // Assert the other document is still there
        $this->assertSame('Finding Nemo', $loupe->getDocument(12)['title'] ?? null);
    }

    public function testDeleteDocuments(): void
    {
        $configuration = Configuration::create()
            ->withSearchableAttributes(['title', 'overview'])
            ->withSortableAttributes(['title'])
        ;

        $loupe = $this->createLoupe($configuration);
        $this->indexFixture($loupe, 'movies');

        $this->assertSame('Star Wars', $loupe->getDocument(11)['title'] ?? '');
        $this->assertSame('Finding Nemo', $loupe->getDocument(12)['title'] ?? '');
        $this->assertSame('Forrest Gump', $loupe->getDocument(13)['title'] ?? '');

        // Delete documents and assert they're gone
        $loupe->deleteDocuments([11, 12]);
        $this->assertNull($loupe->getDocument(11));
        $this->assertNull($loupe->getDocument(12));
        $this->assertSame('Forrest Gump', $loupe->getDocument(13)['title'] ?? '');
    }

    public function testDeleteDocumentsChunksLargeIdListsToStayBelowTheSQLiteParameterLimit(): void
    {
        $logger = new InMemoryLogger();

        $configuration = Configuration::create()
            ->withSearchableAttributes(['title', 'overview'])
            ->withLogger($logger)
        ;

        $loupe = $this->createLoupe($configuration);
        $this->indexFixture($loupe, 'movies');

        // More IDs than SQLITE_MAX_VARIABLE_NUMBER allows in a single statement
        $loupe->deleteDocuments(array_merge([11, 12], range(100_000, 140_000)));

        $deletes = $this->getLoggedStatements($logger, 'DELETE FROM documents WHERE _user_id IN');
        $this->assertCount(9, $deletes);

        $this->assertNull($loupe->getDocument(11));
        $this->assertNull($loupe->getDocument(12));
        $this->assertSame('Forrest Gump', $loupe->getDocument(13)['title'] ?? '');
    }

    public function testDeleteDocumentWhenNotSetUpYet(): void
    {
        $configuration = Configuration::create()
            ->withSearchableAttributes(['title', 'overview'])
            ->withSortableAttributes(['title'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->deleteDocument('not_existing_identifier');

        $this->assertNull($loupe->getDocument('not_existing_identifier'));
    }

    public function testIdenticalReAddDoesNotPoisonLaterRealUpdate(): void
    {
        // Re-add an identical document, then change it. The earlier skip must not prevent the real update from being applied
        $configuration = Configuration::create()
            ->withSearchableAttributes(['firstname', 'lastname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocument(self::getSandraDocument());

        // Identical re-add -> skip path
        $loupe->addDocument(self::getSandraDocument());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('maier'))->getTotalHits());

        // Now a real change to the same id
        $loupe->addDocument(array_merge(self::getSandraDocument(), [
            'lastname' => 'Schmidt',
        ]));

        $this->assertSame(0, $loupe->search(SearchParameters::create()->withQuery('maier'))->getTotalHits());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('schmidt'))->getTotalHits());
    }

    public function testIndexingIdenticalDocumentWorksIfConfigChanges(): void
    {
        $dir = $this->createTemporaryDirectory();

        $configuration = Configuration::create()
            ->withSearchableAttributes(['lastname'])
        ;

        $loupe = $this->createLoupe($configuration, $dir);
        $loupe->addDocument(self::getSandraDocument());

        $searchParameters = SearchParameters::create()
            ->withQuery('maier')
            ->withAttributesToRetrieve(['id', 'lastname'])
        ;

        // We indexed sandra, that should match and return a hit
        $this->assertSame(1, $loupe->search($searchParameters)->getTotalHits());

        // We replaced the exact same document, that should still work
        $loupe->addDocument(self::getSandraDocument());
        $this->assertSame(1, $loupe->search($searchParameters)->getTotalHits());

        // Now our configuration changes, and "lastname" is suddenly not searchable anymore but "firstname" is
        $configuration = Configuration::create()
            ->withSearchableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration, $dir);

        // Loupe should tell us now that a re-index is needed because the configuration changed
        $this->assertTrue($loupe->needsReindex());

        // Searching for maier again, still returns the document because nobody reindexed. That's just what it is.
        $searchParameters = SearchParameters::create()
            ->withQuery('maier')
            ->withAttributesToRetrieve(['id', 'lastname'])
        ;

        $this->assertSame(1, $loupe->search($searchParameters)->getTotalHits());

        // However, we now do re-index but the document is unchanged!
        // This should then result in 0 results, so we test here that Loupe does not work with identical data if a
        // reindex is necessary
        $loupe->addDocument(self::getSandraDocument());
        $this->assertSame(0, $loupe->search($searchParameters)->getTotalHits());
    }

    public function testIndexMigratesExistingDataAndDoesNotFailOnDatabaseSchemaUpdates(): void
    {
        // Copy the fixture to a temporary directory to prevent other files being created within our git repository
        $tempDir = $this->createTemporaryDirectory();
        (new Filesystem())->copy(Util::fixturesPath('OldDatabaseSchema/v012/loupe.db'), $tempDir.'/loupe.db');
        $loupe = $this->setupLoupeWithDepartments(null, $tempDir);

        $searchParameters = SearchParameters::create()
            ->withFilter("departments = 'Development'")
            ->withAttributesToRetrieve(['id', 'firstname'])
            ->withSort(['firstname:asc'])
        ;

        // Searching now results in 0 results because the schema has not been migrated - can only do that on indexing
        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => [],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 0,
                'totalHits' => 0,
            ],
        );

        // Index new data should not fail and migrate existing data
        $loupe->addDocument(self::getSandraDocument());

        // Should definitely find Sandra now because we've added that, but we should also find the other's of that
        // department, due to auto-migration
        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => [
                    [
                        'id' => 1,
                        'firstname' => 'Sandra',
                    ],
                    [
                        'id' => 2,
                        'firstname' => 'Uta',
                    ],
                ],
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 1,
                'totalHits' => 2,
            ],
        );
    }

    /**
     * @param array<array<string, mixed>> $documents
     * @param class-string<\Throwable>    $expectedException
     */
    #[DataProvider('invalidSchemaChangesProvider')]
    public function testInvalidSchemaChanges(array $documents, string $expectedException, string $expectedExceptionMessage): void
    {
        $this->expectException($expectedException);
        $this->expectExceptionMessage($expectedExceptionMessage);

        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocuments($documents);
    }

    public function testLogging(): void
    {
        $logger = new InMemoryLogger();

        $configuration = Configuration::create()
            ->withLogger($logger)
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocument(self::getSandraDocument());

        $this->assertNotCount(0, $logger->getRecords());
    }

    public function testSQLiteCacheIsAdjustedWhileIndexing(): void
    {
        $logger = new InMemoryLogger();

        $loupe = $this->createLoupe(Configuration::create()->withLogger($logger));
        $loupe->addDocument(self::getSandraDocument());

        $cacheStatements = array_values($this->getLoggedStatements($logger, 'PRAGMA cache_size'));

        $this->assertSame(
            ['PRAGMA cache_size = -4000', 'PRAGMA cache_size = -32000'],
            \array_slice($cacheStatements, -2),
        );

        $this->assertCount(1, $this->getLoggedStatements($logger, 'PRAGMA shrink_memory'));
    }

    public function testSQLiteSearchCacheIsRestoredWhenIndexingFails(): void
    {
        $logger = new InMemoryLogger();

        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
            ->withLogger($logger)
        ;

        $loupe = $this->createLoupe($configuration);

        try {
            $loupe->addDocuments([
                self::getSandraDocument(),
                array_merge(self::getUtaDocument(), ['departments' => [1, 3, 8]]),
            ]);

            $this->fail('Indexing should have failed.');
        } catch (InvalidDocumentException) {
            // Cache restoration is asserted below.
        }

        $cacheStatements = array_values($this->getLoggedStatements($logger, 'PRAGMA cache_size'));

        $this->assertSame(
            ['PRAGMA cache_size = -4000', 'PRAGMA cache_size = -32000'],
            \array_slice($cacheStatements, -2),
        );
    }

    public function testDocumentsCanBeIndexedFromRewindableSource(): void
    {
        $iterations = 0;
        $documents = [self::getSandraDocument(), self::getUtaDocument()];

        $source = DocumentSource::fromFactory(
            static function () use (&$iterations, $documents): iterable {
                ++$iterations;

                yield from $documents;
            },
        );

        $loupe = $this->createLoupe(Configuration::create());
        $loupe->addDocuments($source);

        $this->assertSame(2, $iterations);
        $this->assertSame(2, $loupe->countDocuments());
    }

    public function testDocumentSourceIsValidatedBeforeIndexing(): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $source = DocumentSource::fromFactory(
            static function (): iterable {
                yield self::getSandraDocument();
                yield array_merge(self::getUtaDocument(), ['departments' => [1, 3, 8]]);
            },
        );

        $loupe = $this->createLoupe($configuration);

        try {
            $loupe->addDocuments($source);

            $this->fail('Indexing should have failed.');
        } catch (InvalidDocumentException) {
            // The unchanged index is asserted below.
        }

        $this->assertSame(0, $loupe->countDocuments());
    }

    public function testNullValueIsIrrelevantForDocumentSchema(): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocument(self::getSandraDocument());
        $loupe->addDocument([
            'id' => 2,
            'firstname' => 'Uta',
            'lastname' => 'Koertig',
            'gender' => null,
            'departments' => null,
            'colors' => ['Red', 'Orange'],
        ]);

        $this->assertSame(2, $loupe->countDocuments());
    }

    public function testOccasionalMaintenanceRemovesOrphansOutsideOfTheCurrentOperation(): void
    {
        $tempDir = $this->createTemporaryDirectory();

        $configuration = Configuration::create()
            ->withSearchableAttributes(['text'])
            ->withFilterableAttributes(['tags'])
            ->withTypoTolerance(TypoTolerance::create()->withEnabledForPrefixSearch(true))
        ;

        $loupe = $this->createLoupe($configuration->withVacuumProbability(0), $tempDir);
        $loupe->addDocuments([
            ['id' => 1, 'text' => 'quartet', 'tags' => ['music']],
            ['id' => 2, 'text' => 'kazoo', 'tags' => ['toy']],
        ]);

        // Simulate orphans left behind by something else than the current operation
        $connection = self::connectToDatabase($tempDir);
        $connection->executeStatement("INSERT INTO terms (term, state, length) VALUES ('ghost', 0, 5), ('phantom', 0, 7)");
        $connection->executeStatement("INSERT INTO prefixes (prefix, length, state) VALUES ('gho', 3, 0)");
        $connection->executeStatement("INSERT INTO prefixes_terms (prefix, term) SELECT p.id, t.id FROM prefixes p, terms t WHERE p.prefix = 'gho' AND t.term = 'ghost'");
        $connection->executeStatement("INSERT INTO terms_documents (term, document, attribute, position, start, \"end\", folded) SELECT id, 999, 'text', 1, 0, 7, 0 FROM terms WHERE term = 'phantom'");
        $connection->executeStatement('INSERT INTO multi_attributes_documents (attribute, document) SELECT attribute, 999 FROM multi_attributes_documents LIMIT 1');

        // Incremental cleanup only checks what the operation touched
        $loupe->addDocument(['id' => 2, 'text' => 'kazoo whistle', 'tags' => ['toy']]);
        $this->assertContains('ghost', self::getTerms($connection));
        $this->assertContains('phantom', self::getTerms($connection));

        $loupe = $this->createLoupe($configuration->withVacuumProbability(100), $tempDir);
        $loupe->addDocument(['id' => 2, 'text' => 'kazoo', 'tags' => ['toy']]);

        $this->assertNotContains('ghost', self::getTerms($connection));
        $this->assertNotContains('phantom', self::getTerms($connection));
        $this->assertContains('quartet', self::getTerms($connection));
        $this->assertNoOrphans($connection);
    }

    public function testTermOccurrencesKeepTheirAttributesAcrossInsertChunks(): void
    {
        $tempDir = $this->createTemporaryDirectory();
        $loupe = $this->createLoupe(Configuration::create()->withLanguages(['en']), $tempDir);
        $document = ['id' => 1];
        $expected = [];

        for ($i = 0; $i < 12; ++$i) {
            $attribute = 'field'.$i;
            $expected[$attribute] = 50 + $i;
            $document[$attribute] = str_repeat('piano ', $expected[$attribute]);
        }

        $loupe->addDocument($document);

        $counts = self::connectToDatabase($tempDir)->fetchAllKeyValue(
            "SELECT attribute, COUNT(*) FROM terms_documents JOIN terms ON terms.id = terms_documents.term WHERE terms.term = 'piano' GROUP BY attribute",
        );

        ksort($expected);
        ksort($counts);
        $this->assertSame($expected, $counts);
    }

    public function testOrphanedTermsAndPrefixesAreRemoved(): void
    {
        $tempDir = $this->createTemporaryDirectory();

        $loupe = $this->createLoupe(
            Configuration::create()
                ->withSearchableAttributes(['text'])
                ->withFilterableAttributes(['tags'])
                ->withTypoTolerance(TypoTolerance::create()->withEnabledForPrefixSearch(true)),
            $tempDir,
        );

        $loupe->addDocuments([
            ['id' => 1, 'text' => 'xylophone quartet', 'tags' => ['music']],
            ['id' => 2, 'text' => 'quartet', 'tags' => ['music']],
            ['id' => 3, 'text' => 'kazoo', 'tags' => ['toy']],
        ]);

        $connection = self::connectToDatabase($tempDir);

        $this->assertContains('xylophone', self::getTerms($connection));
        $this->assertGreaterThan(0, $connection->fetchOne('SELECT COUNT(*) FROM prefixes'));

        $loupe->addDocument(['id' => 1, 'text' => 'zebra quartet', 'tags' => ['animal']]);
        $this->assertNotContains('xylophone', self::getTerms($connection));
        $this->assertContains('zebra', self::getTerms($connection));
        $this->assertContains('quartet', self::getTerms($connection));
        $this->assertNoOrphans($connection);

        $loupe->deleteDocument(1);
        $this->assertNotContains('zebra', self::getTerms($connection));
        $this->assertContains('quartet', self::getTerms($connection));
        $this->assertNoOrphans($connection);

        $this->assertSame([2], array_column($loupe->search(SearchParameters::create()->withQuery('quartet'))->toArray()['hits'], 'id'));

        $loupe->deleteAllDocuments();
        $this->assertSame([], self::getTerms($connection));
        $this->assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM prefixes'));
        $this->assertNoOrphans($connection);
    }

    public function testReAddingIdenticalDocumentPreservesSearchFilterAndSort(): void
    {
        // Re-adding an identical document must not drop its terms, attributes or multi attributes
        $configuration = Configuration::create()
            ->withSearchableAttributes(['firstname', 'lastname'])
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocument(self::getSandraDocument());
        $loupe->addDocument(self::getUtaDocument());

        $assetSearchResults = function () use (&$loupe): void {
            // Terms (search) still present
            $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('maier'))->getTotalHits());
            $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('koertig'))->getTotalHits());

            // Multi attribute filter + single attribute sort still work
            $params = SearchParameters::create()
                ->withFilter("departments = 'Development'")
                ->withAttributesToRetrieve(['id', 'firstname'])
                ->withSort(['firstname:asc'])
            ;

            $this->assertSame(2, $loupe->countDocuments());

            $this->searchAndAssertResults(
                $loupe,
                $params,
                [
                    'hits' => [
                        [
                            'id' => 1,
                            'firstname' => 'Sandra',
                        ],
                        [
                            'id' => 2,
                            'firstname' => 'Uta',
                        ],
                    ],
                    'query' => '',
                    'hitsPerPage' => 20,
                    'page' => 1,
                    'totalPages' => 1,
                    'totalHits' => 2,
                ],
            );
        };

        // Baseline
        $assetSearchResults();

        // Re-add the exact same documents -> skip tokenization, should still work
        $loupe->addDocument(self::getSandraDocument());
        $loupe->addDocument(self::getUtaDocument());

        $assetSearchResults();
    }

    public function testReAddingUnchangedDocumentsSkipsOrphanCleanup(): void
    {
        $logger = new InMemoryLogger();

        $loupe = $this->createLoupe(
            Configuration::create()
                ->withSearchableAttributes(['firstname', 'lastname'])
                ->withLogger($logger),
        );

        $documents = [self::getSandraDocument(), self::getUtaDocument()];

        $loupe->addDocuments($documents);

        $this->assertSame([], $this->getOrphanCleanupStatementsDuring($logger, static fn () => $loupe->addDocuments($documents)));
        $this->assertSame([], $this->getOrphanCleanupStatementsDuring($logger, static fn () => $loupe->addDocuments(DocumentSource::fromFactory(static fn () => $documents))));

        // A batch with one changed document still cleans up
        $documents[0]['lastname'] = 'Schmidt';
        $this->assertNotSame([], $this->getOrphanCleanupStatementsDuring($logger, static fn () => $loupe->addDocuments($documents)));
        $this->assertSame(0, $loupe->search(SearchParameters::create()->withQuery('maier'))->getTotalHits());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('schmidt'))->getTotalHits());
    }

    public function testReplacingAnUnchangedCorpusSkipsOrphanCleanup(): void
    {
        $logger = new InMemoryLogger();
        $loupe = $this->createLoupe(
            Configuration::create()
                ->withSearchableAttributes(['firstname', 'lastname'])
                ->withLogger($logger),
        );
        $documents = [self::getSandraDocument(), self::getUtaDocument()];

        $loupe->replaceDocuments($documents);

        $this->assertSame([], $this->getOrphanCleanupStatementsDuring($logger, static fn () => $loupe->replaceDocuments($documents)));

        $documents[0]['lastname'] = 'Schmidt';
        $loupe->replaceDocuments($documents);

        $this->assertSame(2, $loupe->countDocuments());
        $this->assertSame(0, $loupe->search(SearchParameters::create()->withQuery('maier'))->getTotalHits());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('schmidt'))->getTotalHits());
    }

    public function testReplacingTheIndexedCorpusAppliesMembershipAndOrderChanges(): void
    {
        $loupe = $this->createLoupe(Configuration::create());
        $alice = ['id' => 1, 'name' => 'Alice'];
        $bob = ['id' => 2, 'name' => 'Bob'];
        $chloe = ['id' => 3, 'name' => 'Chloe'];

        $loupe->replaceDocuments([$alice, $bob]);
        $loupe->replaceDocuments([$chloe, $alice]);
        $this->assertNull($loupe->getDocument(2));
        $this->assertSame([$chloe, $alice], $loupe->browse(BrowseParameters::create())->getHits());

        $loupe->replaceDocuments([$alice, $chloe]);
        $this->assertSame([$alice, $chloe], $loupe->browse(BrowseParameters::create())->getHits());

        $loupe->replaceDocuments([]);
        $this->assertSame(0, $loupe->countDocuments());
    }

    public function testReplacingAListingCanAppendAndRemoveWhileReusingRows(): void
    {
        $logger = new InMemoryLogger();
        $loupe = $this->createLoupe(Configuration::create()->withLogger($logger));
        $alice = ['id' => 'alice', 'name' => 'Alice'];
        $bob = ['id' => LoupeTypes::VALUE_EMPTY, 'name' => 'Bob'];
        $chloe = ['id' => 'chloe', 'name' => 'Chloe'];

        $loupe->replaceDocuments([$alice, $bob]);
        $offset = \count($logger->getRecords());

        $loupe->replaceDocuments([$alice, $bob, $chloe]);
        $loupe->replaceDocuments([$alice, $chloe]);

        $this->assertSame([$alice, $chloe], $loupe->browse(BrowseParameters::create())->getHits());
        $sql = array_column(array_column(\array_slice($logger->getRecords(), $offset), 'context'), 'sql');
        $this->assertNotContains('DELETE FROM documents', $sql);
    }

    public function testReplacingACorpusIndexesChangesToUndisplayedAttributes(): void
    {
        $loupe = $this->createLoupe(
            Configuration::create()
                ->withSearchableAttributes(['content'])
                ->withDisplayedAttributes(['id']),
        );

        $loupe->replaceDocuments([['id' => 1, 'content' => 'previous']]);
        $loupe->replaceDocuments([['id' => 1, 'content' => 'future']]);

        $this->assertSame(0, $loupe->search(SearchParameters::create()->withQuery('previous'))->getTotalHits());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('future'))->getTotalHits());
    }

    public function testReplacingTheSameCorpusAppliesIndexConfigurationChanges(): void
    {
        $dir = $this->createTemporaryDirectory();
        $documents = [self::getSandraDocument()];
        $initial = $this->createLoupe(Configuration::create()->withSearchableAttributes(['firstname']), $dir);
        $initial->replaceDocuments($documents);

        $changed = $this->createLoupe(Configuration::create()->withSearchableAttributes(['lastname']), $dir);
        $this->assertTrue($changed->needsReindex());
        $changed->replaceDocuments($documents);

        $this->assertFalse($changed->needsReindex());
        $this->assertSame(0, $changed->search(SearchParameters::create()->withQuery('Sandra'))->getTotalHits());
        $this->assertSame(1, $changed->search(SearchParameters::create()->withQuery('Maier'))->getTotalHits());
    }

    public function testFailingToReplaceACorpusKeepsThePreviousIndex(): void
    {
        $loupe = $this->createLoupe(Configuration::create()->withFilterableAttributes(['score']));
        $old = ['id' => 1, 'title' => 'previous', 'score' => 42];
        $loupe->addDocument($old);

        try {
            $loupe->replaceDocuments([
                ['id' => 2, 'title' => 'future', 'score' => 43],
                ['id' => 3, 'title' => 'invalid', 'score' => [1, 2]],
            ]);
            $this->fail('Invalid documents must fail before changing the indexed corpus.');
        } catch (InvalidDocumentException) {
            $this->assertSame(1, $loupe->countDocuments());
            $this->assertSame($old, $loupe->getDocument(1));
            $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('previous'))->getTotalHits());
        }
    }

    public function testReindex(): void
    {
        $tmpDataDir = $this->createTemporaryDirectory();

        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration, $tmpDataDir);
        $loupe->addDocument(self::getSandraDocument());

        $this->assertFalse($loupe->needsReindex());

        $configuration = Configuration::create()
            ->withSearchableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration, $tmpDataDir);

        // Just making sure that it was actually persistent
        $this->assertSame(1, $loupe->countDocuments());

        $this->assertTrue($loupe->needsReindex());
    }

    public function testReindexWhenEngineVersionChangesReindexesIdenticalDocuments(): void
    {
        $dir = $this->createTemporaryDirectory();

        $configuration = Configuration::create()
            ->withLanguages(['fr'])
            ->withSearchableAttributes(['years'])
        ;

        $documents = [
            ['id' => 1, 'years' => ['2024', '10']],
        ];

        $loupe = $this->createLoupe($configuration, $dir);
        $loupe->addDocuments($documents);

        $connection = self::connectToDatabase($dir);
        $connection->update(IndexInfo::TABLE_NAME_INDEX_INFO, ['value' => '0.13.4'], ['key' => 'engineVersion']);
        $connection->executeStatement('DELETE FROM '.IndexInfo::TABLE_NAME_TERMS_DOCUMENTS);
        $connection->close();

        $loupe = $this->createLoupe($configuration, $dir);
        $this->assertTrue($loupe->needsReindex());

        // Adding identical documents must still migrate and rebuild changed search terms.
        $loupe->addDocuments($documents);

        $this->assertFalse($loupe->needsReindex());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('2024'))->getTotalHits());
        $this->assertSame(1, $loupe->search(SearchParameters::create()->withQuery('10'))->getTotalHits());
    }

    public function testReindexWorksWhenPrimaryKeyIsNotDisplayed(): void
    {
        $dir = $this->createTemporaryDirectory();

        $configuration = Configuration::create()
            ->withDisplayedAttributes(['firstname'])
            ->withSearchableAttributes(['lastname'])
        ;

        $loupe = $this->createLoupe($configuration, $dir);
        $loupe->addDocument(self::getSandraDocument());

        $configuration = Configuration::create()
            ->withDisplayedAttributes(['firstname'])
            ->withSearchableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration, $dir);
        $this->assertTrue($loupe->needsReindex());

        // Triggers migration/reindex using previously stored documents.
        $loupe->addDocument(self::getSandraDocument());
        $this->assertSame(1, $loupe->countDocuments());
    }

    public function testReplacingTheSameDocumentWorks(): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);

        $sandra = self::getSandraDocument();

        $uta = [
            'id' => 1, // Same ID, should replace
            'firstname' => 'Uta',
            'lastname' => 'Koertig',
            'gender' => 'female',
            'departments' => ['Development', 'Backoffice'],
            'colors' => ['Red', 'Orange'],
            'age' => 29,
        ];

        $loupe->addDocument($sandra);
        $document = $loupe->getDocument(1);
        $this->assertSame($sandra, $document);

        $loupe->addDocument($uta);
        $document = $loupe->getDocument(1);
        $this->assertSame($uta, $document);
    }

    public function testSkipsAttributesThatAreInvalidButNotSearchableOnSetup(): void
    {
        $configuration = Configuration::create()
            ->withSearchableAttributes(['title', 'overview'])
            ->withSortableAttributes(['title'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocument([
            'id' => 1,
            'title' => 'Movie',
            'overview' => 'This is some teaser',
            'irrelevant@attribute-with!invalid-characters' => 'foobar',
        ]);

        $this->assertSame('Movie', $loupe->getDocument(1)['title'] ?? null);
    }

    /**
     * @param array<array<string, mixed>> $documents
     * @param array<array<string, mixed>> $expectedHits
     */
    #[DataProvider('specialDataTypesAreEscapedProvider')]
    public function testSpecialDataTypesAreEscaped(array $documents, string $filter, array $expectedHits): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocuments($documents);

        $searchParameters = SearchParameters::create()
            ->withAttributesToRetrieve(['id', 'firstname'])
            ->withFilter($filter)
            ->withSort(['firstname:asc'])
        ;

        $this->searchAndAssertResults(
            $loupe,
            $searchParameters,
            [
                'hits' => $expectedHits,
                'query' => '',
                'hitsPerPage' => 20,
                'page' => 1,
                'totalPages' => 1,
                'totalHits' => \count($expectedHits),
            ],
        );
    }

    public function testVacuumProbabilityEnsured(): void
    {
        $dir = $this->createTemporaryDirectory();
        $logger = new InMemoryLogger();
        $configuration = Configuration::create()->withLogger($logger)->withVacuumProbability(100);

        $loupe = $this->createLoupe($configuration, $dir);

        $this->assertCount(0, $this->getLoggedStatements($logger, 'PRAGMA incremental_vacuum'));

        $loupe->addDocument([
            'id' => 1,
            'title' => 'Test',
        ]);

        $this->assertCount(1, $this->getLoggedStatements($logger, 'PRAGMA incremental_vacuum'));

        $loupe->addDocument([
            'id' => 2,
            'title' => 'Test',
        ]);

        $this->assertCount(2, $this->getLoggedStatements($logger, 'PRAGMA incremental_vacuum'));
    }

    public function testVacuumProbabilityZero(): void
    {
        $dir = $this->createTemporaryDirectory();
        $logger = new InMemoryLogger();
        $configuration = Configuration::create()->withLogger($logger)->withVacuumProbability(0);

        $loupe = $this->createLoupe($configuration, $dir);

        $this->assertCount(0, $this->getLoggedStatements($logger, 'PRAGMA incremental_vacuum'));

        for ($i = 0; $i < 1000; ++$i) {
            $loupe->addDocument([
                'id' => $i,
                'title' => 'Test',
            ]);
        }

        $this->assertCount(0, $this->getLoggedStatements($logger, 'PRAGMA incremental_vacuum'));
    }

    /**
     * @param array<array<string, mixed>> $documents
     */
    #[DataProvider('validSchemaChangesProvider')]
    public function testValidSchemaChanges(array $documents): void
    {
        $configuration = Configuration::create()
            ->withFilterableAttributes(['departments', 'gender'])
            ->withSortableAttributes(['firstname'])
        ;

        $loupe = $this->createLoupe($configuration);
        $loupe->addDocuments($documents);

        $this->assertSame(\count($documents), $loupe->countDocuments());
    }

    /**
     * @return iterable<array-key, array<mixed>>
     */
    public static function validSchemaChangesProvider(): iterable
    {
        yield 'Schema matches exactly' => [
            [
                self::getSandraDocument(),
                self::getUtaDocument(),
            ],
        ];

        yield 'Schema is narrowed down' => [
            [
                array_merge(self::getSandraDocument(), [
                    'firstname' => null,
                    'departments' => [],
                ]),
                self::getUtaDocument(),
            ],
        ];

        yield 'Null is always allowed' => [
            [
                self::getSandraDocument(),
                array_merge(self::getUtaDocument(), [
                    'firstname' => null,
                    'departments' => null,
                ]),
            ],
        ];

        yield 'Empty array is allowed' => [
            [
                self::getSandraDocument(),
                array_merge(self::getUtaDocument(), [
                    'departments' => [],
                ]),
            ],
        ];

        yield 'Omitting attributes is allowed' => [
            [
                self::getSandraDocument(),
                array_diff_key(self::getUtaDocument(), array_flip(['firstname', 'departments'])),
            ],
        ];

        yield 'Adding attributes is allowed' => [
            [
                self::getSandraDocument(),
                array_merge(self::getUtaDocument(), [
                    'new_attribute' => 'valid',
                ]),
            ],
        ];
    }

    private function assertNoOrphans(Connection $connection): void
    {
        $this->assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM terms_documents WHERE document NOT IN (SELECT _id FROM documents)'));
        $this->assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM multi_attributes_documents WHERE document NOT IN (SELECT _id FROM documents)'));
        $this->assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM terms WHERE id NOT IN (SELECT term FROM terms_documents)'));
        $this->assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM prefixes_terms WHERE term NOT IN (SELECT id FROM terms)'));
        $this->assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM prefixes WHERE id NOT IN (SELECT prefix FROM prefixes_terms)'));
    }

    private static function connectToDatabase(string $dataDir): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $dataDir.'/loupe.db']);
    }

    /**
     * @return array<string>
     */
    private function getLoggedStatements(InMemoryLogger $logger, string|null $filter = null): array
    {
        $records = array_filter($logger->getRecords(), static fn (array $record) => str_contains((string) $record['message'], 'Executing statement'));
        $queries = array_map(static fn (array $record) => $record['context']['sql'], $records);

        if ($filter) {
            return array_filter($queries, static fn (string $query) => str_contains($query, $filter));
        }

        return $queries;
    }

    /**
     * @return array<string>
     */
    private function getOrphanCleanupStatementsDuring(InMemoryLogger $logger, callable $operation): array
    {
        $offset = \count($logger->getRecords());

        $operation();

        $queries = array_column(array_column(\array_slice($logger->getRecords(), $offset), 'context'), 'sql');

        return array_values(array_filter($queries, static fn (string $query) => str_contains($query, 'NOT IN')));
    }

    /**
     * @return array<mixed>
     */
    private static function getSandraDocument(): array
    {
        return [
            'id' => 1,
            'firstname' => 'Sandra',
            'lastname' => 'Maier',
            'gender' => 'female',
            'departments' => ['Development', 'Engineering'],
            'colors' => ['Green', 'Blue'],
            'age' => 40,
        ];
    }

    /**
     * @return list<mixed>
     */
    private static function getTerms(Connection $connection): array
    {
        return $connection->fetchFirstColumn('SELECT term FROM terms');
    }

    /**
     * @return array<mixed>
     */
    private static function getUtaDocument(): array
    {
        return [
            'id' => 2,
            'firstname' => 'Uta',
            'lastname' => 'Koertig',
            'gender' => 'female',
            'departments' => ['Development', 'Backoffice'],
            'colors' => ['Red', 'Orange'],
            'age' => 29,
        ];
    }
}
