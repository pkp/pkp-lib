<?php

/**
 * @file classes/tasks/PKPUsageStatsLoader.php
 *
 * Copyright (c) 2022 Simon Fraser University
 * Copyright (c) 2022 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPUsageStatsLoader
 *
 * @ingroup tasks
 *
 * @brief Scheduled task to extract transform and load usage statistics data into database.
 */

namespace PKP\task;

use APP\core\Application;
use APP\facades\Repo;
use APP\statistics\StatisticsHelper;
use DateTimeImmutable;
use Illuminate\Support\Facades\Bus;
use PKP\config\Config;
use PKP\file\FileManager;
use PKP\jobs\statistics\CompileMonthlyMetrics;
use PKP\jobs\statistics\DeleteCompiledDailyMetrics;
use PKP\scheduledTask\ScheduledTaskHelper;
use PKP\site\Site;
use Throwable;

abstract class PKPUsageStatsLoader extends FileLoader
{
    /**
     * If the log files should be automatically moved to te stage folder.
     * This is the case for daily log file processing.
     * This is not the case if the whole month is reprocessed - all log files for the given month should be manually placed in the stage folder.
     */
    private bool $autoStage;

    /** List of months the processed daily log files are from, to consider for monthly aggregation */
    private array $months = [];

    /** List of log files that needs to be processed within this scheduled task, and the jobs needs to be chained for. */
    private array $logFiles = [];

    /** The month to reprocess with the CLI script, in the form YYYYMM */
    private ?string $reprocessMonth = null;

    /** Was a job chain dispatched */
    private bool $jobsDispatched = false;

    /**
     * Constructor.
     */
    public function __construct(array $args)
    {
        $this->autoStage = true;

        // if log files for a whole month should be reprocessed,
        // the month is given as parameter
        if (!empty($args)) {
            $this->reprocessMonth = current($args);
            $reprocessFiles = $this->getStagedFilesByMonth($this->reprocessMonth);
            $this->setOnlyConsiderFiles($reprocessFiles);
            $this->autoStage = false;
        }

        // shall the archived log files be compressed
        $site = Application::get()->getRequest()->getSite();
        if ($site->getData('compressStatsLogs')) {
            $this->setCompressArchives(true);
        }

        // Define the base filesystem path.
        $basePath = StatisticsHelper::getUsageStatsDirPath();
        $args[0] = $basePath;
        parent::__construct($args);

        $this->checkFolderStructure(true);
    }

    /**
     * @copydoc FileLoader::getName()
     */
    public function getName(): string
    {
        return __('admin.scheduledTask.usageStatsLoader');
    }

    /**
     * Did the last run dispatch a job chain
     */
    public function areJobsDispatched(): bool
    {
        return $this->jobsDispatched;
    }

    /**
     * Get the jobs needed to process a usage stats log file and compile the stats.
     * The jobs have to be in the right execution order.
     *
     * @return BaseJob[]
     */
    abstract protected function getFileJobs(string $filePath, Site $site): array;

    /**
     * @copydoc FileLoader::executeActions()
     */
    protected function executeActions(): bool
    {
        // Reported here too, because the jobs can only write to the PHP error log
        $userAgentsFile = Config::getVar('statistics', 'user_agents_file');
        if ($userAgentsFile && !is_readable($userAgentsFile)) {
            $this->addExecutionLogEntry(__('admin.job.processLogFile.userAgentsFileNotReadable', ['file' => $userAgentsFile]), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
        }

        // No new job chain while usage stats jobs are still in the queue: two chains would work on the same tables and months
        if (Repo::job()->hasUsageStatsJobs()) {
            $this->addExecutionLogEntry(__('admin.scheduledTask.usageStatsLoader.jobsInQueue'), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);
            return true;
        }

        // Without files of the month, the empty list of files would let all staged files be processed
        if ($this->reprocessMonth !== null && empty($this->getOnlyConsiderFiles())) {
            $this->addExecutionLogEntry(__('admin.scheduledTask.usageStatsLoader.noLogFilesOfMonth', ['month' => $this->reprocessMonth, 'directory' => $this->getStagePath()]), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
            return false;
        }

        // It's possible that the processing directory has files that
        // were being processed but the php process was stopped before
        // finishing the processing, or there may be a concurrent process running.
        // Warn the user if this is the case.
        $processingDirFiles = glob($this->getProcessingPath() . '/' . '*');
        $processingDirError = is_array($processingDirFiles) && count($processingDirFiles);
        // If the processing directory is not empty log that message
        if ($processingDirError) {
            $this->addExecutionLogEntry(__('admin.scheduledTask.usageStatsLoader.processingPathNotEmpty', ['directory' => $this->getProcessingPath()]), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
        }
        if ($this->autoStage) {
            $this->autoStage();
        }
        $processFilesResult = parent::executeActions();

        $site = Application::get()->getRequest()->getSite();
        $jobs = [];
        foreach ($this->logFiles as $filePath) {
            $jobsPerFile = $this->getFileJobs($filePath, $site);
            $jobs = array_merge($jobs, $jobsPerFile);
        }
        $lastMonth = date('Ym', strtotime('first day of last month'));
        $deleteJobs = [];
        foreach ($this->months as $month) {
            $jobs[] = new CompileMonthlyMetrics($month);
            // Only for a reprocessed older month: the current and last month still get daily usage stats
            if ($month < $lastMonth) {
                $deleteJobs = array_merge($deleteJobs, DeleteCompiledDailyMetrics::forMonth($month));
            }
        }
        // Last, so that a failed deletion does not stop the compilation of another month
        $jobs = array_merge($jobs, $deleteJobs);
        // Bus::chain() cannot accept an empty array
        if (!empty($jobs)) {
            // Only together with the chain that compiles the reprocessed month again: a table without
            // reprocessed daily usage stats, e.g. without institutions now, would else keep its old monthly ones
            if ($this->reprocessMonth !== null && in_array($this->reprocessMonth, $this->months)) {
                app()->get('sushiStats')->deleteMonthlyMetrics($this->reprocessMonth);
                app()->get('geoStats')->deleteMonthlyMetrics($this->reprocessMonth);
            }
            // A failed job stops the whole chain, so all log files of this run can be affected
            $logFiles = $this->logFiles;
            Bus::chain($jobs)
                ->catch(static function (Throwable $e) use ($logFiles) {
                    error_log(__('admin.scheduledTask.usageStatsLoader.jobChainFailed', [
                        'files' => implode(', ', $logFiles),
                        'error' => $e->getMessage(),
                    ]));
                })
                ->dispatch();
            $this->jobsDispatched = true;

            $this->addExecutionLogEntry(__(
                'admin.scheduledTask.usageStatsLoader.jobDispatched'
            ), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);
        }

        return (!$processingDirError && $processFilesResult);
    }

    /**
     * Has the log file name a valid date, as in usage_events_YYYYMMDD.log
     */
    protected function isLogFileNameValid(string $loadId): bool
    {
        $date = substr($loadId, -12, 8);
        $logFileDate = DateTimeImmutable::createFromFormat('!Ymd', $date);
        if (!$logFileDate || $logFileDate->format('Ymd') !== $date) {
            $this->addExecutionLogEntry(__(
                'admin.scheduledTask.usageStatsLoader.invalidLogFileName',
                ['file' => $loadId]
            ), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
            return false;
        }
        return true;
    }

    /**
     * Check if the log file's date is later than the first installation of the new log file format,
     * so that the log file can be processed.
     */
    protected function isDateValid(string $loadId): bool
    {
        $date = substr($loadId, -12, 8);
        // Get the date when the version that uses the new log file format (and COUNTER R5) is installed.
        // Only the log files later than that day can be (regularly) processed here.
        $statsService = app()->get('sushiStats');
        $dateR5Installed = date('Ymd', strtotime($statsService->getEarliestDate()));
        if ($date < $dateR5Installed) {
            // the log file is in old log file format
            // return the file to staging and
            // log the error
            $this->addExecutionLogEntry(__(
                'admin.scheduledTask.usageStatsLoader.veryOldLogFile',
                ['file' => $loadId]
            ), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
            return false;
        }
        return true;
    }

    /**
     * Check if the log file can be added to the stats of its month.
     * A month before last month with monthly stats is compiled again from its daily stats,
     * so they must all still be there: not if they are not kept, or if they were deleted already.
     * Else, return the file to staging and log the error that
     * the CLI script for reprocessing should be called.
     * Not called for log files reprocessed with the CLI script.
     */
    protected function isMonthValid(string $loadId, string $month): bool
    {
        $lastMonth = date('Ym', strtotime('first day of last month'));
        if ($month >= $lastMonth) {
            return true;
        }
        $keepDailyUsageStats = Application::get()->getRequest()->getSite()->getData('keepDailyUsageStats');
        // Each on its own: geo stats can be switched off
        foreach ([app()->get('sushiStats'), app()->get('geoStats')] as $statsService) {
            if ($statsService->monthExists($month) && (!$keepDailyUsageStats || $statsService->dailyMetricsDeleted($month))) {
                $this->addExecutionLogEntry(__(
                    'admin.scheduledTask.usageStatsLoader.monthExists',
                    ['file' => $loadId]
                ), ScheduledTaskHelper::SCHEDULED_TASK_MESSAGE_TYPE_ERROR);
                return false;
            }
        }
        return true;
    }

    /**
     * Add the log file's month to the list of months to be considered for the
     * stats aggregation after the current log files are processed.
     */
    protected function considerMonthForStatsAggregation(string $month): void
    {
        if (!in_array($month, $this->months)) {
            $this->months[] = $month;
        }
    }

    /**
     * @copydoc FileLoader::processFile()
     * The file name MUST be of form usage_events_YYYYMMDD.log
     * If the function successfully finishes, the file will be archived.
     */
    protected function processFile(string $filePath): bool|int
    {
        $loadId = basename($filePath);
        $month = substr($loadId, -12, 6);
        // Also when reprocessing: the jobs need the date of the log file
        if (!$this->isLogFileNameValid($loadId)) {
            return self::FILE_LOADER_RETURN_TO_STAGING;
        }
        // Not when reprocessing with the CLI tool, then only the month's files get here.
        // Not by the file name: an archived .log.gz arrives decompressed as .log.
        if ($this->reprocessMonth === null) {
            // Check if the log file is an old log file and if the stats for the month already exist
            if (!$this->isDateValid($loadId) || !$this->isMonthValid($loadId, $month)) {
                return self::FILE_LOADER_RETURN_TO_STAGING;
            }
        }
        // Add this log file to the list, so that all jobs, for all files can be chained.
        $this->logFiles[] = $loadId;
        // Add this log file's month to the list of months the stats need to be aggregated for.
        $this->considerMonthForStatsAggregation($month);
        return self::FILE_LOADER_RETURN_TO_DISPATCH;
    }

    /**
     * Auto stage usage stats log files, also moving files that
     * might be in processing folder to stage folder.
     */
    protected function autoStage(): void
    {
        // Copy all log files to stage directory, except the current day one.
        $fileManager = new FileManager();
        $logFiles = [];
        $logsDirFiles = glob($this->getUsageEventLogsPath() . '/*');
        if (is_array($logsDirFiles)) {
            $logFiles = array_merge($logFiles, $logsDirFiles);
        }
        // It's possible that the processing directory have files that
        // were being processed but the php process was stopped before
        // finishing the processing. Just copy them to the stage directory too.
        $processingDirFiles = glob($this->getProcessingPath() . '/*');
        if (is_array($processingDirFiles)) {
            $logFiles = array_merge($logFiles, $processingDirFiles);
        }

        foreach ($logFiles as $filePath) {
            if ($fileManager->fileExists($filePath)) {
                $filename = pathinfo($filePath, PATHINFO_BASENAME);
                $currentDayFilename = $this->getUsageEventCurrentDayLogName();
                if ($filename == $currentDayFilename) {
                    continue;
                }
                $this->moveFile(pathinfo($filePath, PATHINFO_DIRNAME), $this->getStagePath(), $filename);
            }
        }
    }

    /**
     * Get staged usage log files belonging to a month, that should be reprocessed
     */
    protected function getStagedFilesByMonth(string $month): array
    {
        $files = [];
        $stagePath = StatisticsHelper::getUsageStatsDirPath() . '/' . self::FILE_LOADER_PATH_STAGING;
        $stageDir = opendir($stagePath);
        while ($filename = readdir($stageDir)) {
            if (str_starts_with($filename, 'usage_events_' . $month)) {
                $files[] = $filename;
            }
        }
        return $files;
    }

    /**
     * Get the usage event logs directory path.
     */
    protected function getUsageEventLogsPath(): string
    {
        return StatisticsHelper::getUsageStatsDirPath() . '/usageEventLogs';
    }

    /**
     * Get current day usage event log name.
     */
    protected function getUsageEventCurrentDayLogName(): string
    {
        return 'usage_events_' . date('Ymd') . '.log';
    }
}
