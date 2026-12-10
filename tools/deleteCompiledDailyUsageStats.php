<?php

/**
 * @file tools/deleteCompiledDailyUsageStats.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class deleteCompiledDailyUsageStats
 *
 * @ingroup tools
 *
 * @brief CLI tool to delete the daily geo and COUNTER usage stats older than last month, if only monthly usage stats are kept.
 *  The scheduled task DeleteCompiledDailyUsageStats only deletes the month before last month,
 *  so daily usage stats from before the setting was changed stay until this tool is run.
 */

use APP\core\Application;
use PKP\jobs\statistics\DeleteCompiledDailyMetrics;

require(dirname(__FILE__, 4) . '/tools/bootstrap.php');

class DeleteCompiledDailyUsageStats extends \PKP\cliTool\CommandLineTool
{
    public function __construct(array $argv = [])
    {
        parent::__construct($argv);
        if (count($this->argv) != 0) {
            $this->usage();
            exit(1);
        }
    }

    public function usage(): void
    {
        echo "\nDelete the daily usage stats older than last month, if only monthly usage stats are kept.\n"
            . "A month is only deleted if its monthly usage stats were compiled from its daily usage stats\n"
            . "and none of its log files is still in the usageStats/dispatch folder.\n\n"
            . "  Usage: php {$this->scriptName}\n\n";
    }

    public function execute(): void
    {
        if (Application::get()->getRequest()->getSite()->getData('keepDailyUsageStats')) {
            echo "Daily usage stats are kept (site setting), nothing is deleted.\n";
            return;
        }

        $firstDayOfLastMonth = date('Y-m-01', strtotime('first day of last month'));
        foreach (DeleteCompiledDailyMetrics::DAILY_TABLES as $dailyTable) {
            $months = $dailyTable === 'metrics_submission_geo_daily'
                ? app()->get('geoStats')->getDailyMetricsMonthsBefore($firstDayOfLastMonth)
                : app()->get('sushiStats')->getDailyMetricsMonthsBefore($firstDayOfLastMonth, $dailyTable);
            foreach ($months as $month) {
                if (DeleteCompiledDailyMetrics::deleteFromTable($dailyTable, $month)) {
                    echo "{$month} in {$dailyTable}: deleted.\n";
                } else {
                    echo "{$month} in {$dailyTable}: kept, because it does not match the monthly usage stats or a log file of that month is still in the usageStats/dispatch folder. Retry the failed usage stats job of that month and then run this tool again, or reprocess the month.\n";
                }
            }
        }
    }
}

$tool = new DeleteCompiledDailyUsageStats($argv ?? []);
$tool->execute();
