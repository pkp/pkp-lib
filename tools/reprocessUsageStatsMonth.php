<?php

/**
 * @file tools/reprocessUsageStatsMonth.php
 *
 * Copyright (c) 2022 Simon Fraser University
 * Copyright (c) 2022 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class reprocessUsageStatsMonth
 *
 * @ingroup tools
 *
 * @brief CLI tool to reprocess the usage stats log files for a month.
 */

use APP\facades\Repo;
use APP\tasks\UsageStatsLoader;
use PKP\scheduledTask\ScheduledTaskHelper;

require(dirname(__FILE__, 4) . '/tools/bootstrap.php');

class ReprocessUsageStatsMonth extends \PKP\cliTool\CommandLineTool
{
    /** Month that should be reprocessed and stats aggregated by. In the form [YYYYMM] */
    public string $month;

    /**
     * Constructor.
     *
     * @param array $argv command-line arguments (see usage)
     */
    public function __construct(array $argv = [])
    {
        parent::__construct($argv);
        if (count($this->argv) != 1) {
            $this->usage();
            exit(1);
        }
        $this->month = array_shift($this->argv);
        if (!preg_match('/[0-9]{6}/', $this->month)) {
            $this->usage();
            exit(1);
        }
    }

    /**
     * Print command usage information.
     */
    public function usage(): void
    {
        echo "\nReprocess the usage stats log files for a month.\n\n"
            . "  Usage: php {$this->scriptName} [YYYYMM]\n\n";
    }

    /**
     * Reprocess usage stats log file for the given month.
     */
    public function execute(): void
    {
        if (Repo::job()->hasUsageStatsJobs()) {
            echo "Usage stats jobs are still in the queue. Run this tool again after they are done.\n";
            exit(1);
        }
        // The loader deletes the month's monthly usage stats, after its own check of the queue
        $usageStatsLoader = new UsageStatsLoader([$this->month]);
        $usageStatsLoader->execute();
        if (!$usageStatsLoader->areJobsDispatched()) {
            echo 'Nothing was reprocessed, see the log file of the process ' . $usageStatsLoader->getProcessId() . ' in the folder ' . ScheduledTaskHelper::SCHEDULED_TASK_EXECUTION_LOG_DIR . " of the files directory.\n";
            exit(1);
        }
        echo "The jobs that reprocess the month are in the queue.\n";
    }
}

$tool = new ReprocessUsageStatsMonth($argv ?? []);
$tool->execute();
