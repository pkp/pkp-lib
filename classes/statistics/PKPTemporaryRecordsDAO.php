<?php

/**
 * @file classes/statistics/PKPTemporaryRecordsDAO.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPTemporaryRecordsDAO
 *
 * @ingroup statistics
 *
 * @brief Base class for the DAOs of the usage stats temporary tables, that remove double and unique clicks.
 */

namespace PKP\statistics;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;

abstract class PKPTemporaryRecordsDAO
{
    /** The name of the table */
    public string $table;

    /**
     * Update the database statistics of the table after a log file was loaded into it.
     * Otherwise they still describe the (almost) empty table and the database may read the whole table
     * for every row in the self-joins that remove double and unique clicks, which takes hours for crawlers.
     */
    protected function analyzeTable(): void
    {
        if (DB::connection() instanceof PostgresConnection) {
            DB::statement("ANALYZE {$this->table}");
        } else {
            // Unlike PostgreSQL's ANALYZE, ANALYZE TABLE returns a result set that must be read
            DB::select("ANALYZE TABLE {$this->table}");
        }
    }

    /**
     * Get the SQL condition that the date column $otherColumn is in the same clock hour as $column,
     * i.e. in the same user session as COUNTER defines it for unique metrics.
     * It is written as a range, so that an index on $otherColumn can be used.
     */
    protected function getSameHourCondition(string $column, string $otherColumn): string
    {
        $hourStart = DB::connection() instanceof PostgresConnection
            ? "date_trunc('hour', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m-%d %H:00:00')";
        return "{$otherColumn} >= {$hourStart} AND {$otherColumn} < {$hourStart} + INTERVAL '1' HOUR";
    }
}
