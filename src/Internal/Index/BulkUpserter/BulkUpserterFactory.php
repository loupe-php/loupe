<?php

declare(strict_types=1);

namespace Loupe\Loupe\Internal\Index\BulkUpserter;

use Loupe\Loupe\Internal\ConnectionPool;

class BulkUpserterFactory
{
    /**
     * Stay within the parameter limit of older SQLite builds.
     */
    public const VARIABLE_LIMIT = 999;

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    public function create(BulkUpsertConfig $bulkUpsertConfig): BulkUpserter
    {
        return new BulkUpserter(
            $this->connectionPool->loupeConnection,
            $bulkUpsertConfig,
            self::VARIABLE_LIMIT,
        );
    }
}
