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
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

abstract class PKPTemporaryRecordsDAO
{
    /** The name of the table */
    public string $table;

    /**
     * Get Laravel optimized array of data to insert into the table based on the log entry
     */
    abstract protected function getInsertData(object $entryData): array;

    /**
     * Add the passed usage statistic record.
     */
    public function insert(object $entryData, int $lineNumber, string $loadId): void
    {
        $this->insertEntries([$lineNumber => $entryData], $loadId);
    }

    /**
     * Add the passed usage statistic records with one statement.
     *
     * @param array<int,object> $entries Log entries by line number
     */
    public function insertEntries(array $entries, string $loadId): void
    {
        $rows = [];
        foreach ($entries as $lineNumber => $entryData) {
            $rows[] = [...$this->getInsertData($entryData), 'line_number' => $lineNumber, 'load_id' => $loadId];
        }
        DB::table($this->table)->insert($rows);
    }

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
     * Keep only the last click of each reader (IP + user agent) on the same item in the same clock hour,
     * i.e. in the same user session as COUNTER defines it for unique metrics.
     * The last clicks are found with one grouped query: comparing the clicks with each other
     * takes too long if a crawler clicks the same item thousands of times.
     *
     * @param string[] $itemColumns The columns that identify the item
     * @param string[] $nullColumns Consider only the clicks that have no value in these columns
     */
    protected function keepLastClicks(string $loadId, array $itemColumns, array $nullColumns = []): void
    {
        $this->analyzeTable();

        $clockHour = DB::connection() instanceof PostgresConnection
            ? "date_trunc('hour', %s)"
            : "DATE_FORMAT(%s, '%%Y-%%m-%%d %%H:00:00')";
        $columns = ['load_id', 'context_id', 'ip', 'user_agent', ...$itemColumns];

        $lastClicks = DB::table($this->table)
            ->select($columns)
            ->selectRaw(sprintf($clockHour, 'date') . ' AS clock_hour, MAX(line_number) AS last_line_number')
            ->where('load_id', '=', $loadId)
            ->whereNull($nullColumns)
            ->groupBy([...$columns, DB::raw(sprintf($clockHour, 'date'))])
            ->havingRaw('COUNT(*) > 1');

        DB::table("{$this->table} as clicks")
            ->joinSub($lastClicks, 'last_clicks', function (JoinClause $join) use ($columns, $clockHour) {
                foreach ($columns as $column) {
                    $join->on("clicks.{$column}", '=', "last_clicks.{$column}");
                }
                $join->on(DB::raw(sprintf($clockHour, 'clicks.date')), '=', 'last_clicks.clock_hour')
                    ->on('clicks.line_number', '<', 'last_clicks.last_line_number');
            })
            ->where('clicks.load_id', '=', $loadId)
            ->whereNull(array_map(fn (string $column) => "clicks.{$column}", $nullColumns))
            ->delete();
    }
}
