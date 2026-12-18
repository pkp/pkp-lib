<?php

/**
 * @file classes/services/queryBuilders/PKPStatsQueryBuilder.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPStatsQueryBuilder
 *
 * @ingroup query_builders
 *
 * @brief Base class for statistics query builders.
 */

namespace PKP\services\queryBuilders;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PKP\config\Config;
use PKP\statistics\PKPStatisticsHelper;

abstract class PKPStatsQueryBuilder
{
    /** Include records for these contexts */
    protected array $contextIds = [];

    /** Include records from this date or before. Default: yesterday's date */
    protected string $dateEnd;

    /** Include records from this date or after. Default: PKPStatisticsHelper::STATISTICS_EARLIEST_DATE */
    protected string $dateStart;

    /** The count of records to return */
    protected int $limit = 0;

    /** The offset of records to return */
    protected int $offset = 0;


    /**
     * Set the contexts to get records for
     */
    public function filterByContexts(array $contextIds): self
    {
        $this->contextIds = $contextIds;
        return $this;
    }

    /**
     * Set the date before which to get records
     *
     * @param string $dateEnd YYYY-MM-DD
     *
     */
    public function before(string $dateEnd): self
    {
        $this->dateEnd = $dateEnd;
        return $this;
    }

    /**
     * Set the date after which to get records
     *
     * @param string $dateStart YYYY-MM-DD
     *
     */
    public function after(string $dateStart): self
    {
        $this->dateStart = $dateStart;
        return $this;
    }

    /**
     * Set the count of records to return
     */
    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    /**
     * Set the offset of records to return
     */
    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    /**
     * Get the sum of all matching records
     *
     * Use this method to get the total X views. Pass a
     * $groupBy argument to get the total X views for each
     * object, grouped by one or more columns.
     *
     * @param array $groupBy One or more columns to group by
     *
     */
    public function getSum(array $groupBy = []): Builder
    {
        $selectColumns = $groupBy;
        $selectColumns = $this->getSelectColumns($selectColumns);

        $q = $this->_getObject();
        // Build the select and group by clauses.
        if (!empty($selectColumns)) {
            $q->select($selectColumns);
            if (!empty($groupBy)) {
                $q->groupBy($groupBy);
            }
        }
        $q->addSelect(DB::raw('SUM(metric) AS metric'));

        return $q;
    }

    /**
     * Generate a query object based on the configured conditions.
     *
     * Public methods should call this method to set up the query
     * object and apply any additional selection, grouping and
     * ordering conditions.
     */
    abstract protected function _getObject(): Builder;

    /**
     * Get appropriate SQL code for columns in the select part of the query
     */
    protected function getSelectColumns(array $selectColumns): array
    {
        if (!in_array(PKPStatisticsHelper::STATISTICS_DIMENSION_YEAR, $selectColumns)
            && !in_array(PKPStatisticsHelper::STATISTICS_DIMENSION_MONTH, $selectColumns)
            && !in_array(PKPStatisticsHelper::STATISTICS_DIMENSION_DAY, $selectColumns)) {
            return $selectColumns;
        }
        foreach ($selectColumns as $i => $selectColumn) {
            if ($selectColumn == PKPStatisticsHelper::STATISTICS_DIMENSION_YEAR) {
                if (substr(Config::getVar('database', 'driver'), 0, strlen('postgres')) === 'postgres') {
                    // date_trunc: Values of type date are cast automatically to timestamp. So cast them back to date.
                    $selectColumns[$i] = DB::raw("date_trunc('year', date)::timestamp::date AS year");
                } else {
                    $selectColumns[$i] = DB::raw("date_format(date, '%Y-01-01') AS year");
                }
                break;
            } elseif ($selectColumn == PKPStatisticsHelper::STATISTICS_DIMENSION_MONTH) {
                if (substr(Config::getVar('database', 'driver'), 0, strlen('postgres')) === 'postgres') {
                    // date_trunc: Values of type date are cast automatically to timestamp. So cast them back to date.
                    $selectColumns[$i] = DB::raw("date_trunc('month', date)::timestamp::date AS month");
                } else {
                    $selectColumns[$i] = DB::raw("date_format(date, '%Y-%m-01') AS month");
                }
                break;
            } elseif ($selectColumn == PKPStatisticsHelper::STATISTICS_DIMENSION_DAY) {
                $selectColumns[$i] = DB::raw('date AS day');
                break;
            }
        }
        return $selectColumns;
    }

    /**
     * Limit the query to the dates of the month.
     * A range on the date column, instead of a function on it, so that the date index can be used.
     *
     * @param string $month Month in the form YYYYMM
     */
    protected function whereDateInMonth(Builder $q, string $month, string $column = 'date'): Builder
    {
        $firstDay = date('Y-m-d', strtotime($month . '01'));
        return $q->where($column, '>=', $firstDay)
            ->where($column, '<', date('Y-m-d', strtotime($firstDay . ' +1 month')));
    }

    /**
     * Can the daily rows of the month be deleted already: then a month without daily rows can still have monthly ones.
     * Only months before the last one: the current and last month always keep their daily rows.
     *
     * @param string $month Month in the form YYYYMM
     */
    protected function dailyRowsMayBeDeleted(string $month): bool
    {
        return $month < date('Ym', strtotime('first day of last month'));
    }

    /**
     * Delete the daily rows of a month, but only if the monthly rows were compiled from them
     *
     * @param string[] $columns The metric columns to compare
     * @param string $month Month in the form YYYYMM
     *
     * @return bool False if the daily rows are kept because they differ from the monthly ones
     */
    protected function deleteCompiledDailyRows(string $dailyTable, string $monthlyTable, array $columns, string $month): bool
    {
        if (!$this->dailyRowsExist($dailyTable, $month)) {
            return true;
        }
        if (!$this->dailyRowsMatchMonthly($dailyTable, $monthlyTable, $columns, $month)) {
            return false;
        }
        $this->whereDateInMonth(DB::table($dailyTable), $month)->delete();
        return true;
    }

    /**
     * Do daily metrics exist in the table for the given month
     *
     * @param string $month Month in the form YYYYMM
     */
    protected function dailyRowsExist(string $dailyTable, string $month): bool
    {
        return $this->whereDateInMonth(DB::table($dailyTable), $month)->exists();
    }

    /**
     * Get the months of the daily metrics in the table before the given date
     *
     * @param string $date Date in the form YYYY-MM-DD
     *
     * @return string[] Months in the form YYYYMM
     */
    protected function getDailyRowsMonthsBefore(string $dailyTable, string $date): array
    {
        return DB::table($dailyTable)
            ->where('date', '<', $date)
            ->distinct()
            ->pluck('date')
            ->map(fn (string $day) => date('Ym', strtotime($day)))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Are the sums of the metrics columns of the month the same in the daily and in the monthly table,
     * i.e. were the monthly metrics compiled from exactly these daily metrics
     *
     * @param string[] $columns The metrics columns
     * @param string $month Month in the form YYYYMM
     */
    protected function dailyRowsMatchMonthly(string $dailyTable, string $monthlyTable, array $columns, string $month): bool
    {
        $sums = implode(', ', array_map(fn (string $column) => "COALESCE(SUM({$column}), 0) AS {$column}", $columns));
        $daily = $this->whereDateInMonth(DB::table($dailyTable)->selectRaw($sums), $month)->first();
        $monthly = DB::table($monthlyTable)
            ->selectRaw($sums)
            ->where('month', $month)
            ->first();
        foreach ($columns as $column) {
            if ((int) $daily->{$column} !== (int) $monthly->{$column}) {
                return false;
            }
        }
        return true;
    }
}
