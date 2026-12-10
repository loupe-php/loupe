<?php

declare(strict_types=1);

namespace Loupe\Loupe\Internal\Index\BulkUpserter;

use Doctrine\DBAL\Connection;
use Loupe\Loupe\Internal\Util;

class BulkUpserter
{
    private const MAX_ROWS_PER_BATCH = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly BulkUpsertConfig $bulkUpsertConfig,
        private readonly int $variableLimit,
    ) {
    }

    /**
     * @param array<mixed> $results
     *
     * @return array<string, array<mixed>>
     */
    public static function convertResultsToIndexedArray(array $results, string $indexColumn): array
    {
        $data = [];

        foreach ($results as $row) {
            \assert(isset($row[$indexColumn]) && \count($row) >= 2);

            $id = $row[$indexColumn];
            unset($row[$indexColumn]);

            $data[$id] = $row;
        }

        return $data;
    }

    /**
     * @param array<mixed> $results
     *
     * @return array<string|int, mixed>
     */
    public static function convertResultsToKeyValueArray(array $results): array
    {
        $data = [];

        foreach ($results as $row) {
            \assert(\count($row) >= 2);

            [$key, $value] = array_values($row);
            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * @return array<mixed>
     */
    public function execute(): array
    {
        $updateColumns = array_values(array_diff($this->bulkUpsertConfig->getRowColumns(), $this->bulkUpsertConfig->getUniqueColumns()));

        $results = [];

        foreach ($this->valueBatches() as [$tuples, $parameters]) {
            // Modern path: INSERT .. ON CONFLICT .. DO UPDATE [RETURNING]
            $results = [...$results, ...$this->executeModern($tuples, $parameters, $updateColumns)];
        }

        return $results;
    }

    /**
     * @return \Generator<int, array{string, list<string>}>
     */
    private function valueBatches(): \Generator
    {
        $rows = $this->bulkUpsertConfig->getRows();
        $offset = 0;
        $rowCount = \count($rows);

        while ($offset < $rowCount) {
            $tuples = [];
            $bindings = [];

            do {
                $bindingCount = \count($bindings);
                $tuple = $this->valueTuple($rows[$offset], $bindings, [] === $tuples);

                if (null === $tuple) {
                    // Retry this row in the next batch and discard its partial bindings
                    $bindings = \array_slice($bindings, 0, $bindingCount, true);
                    break;
                }

                $tuples[] = $tuple;
                ++$offset;
            } while ($offset < $rowCount && \count($tuples) < self::MAX_ROWS_PER_BATCH);

            // PHP converts canonical integer strings used as array keys to integers
            yield [implode(',', $tuples), array_map(strval(...), array_keys($bindings))];
        }
    }

    /**
     * @param array<int, mixed>         $row
     * @param array<int|string, string> $bindings
     */
    private function valueTuple(array $row, array &$bindings, bool $firstRow): string|null
    {
        $columns = $this->bulkUpsertConfig->getRowColumns();

        if (!array_is_list($row) || \count($row) !== \count($columns)) {
            $row = array_map(static fn (int $column): mixed => $row[$column] ?? null, array_keys($columns));
        }

        // Keep integers in place and share a binding for each distinct string in the batch
        foreach ($row as $column => $value) {
            if (\is_object($value)) {
                $value = json_decode(Util::encodeJson($value));
                $row[$column] = $value;
            }

            if (\is_int($value)) {
                continue;
            }

            if (\is_bool($value)) {
                $row[$column] = (int) $value;
                continue;
            }

            if (null === $value || \is_float($value)) {
                $row[$column] = Util::encodeJson($value);
                continue;
            }

            $text = \is_string($value) ? $value : Util::encodeJson($value);

            if (!isset($bindings[$text])) {
                if (\count($bindings) === $this->variableLimit) {
                    if (!$firstRow) {
                        return null;
                    }

                    // A single wide row cannot be split. Hex preserves arbitrary text, including NUL bytes
                    $row[$column] = "CAST(X'".bin2hex($text)."' AS TEXT)";
                    continue;
                }

                $bindings[$text] = '?'.(\count($bindings) + 1);
            }

            $row[$column] = $bindings[$text];
        }

        return '('.implode(',', $row).')';
    }

    /**
     * @param list<string>  $parameters
     * @param array<string> $updateColumns
     *
     * @return array<mixed>
     */
    private function executeModern(string $tuples, array $parameters, array $updateColumns): array
    {
        $conflictMode = $this->bulkUpsertConfig->getConflictMode();
        $returningColumns = $this->bulkUpsertConfig->getReturningColumns();

        // If returning columns are desired but there are no columns to update, this would not return any data.
        // Hence, we have to force an UPDATE SET with the unique columns.
        if ([] !== $returningColumns && [] === $updateColumns) {
            $conflictMode = ConflictMode::Update;
            $updateColumns = $this->bulkUpsertConfig->getUniqueColumns();
        }

        $sql = \sprintf(
            'INSERT INTO %s (%s) VALUES %s ON CONFLICT (%s) DO ',
            $this->bulkUpsertConfig->getTable(),
            implode(', ', $this->bulkUpsertConfig->getRowColumns()),
            $tuples,
            implode(', ', $this->bulkUpsertConfig->getUniqueColumns()),
        );

        $sql .= match ($conflictMode) {
            ConflictMode::Update => \sprintf('UPDATE SET %s', $this->updateSetExcluded($updateColumns)),
            ConflictMode::Ignore => 'NOTHING',
        };

        if ($this->bulkUpsertConfig->getChangeDetectingColumn()) {
            $sql .= \sprintf(
                ' WHERE %s.%s IS NOT excluded.%s',
                $this->bulkUpsertConfig->getTable(),
                $this->bulkUpsertConfig->getChangeDetectingColumn(),
                $this->bulkUpsertConfig->getChangeDetectingColumn(),
            );
        }

        if ([] === $returningColumns) {
            $this->connection->executeStatement($sql, $parameters);

            return [];
        }

        $sql .= ' RETURNING '.implode(', ', $this->bulkUpsertConfig->getReturningColumns());

        return $this->connection->executeQuery($sql, $parameters)->fetchAllAssociative();
    }

    /**
     * @param array<string> $columns
     */
    private function updateSetExcluded(array $columns): string
    {
        if ([] === $columns) {
            return 'NOTHING';
        }

        $parts = [];

        foreach ($columns as $column) {
            $parts[] = $column.' = excluded.'.$column;
        }

        return implode(', ', $parts);
    }
}
