<?php

/**
 * @file jobs/statistics/DeleteCompiledDailyMetrics.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DeleteCompiledDailyMetrics
 *
 * @ingroup jobs
 *
 * @brief Delete the daily geo and COUNTER usage stats of a month, if they should not be kept,
 *  but only if the monthly usage stats were compiled from exactly these daily usage stats
 *  and no log file of the month is left in dispatch.
 *  Otherwise they are needed to compile the monthly usage stats again, e.g. when a failed job is retried.
 */

namespace PKP\jobs\statistics;

use APP\statistics\StatisticsHelper;
use PKP\db\DAORegistry;
use PKP\site\SiteDAO;
use PKP\task\FileLoader;

class DeleteCompiledDailyMetrics extends UsageStatsJob
{
    public const DAILY_TABLES = [
        'metrics_submission_geo_daily',
        'metrics_counter_submission_daily',
        'metrics_counter_submission_institution_daily',
    ];

    /**
     * One job per daily table, so that each gets the whole timeout.
     * Dispatched on their own by the monthly task, so that a failed one does not stop the others;
     * at the end of the loader's job chain, so that a failed one only stops the other deletions.
     *
     * @param string $month In format YYYYMM
     *
     * @return DeleteCompiledDailyMetrics[]
     */
    public static function forMonth(string $month): array
    {
        return array_map(fn (string $dailyTable) => new static($month, $dailyTable), self::DAILY_TABLES);
    }

    /**
     * @param string $month In format YYYYMM
     */
    public function __construct(protected string $month, protected string $dailyTable)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        // From the database: the setting can change after the job was queued, and a queue worker keeps the site of the request
        $siteDao = DAORegistry::getDAO('SiteDAO'); /** @var SiteDAO $siteDao */
        if ($siteDao->getSite()->getData('keepDailyUsageStats')) {
            return;
        }
        if (!static::deleteFromTable($this->dailyTable, $this->month)) {
            error_log(__('admin.job.deleteCompiledDailyMetrics.notCompiled', ['table' => $this->dailyTable, 'month' => $this->month]));
        }
    }

    /**
     * Delete the compiled daily usage stats of the month from one of the DAILY_TABLES
     *
     * @param string $month In format YYYYMM
     *
     * @return bool False if they are kept because the monthly usage stats were not compiled from them,
     *  or because a log file of the month is still in dispatch
     */
    public static function deleteFromTable(string $dailyTable, string $month): bool
    {
        if (static::hasLogFilesInDispatch($month)) {
            return false;
        }
        return $dailyTable === 'metrics_submission_geo_daily'
            ? app()->get('geoStats')->deleteCompiledDailyMetrics($month)
            : app()->get('sushiStats')->deleteCompiledDailyMetrics($month, $dailyTable);
    }

    /**
     * Is a log file of the month still in dispatch, i.e. its job chain has not finished, e.g. because a job failed.
     * Its day can be missing in both the daily and the monthly usage stats, so that they match. When the job is retried,
     * the month is compiled again and needs the daily usage stats of all its days.
     *
     * @param string $month In format YYYYMM
     */
    protected static function hasLogFilesInDispatch(string $month): bool
    {
        $dispatchPath = StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_DISPATCH;
        return !empty(glob($dispatchPath . '/usage_events_' . $month . '*'));
    }
}
