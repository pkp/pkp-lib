<?php

/**
 * @file tests/classes/statistics/UsageStatsJobChainTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsJobChainTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests the job chain the usage stats loader dispatches: no second chain while usage stats jobs
 *  are still in the queue, the jobs in the chain, and the reprocessing of a month.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\facades\Repo;
use APP\jobs\statistics\ProcessUsageStatsLogFile;
use APP\statistics\StatisticsHelper;
use APP\tasks\UsageStatsLoader;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\job\models\Job as PKPJobModel;
use PKP\job\repositories\Job as JobRepository;
use PKP\jobs\statistics\CompileMonthlyMetrics;
use PKP\jobs\statistics\DeleteCompiledDailyMetrics;
use PKP\jobs\statistics\UsageStatsJob;
use PKP\jobs\testJobs\TestJobSuccess;
use PKP\scheduledTask\ScheduledTask;
use PKP\site\Site;
use PKP\task\FileLoader;
use PKP\task\PKPUsageStatsLoader;
use PKP\tests\DatabaseTestCase;
use ReflectionMethod;
use ReflectionProperty;

#[CoversClass(JobRepository::class)]
#[CoversClass(PKPUsageStatsLoader::class)]
class UsageStatsJobChainTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20200110.log';
    private const OTHER_MONTH_LOAD_ID = 'usage_events_20200210.log';

    protected function getAffectedTables(): array
    {
        return ['jobs', 'metrics_counter_submission_monthly', 'metrics_submission_geo_monthly', 'site_settings'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Usage stats jobs in the queue would stop the loader; the jobs of the test installation are restored after the test
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        $usageStatsDir = StatisticsHelper::getUsageStatsDirPath();
        foreach (['usageEventLogs', FileLoader::FILE_LOADER_PATH_STAGING, FileLoader::FILE_LOADER_PATH_DISPATCH] as $folder) {
            @unlink($usageStatsDir . '/' . $folder . '/' . self::LOAD_ID);
            @unlink($usageStatsDir . '/' . $folder . '/' . self::OTHER_MONTH_LOAD_ID);
            @unlink($usageStatsDir . '/' . $folder . '/' . self::LOAD_ID . '.gz');
        }
        parent::tearDown();
    }

    public function testHasUsageStatsJobs(): void
    {
        Queue::connection('database')->push(new TestJobSuccess(), '', PKPJobModel::TESTING_QUEUE);
        $this->assertFalse(Repo::job()->hasUsageStatsJobs());

        Queue::connection('database')->push(new CompileMonthlyMetrics('202001', new Site()), '', PKPJobModel::TESTING_QUEUE);
        $this->assertTrue(Repo::job()->hasUsageStatsJobs());

        // A running job is reserved, but still in the queue
        DB::table('jobs')->update(['reserved_at' => time()]);
        $this->assertTrue(Repo::job()->hasUsageStatsJobs());

        // Without the backslash as escape character in LIKE
        if (DB::getDriverName() === 'mysql') {
            $sqlMode = DB::scalar('SELECT @@SESSION.sql_mode');
            DB::statement("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')");
            try {
                $this->assertTrue(Repo::job()->hasUsageStatsJobs());
            } finally {
                DB::statement('SET SESSION sql_mode = ?', [$sqlMode]);
            }
        }
    }

    public function testLoaderLeavesTheLogFilesWhileUsageStatsJobsAreInTheQueue(): void
    {
        Queue::connection('database')->push(new CompileMonthlyMetrics('202001', new Site()), '', PKPJobModel::TESTING_QUEUE);
        $logFile = StatisticsHelper::getUsageStatsDirPath() . '/usageEventLogs/' . self::LOAD_ID;
        file_put_contents($logFile, '');

        $this->assertTrue($this->runLoader([]));

        $this->assertFileExists($logFile);
        Bus::assertNothingDispatched();
    }

    public function testLoaderOnlyProcessesLogFilesWithADate(): void
    {
        $this->mockRequest();
        $loader = new UsageStatsLoader([]);
        $isLogFileNameValid = new ReflectionMethod($loader, 'isLogFileNameValid');
        try {
            $this->assertTrue($isLogFileNameValid->invoke($loader, 'usage_events_20200110.log'));
            $this->assertFalse($isLogFileNameValid->invoke($loader, 'foo.log'));
            $this->assertFalse($isLogFileNameValid->invoke($loader, 'usage_events_20241345.log'));
            // Staged for reprocessing, as it starts with usage_events_YYYYMM
            $this->assertFalse($isLogFileNameValid->invoke($loader, 'usage_events_20200110_copy.log'));
        } finally {
            @unlink((new ReflectionProperty(ScheduledTask::class, 'executionLogFile'))->getValue($loader));
        }
    }

    /**
     * hasUsageStatsJobs() only finds the jobs that extend UsageStatsJob and are in a jobs\statistics namespace:
     * any other job in the chain would let the loader start a second chain next to it.
     */
    public function testAllJobsOfTheChainAreUsageStatsJobs(): void
    {
        $firstJob = $this->dispatchChainOfAnOlderMonth();

        $jobs = array_merge([$firstJob], array_map('unserialize', $firstJob->chained));
        $jobClasses = array_map('get_class', $jobs);
        $this->assertContains(CompileMonthlyMetrics::class, $jobClasses);
        $this->assertContains(DeleteCompiledDailyMetrics::class, $jobClasses);
        // The deletion jobs come last, so that a failed one does not stop the compilation of another month
        $firstDeletion = array_search(DeleteCompiledDailyMetrics::class, $jobClasses);
        $this->assertSame([DeleteCompiledDailyMetrics::class], array_values(array_unique(array_slice($jobClasses, $firstDeletion))));
        foreach ($jobs as $job) {
            $this->assertInstanceOf(UsageStatsJob::class, $job);
            $this->assertStringContainsString('\\jobs\\statistics\\', get_class($job));
        }
    }

    /**
     * The monthly usage stats of a reprocessed month are only deleted when the loader dispatches a chain that compiles them again
     */
    public function testReprocessingDeletesTheMonthlyMetricsOnlyWithAJobChain(): void
    {
        $this->insertMonthlyMetrics('202001');
        $stagePath = StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_STAGING;
        $otherMonthFile = $stagePath . '/' . self::OTHER_MONTH_LOAD_ID;
        file_put_contents($otherMonthFile, '');

        // No log files of the month: the staged log files of other months are not processed either
        $this->assertFalse($this->runLoader(['202001']));
        $this->assertTrue(DB::table('metrics_counter_submission_monthly')->where('month', '202001')->exists());
        $this->assertFileExists($otherMonthFile);
        Bus::assertNothingDispatched();

        file_put_contents($stagePath . '/' . self::LOAD_ID, '');
        $this->runLoader(['202001']);
        $this->assertFalse(DB::table('metrics_counter_submission_monthly')->where('month', '202001')->exists());
        $this->assertFalse(DB::table('metrics_submission_geo_monthly')->where('month', '202001')->exists());
        Bus::assertDispatched(ProcessUsageStatsLogFile::class);
        $this->assertFileExists($otherMonthFile);
    }

    /**
     * An archived .log.gz is decompressed to .log before it is processed:
     * it must still be reprocessed, also when the daily usage stats are not kept.
     */
    public function testReprocessingACompressedLogFile(): void
    {
        DB::table('site_settings')->updateOrInsert(['setting_name' => 'keepDailyUsageStats', 'locale' => ''], ['setting_value' => '0']);
        $this->insertMonthlyMetrics('202001');
        file_put_contents(StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_STAGING . '/' . self::LOAD_ID . '.gz', gzencode(''));
        $this->runLoader(['202001']);
        Bus::assertDispatched(ProcessUsageStatsLogFile::class);
    }

    /**
     * Run the loader for a staged log file as when its month is reprocessed:
     * no date checks of the log file, and the chain also deletes the month's daily usage stats.
     *
     * @return ProcessUsageStatsLogFile The first job of the dispatched chain
     */
    private function dispatchChainOfAnOlderMonth(): ProcessUsageStatsLogFile
    {
        file_put_contents(StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_STAGING . '/' . self::LOAD_ID, '');
        $this->runLoader(['202001']);
        $firstJob = Bus::dispatched(ProcessUsageStatsLogFile::class)->first();
        $this->assertNotNull($firstJob);
        return $firstJob;
    }

    private function insertMonthlyMetrics(string $month): void
    {
        // The metrics tables have foreign keys to the journal/server and submission tables
        $contextId = DB::table(Application::getContextDAO()->tableName)->min(Application::getContextDAO()->primaryKeyColumn);
        $submissionId = $contextId ? DB::table('submissions')->where('context_id', $contextId)->min('submission_id') : null;
        if (!$submissionId) {
            $this->markTestSkipped('Needs a context with a submission.');
        }
        $row = ['context_id' => $contextId, 'submission_id' => $submissionId, 'month' => $month];
        DB::table('metrics_counter_submission_monthly')->insert(array_merge($row, array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), 1)));
        DB::table('metrics_submission_geo_monthly')->insert(array_merge($row, ['country' => 'DE', 'region' => '', 'city' => '', 'metric' => 1, 'metric_unique' => 1]));
    }

    /**
     * Run the loader with a mocked request and without dispatching the jobs
     *
     * @param array $args The loader's arguments, e.g. the month to reprocess
     */
    private function runLoader(array $args): bool
    {
        $this->mockRequest();
        Bus::fake();
        $loader = new UsageStatsLoader($args);
        try {
            return (new ReflectionMethod($loader, 'executeActions'))->invoke($loader);
        } finally {
            @unlink((new ReflectionProperty(ScheduledTask::class, 'executionLogFile'))->getValue($loader));
        }
    }
}
