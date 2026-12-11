<?php

/**
 * @file classes/scheduledTask/PKPScheduler.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPScheduler
 *
 * @brief Scheduler class which is responsible to register scheduled tasks
 */

namespace PKP\scheduledTask;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PKP\config\Config;
use PKP\core\PKPContainer;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\plugins\PluginRegistry;
use PKP\task\DeleteCompiledDailyUsageStats;
use PKP\task\ProcessQueueJobs;
use PKP\task\RemoveExpiredInvitations;
use PKP\task\RemoveFailedJobs;
use PKP\task\RemoveUnvalidatedExpiredUsers;
use PKP\task\StatisticsReport;
use PKP\task\UpdateIPGeoDB;
use PKP\task\UpdateRorRegistryDataset;

abstract class PKPScheduler
{
    /**
     * Constructor
     *
     * @param Schedule $schedule The core illuminate Schedule that is responsible to run schedule tasks
     */
    public function __construct(protected Schedule $schedule)
    {
    }

    /**
     * Add a new schedule task into the core illuminate Schedule
     *
     * This method allow dynamic injection of schedule tasks at run time. One
     * particular use is allow plugin to add own schedule tasks.
     */
    public function addSchedule(ScheduledTask $scheduleTask): Event
    {
        $events = $this->schedule->events();

        $scheduleTasks = collect($events)->flatMap(
            fn (Event $event) => [$event->getSummaryForDisplay() => $event]
        );

        $scheduleTaskClass = $scheduleTask::class;

        // Here we don't want to re-register the schedule task if it's already registered
        // otherwise the same task might run multiple times at the same time
        //
        // The event is named after the task's class so that it always has a stable identity,
        // matching how registerSchedules() names its own events. Callers remain free to set a
        // different name afterwards -- this is only the default when they don't.
        return $scheduleTasks[$scheduleTaskClass]
            ?? $this->schedule
                ->call(fn () => $scheduleTask->execute())
                ->name($scheduleTaskClass);
    }

    /**
     * Register core schedule tasks
     */
    public function registerSchedules(): void
    {
        $this
            ->schedule
            ->call(fn () => (new StatisticsReport())->execute())
            ->monthlyOn(1)
            ->name(StatisticsReport::class)
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new RemoveUnvalidatedExpiredUsers())->execute())
            ->monthlyOn(1)
            ->name(RemoveUnvalidatedExpiredUsers::class)
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new UpdateIPGeoDB())->execute())
            ->monthlyOn(10)
            ->name(UpdateIPGeoDB::class)
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new ProcessQueueJobs())->execute())
            ->everyMinute()
            ->name(ProcessQueueJobs::class)
            ->when(fn () => Config::getVar('queues', 'process_jobs_at_task_scheduler', false))
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new RemoveFailedJobs())->execute())
            ->daily()
            ->name(RemoveFailedJobs::class)
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new RemoveExpiredInvitations())->execute())
            ->daily()
            ->name(RemoveExpiredInvitations::class)
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new UpdateRorRegistryDataset())->execute())
            ->monthly()
            ->name(UpdateRorRegistryDataset::class)
            ->withoutOverlapping();

        $this
            ->schedule
            ->call(fn () => (new DeleteCompiledDailyUsageStats())->execute())
            // Not at midnight next to the daily usage stats task, which would find these jobs in the queue and process its log files a day later
            ->monthlyOn(1, '12:00')
            ->name(DeleteCompiledDailyUsageStats::class)
            ->withoutOverlapping();

        // We only load all plugins and register their scheduled tasks when running under the CLI
        // On the web based task runner the scheduled tasks must be registered before it starts running
        if (PKPContainer::getInstance()->runningInConsole()) {
            $this->registerPluginSchedules();
        }
    }

    /**
     * Load all plugins and register their scheduled tasks
     */
    public function registerPluginSchedules(): void
    {
        $plugins = PluginRegistry::loadAllPlugins(true);

        foreach ($plugins as $plugin) {
            if (!$plugin instanceof HasTaskScheduler) {
                continue;
            }

            $plugin->registerSchedules($this);
        }
    }

    /**
     * Run the web based schedule task runner
     */
    public function runWebBasedScheduleTaskRunner(): void
    {
        $container = PKPContainer::getInstance();

        (new ScheduleTaskRunner(
            $this->schedule,
            $container->get(\Illuminate\Contracts\Events\Dispatcher::class),
            $container->get(\Illuminate\Contracts\Cache\Repository::class),
            $container->get(\Illuminate\Contracts\Debug\ExceptionHandler::class)
        ))->run();
    }
}
