<?php

/**
 * @file jobs/statistics/UsageStatsJob.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsJob
 *
 * @ingroup jobs
 *
 * @brief Base class of all usage stats jobs, so that Repo::job()->hasUsageStatsJobs() finds them all.
 *  They must be in a jobs\statistics namespace.
 */

namespace PKP\jobs\statistics;

use APP\statistics\StatisticsHelper;
use Closure;
use PKP\db\DAORegistry;
use PKP\jobs\BaseJob;
use PKP\statistics\PKPTemporaryTotalsDAO;
use PKP\task\FileLoader;

abstract class UsageStatsJob extends BaseJob
{
    /**
     * A timed-out query keeps running in the database: fail the job and stop the chain
     * instead of starting the same query again next to it.
     */
    public bool $failOnTimeout = true;

    /**
     * Most of these jobs work on one log file and take longer the bigger it is;
     * CompileMonthlyMetrics and DeleteCompiledDailyMetrics work on a month of daily metrics and take longer the bigger the site is.
     * At most 600: the database queue's retry_after is 610, a job running longer would be started again.
     */
    public int $timeout = 600;

    /**
     * Skip a job of a log file if a later job chain has already finished with the log file,
     * e.g. when a failed job is retried after the log file was processed again.
     * Otherwise e.g. ProcessUsageStatsLogFile would not find the file any more, and the compile jobs
     * would delete the log file's metrics and find no temporary records to add.
     * A skipped job counts as done, so the chain continues.
     * Without temporary records but not archived, the job runs: e.g. a reprocessed day with only bots
     * must lose its old metrics.
     */
    public function middleware(): array
    {
        if (!property_exists($this, 'loadId')) {
            return [];
        }
        return [
            function (object $job, Closure $next) {
                $temporaryTotalsDao = DAORegistry::getDAO('TemporaryTotalsDAO'); /** @var PKPTemporaryTotalsDAO $temporaryTotalsDao */
                if ($temporaryTotalsDao->hasRecords($this->loadId) || !$this->isLogFileArchived($this->loadId)) {
                    $next($job);
                }
            },
        ];
    }

    /**
     * Has a job chain already finished with the log file, i.e. moved it from dispatch to archive
     */
    protected function isLogFileArchived(string $loadId): bool
    {
        $usageStatsDir = StatisticsHelper::getUsageStatsDirPath();
        $archiveFilePath = $usageStatsDir . '/' . FileLoader::FILE_LOADER_PATH_ARCHIVE . '/' . $loadId;
        return !file_exists($usageStatsDir . '/' . FileLoader::FILE_LOADER_PATH_DISPATCH . '/' . $loadId)
            && (file_exists($archiveFilePath) || file_exists($archiveFilePath . '.gz'));
    }
}
