<?php

declare(strict_types=1);

namespace Loupe\Loupe\Internal\Index;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Loupe\Loupe\Configuration;
use Loupe\Loupe\Exception\InvalidConfigurationException;
use Loupe\Loupe\Exception\InvalidDocumentException;
use Loupe\Loupe\Exception\PrimaryKeyNotFoundException;
use Loupe\Loupe\Internal\Engine;
use Loupe\Loupe\Internal\Index\BulkUpserter\BulkUpsertConfig;
use Loupe\Loupe\Internal\Index\BulkUpserter\ConflictMode;
use Loupe\Loupe\Internal\LoupeTypes;
use Loupe\Loupe\Internal\Util;

class IndexInfo
{
    public const INDEX_NAME_TERMS_DOCUMENTS_SEARCH = 'terms_documents_search';

    public const TABLE_NAME_DOCUMENTS = 'documents';

    public const TABLE_NAME_INDEX_INFO = 'info';

    public const TABLE_NAME_MULTI_ATTRIBUTES = 'multi_attributes';

    public const TABLE_NAME_MULTI_ATTRIBUTES_DOCUMENTS = 'multi_attributes_documents';

    public const TABLE_NAME_PREFIXES = 'prefixes';

    public const TABLE_NAME_PREFIXES_TERMS = 'prefixes_terms';

    public const TABLE_NAME_STATE_SET = 'state_set';

    public const TABLE_NAME_TERMS = 'terms';

    public const TABLE_NAME_TERMS_DOCUMENTS = 'terms_documents';

    public const TABLE_NAME_DOCUMENTS_MIGRATION = 'documents_migration';

    /**
     * @var array<string, mixed>|null
     */
    private array|null $documentSchema = null;

    /**
     * @var array<string, int>|null
     */
    private array|null $termAttributeIds = null;

    private string|null $indexUid = null;

    private bool|null $needsSetup = null;

    private string|null $termsDocumentsSearchIndexName = null;

    public function __construct(private readonly Engine $engine)
    {
    }

    /**
     * @param array<string, mixed> $document
     */
    public function setup(array $document): void
    {
        $primaryKey = $this->engine->getConfiguration()->getPrimaryKey();
        $documentSchemaRelevantAttributes = $this->engine->getConfiguration()->getDocumentSchemaRelevantAttributes();

        if (!\array_key_exists($primaryKey, $document)) {
            throw PrimaryKeyNotFoundException::becauseDoesNotExist($primaryKey);
        }

        $documentSchema = [];

        foreach ($document as $attributeName => $attributeValue) {
            if (!\in_array($attributeName, $documentSchemaRelevantAttributes, true)) {
                continue;
            }

            Configuration::validateAttributeName($attributeName);

            $documentSchema[$attributeName] = LoupeTypes::getTypeFromValue($attributeValue);
        }

        $this->updateDocumentSchema($documentSchema);

        $termAttributes = $this->engine->getConfiguration()->getSearchableAttributes();
        if (['*'] === $termAttributes) {
            $termAttributes = [];
        }

        sort($termAttributes, SORT_STRING);

        $termAttributes = array_values(array_unique($termAttributes));

        $this->engine->getIndexer()->recordChange(
            function () use ($termAttributes): void {
                $this->engine->getBulkUpserterFactory()
                    ->create(BulkUpsertConfig::create(
                        self::TABLE_NAME_INDEX_INFO,
                        ['key', 'value'],
                        [
                            ['engineVersion', Engine::VERSION],
                            ['configHash', $this->engine->getConfiguration()->getIndexHash()],
                            ['dependencyHash', $this->engine->getDependencyHash()],
                            ['termAttributes', Util::encodeJson($termAttributes)],
                        ],
                        ['key'],
                        ConflictMode::Update,
                    ))
                    ->execute()
                ;

                $this->engine->getConnection()->executeStatement(
                    \sprintf(
                        "INSERT INTO %s (key, value) VALUES ('%s', :uid) ON CONFLICT(key) DO NOTHING",
                        self::TABLE_NAME_INDEX_INFO,
                        'indexUid',
                    ),
                    [
                        'uid' => $this->generateIndexUid(),
                    ],
                );

                $this->termAttributeIds = array_flip($termAttributes);
                $this->needsSetup = false;
            },
        );
    }

    /**
     * @param array<string, mixed> $document
     */
    public function fixAndValidateDocument(array &$document): void
    {
        $documentSchema = $this->getDocumentSchema();
        $documentSchemaRelevantAttributes = $this->engine->getConfiguration()->getDocumentSchemaRelevantAttributes();
        $primaryKey = $document[$this->engine->getConfiguration()->getPrimaryKey()] ?
            (string) $document[$this->engine->getConfiguration()->getPrimaryKey()] :
            null;

        $missingAttributes = array_keys(array_diff_key($documentSchema, $document));

        foreach ($missingAttributes as $missingAttribute) {
            $document[$missingAttribute] = null;
        }

        $needsSchemaUpdate = false;

        foreach ($document as $attributeName => $attributeValue) {
            $valueType = LoupeTypes::getTypeFromValue($attributeValue);

            // If the attribute does not exist on the attribute yet, we need to add it to the schema in case it is
            // configured as being schema relevant. Otherwise, we just ignore and skip.
            if (!isset($documentSchema[$attributeName])) {
                if (\in_array($attributeName, $documentSchemaRelevantAttributes, true)) {
                    $documentSchema[$attributeName] = $valueType;
                    $needsSchemaUpdate = true;
                }

                continue;
            }

            if (!LoupeTypes::typeMatchesType($documentSchema[$attributeName], $valueType)) {
                throw InvalidDocumentException::becauseDoesNotMatchSchema($documentSchema, $document, $primaryKey);
            }

            // Update schema to narrower type (e.g. before it was "array" and now it becomes "array<string>" or before
            // it was "null" and now it becomes any other type.
            if (LoupeTypes::typeIsNarrowerThanType($documentSchema[$attributeName], $valueType)) {
                $documentSchema[$attributeName] = $valueType;
                $needsSchemaUpdate = true;
            }
        }

        if ($needsSchemaUpdate) {
            $this->updateDocumentSchema($documentSchema);
        }
    }

    public function getAliasForTable(string $table, string $suffix = ''): string
    {
        return match ($table) {
            self::TABLE_NAME_DOCUMENTS => 'd',
            self::TABLE_NAME_INDEX_INFO => 'i',
            self::TABLE_NAME_MULTI_ATTRIBUTES => 'ma',
            self::TABLE_NAME_MULTI_ATTRIBUTES_DOCUMENTS => 'mad',
            self::TABLE_NAME_TERMS => 't',
            self::TABLE_NAME_TERMS_DOCUMENTS => 'td',
            self::TABLE_NAME_PREFIXES => 'p',
            self::TABLE_NAME_PREFIXES_TERMS => 'tp',
            default => throw new \LogicException(\sprintf('Forgot to define an alias for %s.', $table)),
        }.$suffix;
    }

    /**
     * @return array<string>
     */
    public function getAllTableNames(): array
    {
        $tables = [];

        foreach ($this->getSchema()->getTables() as $table) {
            if (method_exists($table, 'getObjectName')) {
                $tables[] = $table->getObjectName()->toString(); // Doctrine 4
            } else {
                $tables[] = $table->getName(); // Doctrine 3
            }
        }

        return $tables;
    }

    public function getConfigHash(): string
    {
        return (string) $this->engine->getConnection()
            ->createQueryBuilder()
            ->select('value')
            ->from(self::TABLE_NAME_INDEX_INFO)
            ->where("key = 'configHash'")
            ->fetchOne()
        ;
    }

    public function getDependencyHash(): string
    {
        return (string) $this->engine->getConnection()
            ->createQueryBuilder()
            ->select('value')
            ->from(self::TABLE_NAME_INDEX_INFO)
            ->where("key = 'dependencyHash'")
            ->fetchOne()
        ;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDocumentSchema(): array
    {
        if (null === $this->documentSchema) {
            $schema = $this->engine->getConnection()
                ->createQueryBuilder()
                ->select('value')
                ->from(self::TABLE_NAME_INDEX_INFO)
                ->where("key = 'documentSchema'")
                ->fetchOne()
            ;

            if (false === $schema) {
                $this->documentSchema = [];
            } else {
                $this->documentSchema = Util::decodeJson($schema);
            }
        }

        return $this->documentSchema;
    }

    public function getEngineVersion(): string
    {
        $version = $this->engine->getConnection()
            ->createQueryBuilder()
            ->select('value')
            ->from(self::TABLE_NAME_INDEX_INFO)
            ->where("key = 'engineVersion'")
            ->fetchOne()
        ;

        if (false === $version) {
            return Engine::VERSION;
        }

        return (string) $version;
    }

    /**
     * @return array<string>
     */
    public function getFilterableAndSortableAttributes(): array
    {
        return array_unique(array_merge($this->getFilterableAttributes(), $this->getSortableAttributes()));
    }

    /**
     * @return array<string>
     */
    public function getFilterableAttributes(): array
    {
        return array_flip(array_intersect_key(array_flip($this->engine->getConfiguration()->getFilterableAttributes()), $this->getDocumentSchema()));
    }

    public function getIndexUid(): string
    {
        if (null !== $this->indexUid) {
            return $this->indexUid;
        }

        $uid = $this->engine->getConnection()
            ->createQueryBuilder()
            ->select('value')
            ->from(self::TABLE_NAME_INDEX_INFO)
            ->where("key = 'indexUid'")
            ->fetchOne()
        ;

        if (false === $uid) {
            $uid = $this->generateIndexUid();
            $this->engine->getConnection()->executeStatement(
                \sprintf(
                    "INSERT INTO %s (key, value) VALUES ('%s', :uid) ON CONFLICT(key) DO NOTHING",
                    self::TABLE_NAME_INDEX_INFO,
                    'indexUid',
                ),
                [
                    'uid' => $uid,
                ],
            );

            $uid = $this->engine->getConnection()
                ->createQueryBuilder()
                ->select('value')
                ->from(self::TABLE_NAME_INDEX_INFO)
                ->where("key = 'indexUid'")
                ->fetchOne()
            ;
        }

        if (!\is_string($uid) || '' === $uid) {
            throw new \LogicException('Could not determine index UID.');
        }

        return $this->indexUid = $uid;
    }

    public function getLoupeTypeForAttribute(string $attributeName): string
    {
        if (!\array_key_exists($attributeName, $this->getDocumentSchema())) {
            throw new InvalidConfigurationException(\sprintf('The attribute "%s" does not exist on the document schema.', $attributeName));
        }

        return $this->getDocumentSchema()[$attributeName];
    }

    /**
     * @return array<string>
     */
    public function getMultiFilterableAttributes(): array
    {
        $result = [];

        foreach ($this->getFilterableAttributes() as $attributeName) {
            if (LoupeTypes::isSingleType($this->getLoupeTypeForAttribute($attributeName))) {
                continue;
            }

            $result[] = $attributeName;
        }

        return $result;
    }

    /**
     * @return array<string>
     */
    public function getSingleFilterableAndSortableAttributes(): array
    {
        $filterableAndSortable = $this->getFilterableAndSortableAttributes();
        $result = [];

        foreach ($filterableAndSortable as $attributeName) {
            if (!LoupeTypes::isSingleType($this->getLoupeTypeForAttribute($attributeName))) {
                continue;
            }

            $result[] = $attributeName;
        }

        return $result;
    }

    /**
     * @return array<string>
     */
    public function getSingleFilterableAttributes(): array
    {
        $filterable = $this->getFilterableAttributes();
        $result = [];

        foreach ($filterable as $attributeName) {
            if (!LoupeTypes::isSingleType($this->getLoupeTypeForAttribute($attributeName))) {
                continue;
            }

            $result[] = $attributeName;
        }

        return $result;
    }

    /**
     * @return array<string>
     */
    public function getSortableAttributes(): array
    {
        return array_flip(array_intersect_key(array_flip($this->engine->getConfiguration()->getSortableAttributes()), $this->getDocumentSchema()));
    }

    /**
     * @return array<string, int>
     */
    public function getTermAttributeIds(): array
    {
        if (null === $this->termAttributeIds) {
            $attributes = $this->engine->getConnection()
                ->createQueryBuilder()
                ->select('value')
                ->from(self::TABLE_NAME_INDEX_INFO)
                ->where("key = 'termAttributes'")
                ->fetchOne()
            ;

            // Indexes written before the storage change still contain attribute names.
            $this->termAttributeIds = false === $attributes ? [] : array_flip(Util::decodeJson($attributes));
        }

        return $this->termAttributeIds;
    }

    public function getTermsDocumentsSearchIndexName(): string
    {
        if (null === $this->termsDocumentsSearchIndexName) {
            // Doctrine schema manager reports this index as "primary", not its physical SQLite name, so we cannot
            // use the schema manager here
            $primaryKeyIndex = $this->engine->getConnection()->fetchOne(
                "SELECT name FROM pragma_index_list('".self::TABLE_NAME_TERMS_DOCUMENTS."') WHERE origin = 'pk'",
            );

            $this->termsDocumentsSearchIndexName = false === $primaryKeyIndex ?
                self::INDEX_NAME_TERMS_DOCUMENTS_SEARCH : (string) $primaryKeyIndex;
        }

        return $this->termsDocumentsSearchIndexName;
    }

    public function isMultiFilterableAttribute(string $attribute): bool
    {
        return \in_array($attribute, $this->getMultiFilterableAttributes(), true);
    }

    public function isNumericAttribute(string $attribute): bool
    {
        return LoupeTypes::isFloatType($this->getLoupeTypeForAttribute($attribute));
    }

    public static function isValidAttributeName(string $name): bool
    {
        try {
            Configuration::validateAttributeName($name);

            return true;
        } catch (InvalidConfigurationException) {
            return false;
        }
    }

    public function needsSetup(): bool
    {
        if (null !== $this->needsSetup) {
            return $this->needsSetup;
        }

        return $this->needsSetup = !$this->engine->getConnection()->fetchOne(
            "SELECT name FROM sqlite_master WHERE type='table' AND name = ?",
            [self::TABLE_NAME_INDEX_INFO],
        );
    }

    public function reset(): void
    {
        $this->documentSchema = null;
        $this->termAttributeIds = null;
        $this->indexUid = null;
        $this->needsSetup = null;
        $this->termsDocumentsSearchIndexName = null;
    }

    public static function supportsWithoutRowid(Connection $connection): bool
    {
        $schema = new Schema();
        $table = $schema->createTable('without_rowid_probe');
        $table->addColumn('key', Types::STRING);
        $table->setPrimaryKey(['key']);
        $table->addOption('without_rowid', true);

        return str_contains(
            implode(' ', $connection->getDatabasePlatform()->getCreateTableSQL($table)),
            'WITHOUT ROWID',
        );
    }

    private function addDocumentsToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_DOCUMENTS);

        $table->addColumn('_id', Types::INTEGER)
            ->setNotnull(true)
            ->setAutoincrement(true)
        ;

        $table->addColumn('_user_id', Types::STRING)
            ->setNotnull(true)
        ;

        $table->addColumn('_document', Types::TEXT)
            ->setNotnull(true)
        ;

        $table->addColumn('_hash', Types::STRING)
            ->setNotnull(true)
        ;

        $table->setPrimaryKey(['_id']);
        $table->addUniqueIndex(['_user_id']);
        $table->addUniqueIndex(['_hash']);

        $columns = [];

        foreach ($this->getSingleFilterableAndSortableAttributes() as $attribute) {
            if ($attribute === $this->engine->getConfiguration()->getPrimaryKey()) {
                continue;
            }

            $loupeType = $this->getLoupeTypeForAttribute($attribute);

            if (LoupeTypes::TYPE_GEO === $loupeType) {
                $columns[$attribute.'_geo_lat'] = Types::FLOAT;
                $columns[$attribute.'_geo_lng'] = Types::FLOAT;
                continue;
            }

            $dbalType = match ($loupeType) {
                LoupeTypes::TYPE_NULL => Types::STRING, // Null is represented as our internal string as well
                LoupeTypes::TYPE_STRING => Types::STRING,
                LoupeTypes::TYPE_NUMBER => Types::FLOAT,
                LoupeTypes::TYPE_BOOLEAN => Types::FLOAT,
                default => null,
            };

            if (null === $dbalType) {
                continue;
            }

            $columns[$attribute] = $dbalType;
        }

        // We store the count for multi attributes to distinguish between null, empty and has data for the IS NULL
        // and IS EMPTY filters
        foreach ($this->getMultiFilterableAttributes() as $attribute) {
            $columns[$attribute] = Types::FLOAT;
        }

        foreach ($columns as $attribute => $dbalType) {
            $table->addColumn($attribute, $dbalType)
                ->setNotnull(true)
                ->setDefault(LoupeTypes::VALUE_NULL)
            ;

            $table->addIndex([$attribute]);
        }
    }

    private function addIndexInfoToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_INDEX_INFO);

        $table->addColumn('key', Types::STRING)
            ->setNotnull(true)
        ;

        $table->addColumn('value', Types::TEXT)
            ->setNotnull(true)
        ;

        $table->addUniqueIndex(['key']);
    }

    private function addMultiAttributesToDocumentsRelationToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_MULTI_ATTRIBUTES_DOCUMENTS);

        $table->addColumn('attribute', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('document', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->setPrimaryKey(['attribute', 'document'], 'attribute_document');
        $table->addOption('without_rowid', true);
        $table->addIndex(['document']);
    }

    private function addMultiAttributesToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_MULTI_ATTRIBUTES);

        $table->addColumn('id', Types::INTEGER)
            ->setNotnull(true)
            ->setAutoincrement(true)
        ;

        $table->addColumn('attribute', Types::STRING)
            ->setNotnull(true)
        ;

        $table->addColumn('string_value', Types::STRING)
            ->setNotnull(false)
        ;

        $table->addColumn('numeric_value', Types::FLOAT)
            ->setNotnull(false)
        ;

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['attribute', 'string_value']);
        $table->addUniqueIndex(['attribute', 'numeric_value']);
    }

    private function addPrefixesToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_PREFIXES);

        $table->addColumn('id', Types::INTEGER)
            ->setNotnull(true)
            ->setAutoincrement(true)
        ;

        $table->addColumn('prefix', Types::STRING)
            ->setNotnull(true)
        ;

        $table->addColumn('length', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('state', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['prefix', 'state', 'length']);
        $table->addIndex(['state']);
        $table->addIndex(['length']);
    }

    private function addPrefixesToTermsRelationToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_PREFIXES_TERMS);

        $table->addColumn('prefix', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('term', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->setPrimaryKey(['prefix', 'term']);
        $table->addOption('without_rowid', true);
        $table->addIndex(['term']);
    }

    private function addStateSetToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_STATE_SET);

        $table->addColumn('state', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->setPrimaryKey(['state']);
    }

    private function addTermsToDocumentsRelationToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_TERMS_DOCUMENTS);

        $table->addColumn('term', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('document', Types::INTEGER)
            ->setNotnull(true)
        ;

        $attributeType = ['*'] === $this->engine->getConfiguration()->getSearchableAttributes() ? Types::STRING : Types::INTEGER;
        $table->addColumn('attribute', $attributeType)
            ->setNotnull(true)
        ;

        $table->addColumn('position', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('start', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('end', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('folded', Types::BOOLEAN)
            ->setNotnull(true)
        ;

        $table->addIndex(['document']);
        // The occurrence key also supports term-driven searches.
        // Older DBAL versions use a named covering index to avoid a redundant primary-key index.
        $occurrenceKey = ['term', 'document', 'attribute', 'position', 'folded'];

        if (self::supportsWithoutRowid($this->engine->getConnection())) {
            $table->setPrimaryKey($occurrenceKey);
            $table->addOption('without_rowid', true);
        } else {
            $table->addUniqueIndex($occurrenceKey, self::INDEX_NAME_TERMS_DOCUMENTS_SEARCH);
        }
    }

    private function addTermsToSchema(Schema $schema): void
    {
        $table = $schema->createTable(self::TABLE_NAME_TERMS);

        $table->addColumn('id', Types::INTEGER)
            ->setNotnull(true)
            ->setAutoincrement(true)
        ;

        $table->addColumn('term', Types::STRING)
            ->setNotnull(true)
        ;

        $table->addColumn('state', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->addColumn('length', Types::INTEGER)
            ->setNotnull(true)
        ;

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['term', 'state', 'length']);
        $table->addIndex(['state']);
        $table->addIndex(['length']);
    }

    private function generateIndexUid(): string
    {
        return bin2hex(random_bytes(8));
    }

    private function getSchema(): Schema
    {
        $schema = new Schema();

        $this->addIndexInfoToSchema($schema);
        $this->addDocumentsToSchema($schema);
        $this->addMultiAttributesToSchema($schema);
        $this->addTermsToSchema($schema);
        $this->addPrefixesToSchema($schema);
        $this->addStateSetToSchema($schema);

        $this->addMultiAttributesToDocumentsRelationToSchema($schema);
        $this->addTermsToDocumentsRelationToSchema($schema);
        $this->addPrefixesToTermsRelationToSchema($schema);

        return $schema;
    }

    /**
     * @param array<string, mixed> $documentSchema
     */
    private function updateDocumentSchema(array $documentSchema): void
    {
        $this->documentSchema = $documentSchema;

        $this->engine->getIndexer()->recordChange(
            function () use ($documentSchema): void {
                $this->updateSchema();

                $this->engine->getBulkUpserterFactory()
                    ->create(BulkUpsertConfig::create(
                        self::TABLE_NAME_INDEX_INFO,
                        ['key', 'value'],
                        [
                            ['documentSchema', json_encode($documentSchema)],
                        ],
                        ['key'],
                        ConflictMode::Update,
                    ))
                    ->execute()
                ;
            },
        );
    }

    private function updateSchema(): void
    {
        $connection = $this->engine->getConnection();
        $schemaManager = $connection->createSchemaManager();
        $comparator = $schemaManager->createComparator();

        // Schema changes invalidate query planner statistics; drop them before introspecting
        $connection->executeStatement('DROP TABLE IF EXISTS sqlite_stat1');
        $connection->executeStatement('DROP TABLE IF EXISTS sqlite_stat4');

        $schema = $schemaManager->introspectSchema();
        if ($schema->hasTable(self::TABLE_NAME_DOCUMENTS_MIGRATION)) {
            // The migration still needs its source rows after this schema sync.
            $schema->dropTable(self::TABLE_NAME_DOCUMENTS_MIGRATION);
        }

        $schemaDiff = $comparator->compareSchemas($schema, $this->getSchema());
        $schemaManager->alterSchema($schemaDiff);
        $this->termsDocumentsSearchIndexName = null;
    }
}
