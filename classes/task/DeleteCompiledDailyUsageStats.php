<?php

/**
 * @file classes/task/DeleteCompiledDailyUsageStats.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DeleteCompiledDailyUsageStats
 *
 * @ingroup tasks
 *
 * @brief If only monthly usage stats are kept: delete the daily usage stats of the month before last month,
 *  which will not be compiled into the monthly usage stats any more.
 *  Older daily usage stats, e.g. from before the setting was changed, are kept,
 *  see lib/pkp/tools/deleteCompiledDailyUsageStats.php.
 */

namespace PKP\task;

use APP\core\Application;
use PKP\jobs\statistics\DeleteCompiledDailyMetrics;
use PKP\scheduledTask\ScheduledTask;

class DeleteCompiledDailyUsageStats extends ScheduledTask
{
    public function getName(): string
    {
        return __('admin.scheduledTask.deleteCompiledDailyUsageStats');
    }

    protected function executeActions(): bool
    {
        $site = Application::get()->getRequest()->getSite();
        if (!$site->getData('keepDailyUsageStats')) {
            foreach (DeleteCompiledDailyMetrics::forMonth(date('Ym', strtotime('first day of -2 months'))) as $job) {
                dispatch($job);
            }
        }
        return true;
    }
}
