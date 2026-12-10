<?php

/**
 * @file classes/services/queryBuilders/PKPStatsSushiQueryBuilder.php
 *
 * Copyright (c) 2022 Simon Fraser University
 * Copyright (c) 2022 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPStatsSushiQueryBuilder
 *
 * @ingroup query_builders
 *
 * @brief Helper class to construct a query to fetch COUNTER stats records from the
 *  metrics_counter_submission_monthly or metrics_counter_submission_institution_monthly table.
 */

namespace PKP\services\queryBuilders;

use APP\statistics\StatisticsHelper;
use APP\submission\Submission;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PKP\config\Config;
use PKP\plugins\Hook;

class PKPStatsSushiQueryBuilder extends PKPStatsQueryBuilder
{
    /** The COUNTER daily tables with their monthly tables */
    protected const MONTHLY_TABLES = [
        'metrics_counter_submission_daily' => 'metrics_counter_submission_monthly',
        'metrics_counter_submission_institution_daily' => 'metrics_counter_submission_institution_monthly',
    ];

    /** Include records for the submissions that have these years of publications (YOP) */
    protected array $yearsOfPublication = [];

    /**Include records for these submissions */
    protected array $submissionIds = [];

    /**Include records for this institution */
    protected int $institutionId = 0;

    /**
     * Set the year of publication (YOP) of submissions to get records for
     */
    public function filterByYOP(array $yearsOfPublication): self
    {
        $this->yearsOfPublication = $yearsOfPublication;
        return $this;
    }

    /**
     * Set the submissions to get records for
     */
    public function filterBySubmissions(array $submissionIds): self
    {
        $this->submissionIds = $submissionIds;
        return $this;
    }

    /**
     * Set the institution to get records for
     */
    public function filterByInstitution(int $institutionId): self
    {
        $this->institutionId = $institutionId;
        return $this;
    }

    /**
     * @copydoc PKPStatsQueryBuilder::getSum()
     */
    public function getSum(array $groupBy = []): Builder
    {
        $selectColumns = $groupBy;
        $q = $this->_getObject();
        // consider YOP
        if (in_array('YOP', $selectColumns)) {
            // left join the table publications, if the filter is not set i.e. the left join is not considered yet in _getObject()
            if (empty($this->yearsOfPublication)) {
                $q->leftJoin('publications as p', function ($q) {
                    $q->on('p.submission_id', '=', 'm.submission_id')
                        ->whereIn('p.publication_id', function ($q) {
                            $q->selectRaw('MIN(p2.publication_id)')
                                ->from('publications as p2')
                                ->where('p2.status', Submission::STATUS_PUBLISHED)
                                ->where('p2.submission_id', '=', DB::raw('m.submission_id'));
                        });
                });
            }
            foreach ($selectColumns as $i => $selectColumn) {
                if ($selectColumn == 'YOP') {
                    if (substr(Config::getVar('database', 'driver'), 0, strlen('postgres')) === 'postgres') {
                        $selectColumns[$i] = DB::raw('EXTRACT(YEAR FROM p.date_published) as "YOP"');
                    } else {
                        $selectColumns[$i] = DB::raw('YEAR(STR_TO_DATE(p.date_published, "%Y-%m-%d")) as YOP');
                    }
                    break;
                }
            }
        }

        // Build the select and group by clauses.
        if (!empty($selectColumns)) {
            $q->select($selectColumns);
            if (!empty($groupBy)) {
                $q->groupBy($groupBy);
            }
        }
        $counterMetricsColumns = StatisticsHelper::getCounterMetricsColumns();
        foreach ($counterMetricsColumns as $counterMetricsColumn) {
            $q->addSelect(DB::raw("SUM({$counterMetricsColumn}) AS {$counterMetricsColumn}"));
        }
        return $q;
    }

    /**
     * @copydoc PKPStatsQueryBuilder::_getObject()
     *
     * @hook StatsSushi::queryObject [[&$q, $this]]
     */
    protected function _getObject(): Builder
    {
        if ($this->institutionId === 0) {
            $q = DB::table('metrics_counter_submission_monthly as m');
        } else {
            $q = DB::table('metrics_counter_submission_institution_monthly as m');
        }

        if (!empty($this->yearsOfPublication)) {
            $q->leftJoin('publications as p', function ($q) {
                $q->on('p.submission_id', '=', 'm.submission_id')
                    ->whereIn('p.publication_id', function ($q) {
                        $q->selectRaw('MIN(p2.publication_id)')
                            ->from('publications as p2')
                            ->where('p2.status', Submission::STATUS_PUBLISHED)
                            ->where('p2.submission_id', '=', DB::raw('m.submission_id'));
                    });
            });
            foreach ($this->yearsOfPublication as $yop) {
                if (preg_match('/\d{4}/', $yop)) {
                    if (substr(Config::getVar('database', 'driver'), 0, strlen('postgres')) === 'postgres') {
                        $q->where(DB::raw('EXTRACT(YEAR FROM p.date_published)'), '=', $yop);
                    } else {
                        $q->where(DB::raw('YEAR(STR_TO_DATE(p.date_published, "%Y-%m-%d"))'), '=', $yop);
                    }
                } elseif (preg_match('/\d{4}-\d{4}/', $yop)) {
                    $years = explode('-', $yop);
                    if (substr(Config::getVar('database', 'driver'), 0, strlen('postgres')) === 'postgres') {
                        $q->whereBetween(DB::raw('EXTRACT(YEAR FROM p.date_published)'), $years);
                    } else {
                        $q->whereBetween(DB::raw('YEAR(STR_TO_DATE(p.date_published, "%Y-%m-%d"))'), $years);
                    }
                }
            }
        }

        if (!empty($this->contextIds)) {
            $q->whereIn('m.' . StatisticsHelper::STATISTICS_DIMENSION_CONTEXT_ID, $this->contextIds);
        }

        if (!empty($this->submissionIds)) {
            $q->whereIn('m.' . StatisticsHelper::STATISTICS_DIMENSION_SUBMISSION_ID, $this->submissionIds);
        }

        if ($this->institutionId !== 0) {
            $q->where('m.' . StatisticsHelper::STATISTICS_DIMENSION_INSTITUTION_ID, '=', $this->institutionId);
        }

        $q->whereBetween('m.' . StatisticsHelper::STATISTICS_DIMENSION_MONTH, [date_format(date_create($this->dateStart), 'Ym'), date_format(date_create($this->dateEnd), 'Ym')]);

        Hook::call('StatsSushi::queryObject', [&$q, $this]);

        return $q;
    }

    /**
     * Do usage stats data already exist for the given month
     * Consider only the table metrics_counter_submission_monthly, because
     * it always contains data, while metrics_counter_submission_institution_monthly
     * could not contain data.
     *
     * @param string $month Month in the form YYYYMM
     */
    public function monthExists(string $month): bool
    {
        return DB::table('metrics_counter_submission_monthly as m')
            ->where(StatisticsHelper::STATISTICS_DIMENSION_MONTH, $month)->exists();
    }

    /**
     * Were the daily usage stats of the given month deleted already, in a table that has monthly usage stats of the month.
     * Each table on its own: they are deleted one by one, and the institution tables can be empty.
     *
     * @param string $month Month in the form YYYYMM
     */
    public function dailyMetricsDeleted(string $month): bool
    {
        foreach (self::MONTHLY_TABLES as $dailyTable => $monthlyTable) {
            if (DB::table($monthlyTable)->where(StatisticsHelper::STATISTICS_DIMENSION_MONTH, $month)->exists() && !$this->dailyRowsExist($dailyTable, $month)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Delete daily usage stats for a month
     *
     * @param string $month Month in the form YYYYMM
     *
     * @deprecated 3.5 Use deleteCompiledDailyMetrics(), which keeps the daily usage metrics if the monthly ones were not compiled from them.
     */
    public function deleteDailyMetrics(string $month): void
    {
        $this->whereDateInMonth(DB::table('metrics_counter_submission_daily'), $month)->delete();
        $this->whereDateInMonth(DB::table('metrics_counter_submission_institution_daily'), $month)->delete();
    }

    /**
     * Compile the monthly usage metrics of a month from its daily usage metrics.
     * Each table on its own: without daily metrics in a month whose daily metrics can already be deleted,
     * its existing monthly metrics are kept.
     *
     * @param string $month Month in the form YYYYMM
     */
    public function compileMonthlyMetrics(string $month): void
    {
        foreach (self::MONTHLY_TABLES as $dailyTable => $monthlyTable) {
            if (!$this->dailyRowsExist($dailyTable, $month) && $this->dailyRowsMayBeDeleted($month)) {
                continue;
            }
            // If the job stops in between, the old monthly metrics remain
            DB::transaction(function () use ($dailyTable, $monthlyTable, $month) {
                DB::table($monthlyTable)->where('month', $month)->delete();
                $this->addMonthlyMetricsOfTable($dailyTable, $month);
            });
        }
    }

    /**
     * Delete the daily usage metrics of a month, but only if the monthly usage metrics were compiled from them.
     * Otherwise they are needed to compile the monthly usage metrics again.
     * Each table is checked and deleted on its own, so a table that is done stays done.
     *
     * @param string $month Month in the form YYYYMM
     * @param ?string $dailyTable One of the COUNTER daily tables, or null for both
     *
     * @return bool False if the daily usage metrics of a table are kept because they differ from the monthly ones
     */
    public function deleteCompiledDailyMetrics(string $month, ?string $dailyTable = null): bool
    {
        $monthlyTables = self::MONTHLY_TABLES;
        if ($dailyTable !== null) {
            $monthlyTables = [$dailyTable => $monthlyTables[$dailyTable]];
        }
        $deleted = true;
        foreach ($monthlyTables as $daily => $monthly) {
            $deleted = $this->deleteCompiledDailyRows($daily, $monthly, StatisticsHelper::getCounterMetricsColumns(), $month) && $deleted;
        }
        return $deleted;
    }

    /**
     * Get the months that have daily usage metrics before the given date
     *
     * @param string $date Date in the form YYYY-MM-DD
     * @param ?string $dailyTable One of the COUNTER daily tables, or null for both
     *
     * @return string[] Months in the form YYYYMM
     */
    public function getDailyMetricsMonthsBefore(string $date, ?string $dailyTable = null): array
    {
        $dailyTables = $dailyTable === null ? array_keys(self::MONTHLY_TABLES) : [$dailyTable];
        $months = array_unique(array_merge(...array_map(fn (string $table) => $this->getDailyRowsMonthsBefore($table, $date), $dailyTables)));
        sort($months);
        return $months;
    }

    /**
     * Delete monthly usage metrics for a month
     *
     * @param string $month Month in the form YYYYMM
     */
    public function deleteMonthlyMetrics(string $month): void
    {
        DB::table('metrics_counter_submission_monthly')->where('month', $month)->delete();
        DB::table('metrics_counter_submission_institution_monthly')->where('month', $month)->delete();
    }

    /**
     * Aggregate daily usage metrics by a month
     *
     * @param string $month Month in the form YYYYMM
     */
    public function addMonthlyMetrics(string $month): void
    {
        foreach (array_keys(self::MONTHLY_TABLES) as $dailyTable) {
            $this->addMonthlyMetricsOfTable($dailyTable, $month);
        }
    }

    /**
     * Aggregate the daily usage metrics of one COUNTER daily table by a month
     *
     * @param string $month Month in the form YYYYMM
     */
    protected function addMonthlyMetricsOfTable(string $dailyTable, string $month): void
    {
        // Construct the SQL part depending on the DB
        $monthFormatSql = "CAST(DATE_FORMAT(csd.date, '%Y%m') AS UNSIGNED)";
        if (substr(Config::getVar('database', 'driver'), 0, strlen('postgres')) === 'postgres') {
            $monthFormatSql = "to_char(csd.date, 'YYYYMM')::integer";
        }
        // Get the application specific metrics columns
        $counterMetricsColumns = StatisticsHelper::getCounterMetricsColumns();
        // SQL part for the select sub-statement creates the SUM for each metrics column, and then connects them with ','
        $selectSql = implode(', ', array_map(fn ($value): string => 'SUM(csd.' . $value . ')', $counterMetricsColumns));

        $groupColumns = $dailyTable === 'metrics_counter_submission_institution_daily'
            ? ['context_id', 'submission_id', 'institution_id']
            : ['context_id', 'submission_id'];
        $groupSql = implode(', ', array_map(fn (string $column) => "csd.{$column}", $groupColumns));

        $selectDaily = $this->whereDateInMonth(DB::table("{$dailyTable} as csd"), $month, 'csd.date')
            ->select(DB::raw("{$groupSql}, {$monthFormatSql} as csdmonth, {$selectSql}"))
            ->groupBy(DB::raw("{$groupSql}, csdmonth"));
        DB::table(self::MONTHLY_TABLES[$dailyTable])->insertUsing(array_merge($groupColumns, ['month'], $counterMetricsColumns), $selectDaily);
    }
}
