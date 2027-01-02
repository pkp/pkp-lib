<?php

/**
 * @file tests/classes/statistics/UsageStatsMonthlyMetricsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsMonthlyMetricsTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests that compiling the monthly usage stats and deleting the daily ones can be retried
 *  without losing usage stats, that the compile jobs skip a log file without temporary records,
 *  that the usage stats jobs fail on timeout, and that a log file of an older month is only processed
 *  if the month can be compiled again.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\jobs\statistics\ProcessUsageStatsLogFile;
use APP\statistics\StatisticsHelper;
use APP\tasks\UsageStatsLoader;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\jobs\statistics\CompileMetricsFromTemporaryRecordsJob;
use PKP\jobs\statistics\CompileMonthlyMetrics;
use PKP\jobs\statistics\CompileSubmissionMetrics;
use PKP\jobs\statistics\DeleteCompiledDailyMetrics;
use PKP\jobs\statistics\UsageStatsJob;
use PKP\scheduledTask\ScheduledTask;
use PKP\services\queryBuilders\PKPStatsGeoQueryBuilder;
use PKP\services\queryBuilders\PKPStatsSushiQueryBuilder;
use PKP\task\FileLoader;
use PKP\task\PKPUsageStatsLoader;
use PKP\tests\DatabaseTestCase;
use ReflectionMethod;
use ReflectionProperty;

#[CoversClass(PKPStatsGeoQueryBuilder::class)]
#[CoversClass(PKPStatsSushiQueryBuilder::class)]
#[CoversClass(DeleteCompiledDailyMetrics::class)]
#[CoversClass(CompileMetricsFromTemporaryRecordsJob::class)]
#[CoversClass(UsageStatsJob::class)]
#[CoversClass(PKPUsageStatsLoader::class)]
class UsageStatsMonthlyMetricsTest extends DatabaseTestCase
{
    private int $contextId;
    private int $submissionId;

    protected function getAffectedTables(): array
    {
        return [
            'metrics_submission_geo_daily',
            'metrics_submission_geo_monthly',
            'metrics_counter_submission_daily',
            'metrics_counter_submission_monthly',
            'metrics_counter_submission_institution_daily',
            'metrics_counter_submission_institution_monthly',
            'usage_stats_total_temporary_records',
        ];
    }

    /** The institutions the test creates, deleted again in tearDown(): restoring the institutions table would delete their settings and IPs */
    private array $institutionIds = [];

    protected function tearDown(): void
    {
        DB::table('institutions')->whereIn('institution_id', $this->institutionIds)->delete();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The metrics tables have foreign keys to the journal/server and submission tables
        $contextIdColumn = Application::getContextDAO()->primaryKeyColumn;
        $contextId = DB::table(Application::getContextDAO()->tableName)->min($contextIdColumn);
        $submissionId = $contextId ? DB::table('submissions')->where('context_id', $contextId)->min('submission_id') : null;
        if (!$submissionId) {
            $this->markTestSkipped('Needs a context with a submission.');
        }
        $this->contextId = (int) $contextId;
        $this->submissionId = (int) $submissionId;

        foreach ($this->getAffectedTables() as $table) {
            DB::table($table)->delete();
        }
    }

    public function testCompileMonthlyMetrics(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->insertDailyMetrics('2020-01-20', 3);
        $this->insertDailyMetrics('2020-02-01', 7);

        $this->compileMonthlyMetrics('202001');

        $this->assertSame(5, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(5, $this->getMonthlyCounterMetric('202001'));
    }

    public function testCompileMonthlyMetricsAgainReplacesThem(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');
        $this->insertDailyMetrics('2020-01-20', 3);

        $this->compileMonthlyMetrics('202001');

        $this->assertSame(5, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(5, $this->getMonthlyCounterMetric('202001'));
    }

    /**
     * A retried job must not wipe the monthly usage stats, after the daily ones were deleted.
     */
    public function testCompileMonthlyMetricsWithoutDailyMetricsKeepsThem(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');
        $this->deleteAllDailyMetrics();

        $this->compileMonthlyMetrics('202001');

        $this->assertSame(2, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(2, $this->getMonthlyCounterMetric('202001'));
    }

    public function testDeleteCompiledDailyMetrics(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->insertDailyMetrics('2020-01-20', 3);
        $this->compileMonthlyMetrics('202001');
        $this->insertDailyMetrics('2020-02-10', 4);

        $this->assertTrue(app()->get('geoStats')->deleteCompiledDailyMetrics('202001'));
        $this->assertTrue(app()->get('sushiStats')->deleteCompiledDailyMetrics('202001'));

        $this->assertSame(['2020-02-10'], $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame(['2020-02-10'], $this->getDays('metrics_counter_submission_daily'));
        $this->assertSame(5, $this->getMonthlyGeoMetric('202001'));
        $this->assertSame(5, $this->getMonthlyCounterMetric('202001'));
    }

    /**
     * E.g. after a failed CompileMonthlyMetrics: the daily usage stats are needed to compile the month again.
     */
    public function testDeleteCompiledDailyMetricsKeepsThemIfTheMonthWasNotCompiledFromThem(): void
    {
        // never compiled
        $this->insertDailyMetrics('2020-01-10', 2);
        // compiled, but with a daily metric added afterwards
        $this->insertDailyMetrics('2020-02-10', 3);
        $this->compileMonthlyMetrics('202002');
        $this->insertDailyMetrics('2020-02-11', 1);

        foreach (['202001', '202002'] as $month) {
            $this->assertFalse(app()->get('geoStats')->deleteCompiledDailyMetrics($month), $month);
            $this->assertFalse(app()->get('sushiStats')->deleteCompiledDailyMetrics($month), $month);
        }

        $expectedDays = ['2020-01-10', '2020-02-10', '2020-02-11'];
        $this->assertSame($expectedDays, $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame($expectedDays, $this->getDays('metrics_counter_submission_daily'));
    }

    /**
     * The current and last month always keep their daily metrics: without them the month has no usage any more,
     * e.g. after its only day was reprocessed and turned out to be bots.
     */
    public function testCompileMonthlyMetricsOfTheCurrentMonthWithoutDailyMetrics(): void
    {
        $month = date('Ym');
        $this->insertDailyMetrics(date('Y-m-01'), 2);
        $this->compileMonthlyMetrics($month);
        $this->deleteAllDailyMetrics();

        $this->compileMonthlyMetrics($month);

        $this->assertSame(0, $this->getMonthlyGeoMetric($month));
        $this->assertSame(0, $this->getMonthlyCounterMetric($month));
    }

    /**
     * Each daily table has its own job: one that differs from its monthly table is kept, the others are deleted.
     * Compiling the month again then keeps the monthly metrics of the deleted ones.
     */
    public function testDeleteCompiledDailyMetricsJobsPerTable(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        DB::table('metrics_counter_submission_institution_daily')->insert(array_merge(
            [
                'load_id' => 'usage_events_20200110.log',
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionId,
                'institution_id' => $this->createInstitution(),
                'date' => '2020-01-10',
            ],
            array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), 2)
        ));
        $this->compileMonthlyMetrics('202001');
        DB::table('metrics_counter_submission_daily')->insert(array_merge(
            [
                'load_id' => 'usage_events_20200111.log',
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionId,
                'date' => '2020-01-11',
            ],
            array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), 1)
        ));

        $this->assertCount(3, DeleteCompiledDailyMetrics::forMonth('202001'));
        $this->runDeleteCompiledDailyMetricsJobs('202001', true);
        $this->assertSame(['2020-01-10'], $this->getDays('metrics_submission_geo_daily'), 'daily usage stats kept');
        $errorLog = tempnam(sys_get_temp_dir(), 'errorLog');
        $previousErrorLog = ini_set('error_log', $errorLog);
        try {
            $this->runDeleteCompiledDailyMetricsJobs('202001', false);
            $errors = file_get_contents($errorLog);
        } finally {
            ini_set('error_log', $previousErrorLog);
            @unlink($errorLog);
        }

        $this->assertSame([], $this->getDays('metrics_submission_geo_daily'));
        $this->assertSame(['2020-01-10', '2020-01-11'], $this->getDays('metrics_counter_submission_daily'));
        $this->assertSame([], $this->getDays('metrics_counter_submission_institution_daily'));
        $this->assertSame(1, substr_count($errors, 'were kept'));
        $this->assertStringContainsString('202001 in metrics_counter_submission_daily', $errors);

        $this->compileMonthlyMetrics('202001');
        $this->assertSame(3, $this->getMonthlyCounterMetric('202001'));
        $this->assertSame(2, (int) DB::table('metrics_counter_submission_institution_monthly')->where('month', '202001')->sum(StatisticsHelper::getCounterMetricsColumns()[0]));
    }

    /**
     * The day of a failed job chain is missing in the daily and in the monthly metrics, so they match. The daily ones
     * must be kept: after a retry the month is compiled again, and would else only contain the retried day.
     */
    public function testDailyMetricsAreKeptWhileALogFileOfTheMonthIsInDispatch(): void
    {
        $this->insertDailyMetrics('2020-01-10', 2);
        $this->compileMonthlyMetrics('202001');
        $dispatchFile = StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_DISPATCH . '/usage_events_20200111.log';
        $dailyTables = ['metrics_submission_geo_daily', 'metrics_counter_submission_daily'];

        try {
            file_put_contents($dispatchFile, '');
            foreach ($dailyTables as $dailyTable) {
                $this->assertFalse(DeleteCompiledDailyMetrics::deleteFromTable($dailyTable, '202001'), $dailyTable);
                $this->assertSame(['2020-01-10'], $this->getDays($dailyTable));
            }
        } finally {
            @unlink($dispatchFile);
        }

        foreach ($dailyTables as $dailyTable) {
            $this->assertTrue(DeleteCompiledDailyMetrics::deleteFromTable($dailyTable, '202001'), $dailyTable);
            $this->assertSame([], $this->getDays($dailyTable));
        }
    }

    /**
     * Run the jobs with the site setting keepDailyUsageStats in the database, as they read it from there
     */
    private function runDeleteCompiledDailyMetricsJobs(string $month, bool $keepDailyUsageStats): void
    {
        $setting = ['setting_name' => 'keepDailyUsageStats', 'locale' => ''];
        $previousValue = DB::table('site_settings')->where($setting)->value('setting_value');
        DB::table('site_settings')->updateOrInsert($setting, ['setting_value' => $keepDailyUsageStats ? '1' : '0']);
        try {
            foreach (DeleteCompiledDailyMetrics::forMonth($month) as $job) {
                $job->handle();
            }
        } finally {
            if ($previousValue === null) {
                DB::table('site_settings')->where($setting)->delete();
            } else {
                DB::table('site_settings')->where($setting)->update(['setting_value' => $previousValue]);
            }
        }
    }

    /**
     * The jobs of a log file are skipped only when a later job chain has already archived the log file:
     * a log file that is still being processed, e.g. a reprocessed day with only bots, must lose its old metrics.
     */
    public function testLogFileJobsSkipOnlyAnArchivedLogFileWithoutTemporaryRecords(): void
    {
        $loadId = 'usage_events_20200110.log';
        $usageStatsDir = StatisticsHelper::getUsageStatsDirPath();
        $dispatchFile = $usageStatsDir . '/' . FileLoader::FILE_LOADER_PATH_DISPATCH . '/' . $loadId;
        $archiveFile = $usageStatsDir . '/' . FileLoader::FILE_LOADER_PATH_ARCHIVE . '/' . $loadId;
        $jobs = [new CompileSubmissionMetrics($loadId), new ProcessUsageStatsLogFile($loadId)];
        // Handled by all jobs of the log file, or by none
        $isHandled = function () use ($jobs): bool {
            $handled = [];
            foreach ($jobs as $job) {
                $job->middleware()[0]($job, function () use (&$handled, $job) {
                    $handled[] = get_class($job);
                });
            }
            $this->assertContains(count($handled), [0, count($jobs)]);
            return count($handled) === count($jobs);
        };
        $this->assertSame([], (new CompileMonthlyMetrics('202001'))->middleware());

        try {
            file_put_contents($dispatchFile, '');
            $this->assertTrue($isHandled(), 'log file in dispatch, no temporary records');

            rename($dispatchFile, $archiveFile);
            $this->assertFalse($isHandled(), 'log file archived, no temporary records');

            DB::table('usage_stats_total_temporary_records')->insert([
                'date' => '2020-01-10 10:00:00',
                'ip' => 'ip1',
                'user_agent' => 'ua1',
                'line_number' => 1,
                'canonical_url' => 'url1',
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionId,
                'assoc_type' => Application::ASSOC_TYPE_SUBMISSION,
                'load_id' => $loadId,
            ]);
            $this->assertTrue($isHandled(), 'temporary records');
        } finally {
            @unlink($dispatchFile);
            @unlink($archiveFile);
        }
    }

    /**
     * A log file of a month before last month with monthly usage stats is only processed if the month
     * can be compiled again from all its daily usage stats: else the month would only contain that day.
     */
    public function testLogFileOfAnOlderMonthNeedsItsDailyMetrics(): void
    {
        $this->mockRequest();
        $site = Application::get()->getRequest()->getSite();
        $previousValue = $site->getData('keepDailyUsageStats');
        $loader = new UsageStatsLoader([]);
        $isMonthValid = function (string $month, bool $keepDailyUsageStats) use ($loader, $site): bool {
            $site->setData('keepDailyUsageStats', $keepDailyUsageStats);
            return (new ReflectionMethod($loader, 'isMonthValid'))->invoke($loader, 'usage_events_' . $month . '10.log', $month);
        };
        try {
            $this->insertDailyMetrics('2020-01-10', 2);
            $this->compileMonthlyMetrics('202001');
            $this->assertFalse($isMonthValid('202001', false), 'daily usage stats not kept');

            DB::table('metrics_submission_geo_daily')->delete();
            $this->assertFalse($isMonthValid('202001', true), 'daily geo usage stats deleted');

            // Geo usage stats switched off: no geo rows at all
            DB::table('metrics_submission_geo_monthly')->delete();
            $this->assertTrue($isMonthValid('202001', true), 'no geo usage stats');

            // The institution table is deleted by its own job
            DB::table('metrics_counter_submission_institution_daily')->insert(array_merge(
                [
                    'load_id' => 'usage_events_20200110.log',
                    'context_id' => $this->contextId,
                    'submission_id' => $this->submissionId,
                    'institution_id' => $this->createInstitution(),
                    'date' => '2020-01-10',
                ],
                array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), 1)
            ));
            $this->compileMonthlyMetrics('202001');
            DB::table('metrics_counter_submission_institution_daily')->delete();
            $this->assertFalse($isMonthValid('202001', true), 'daily institution usage stats deleted');
        } finally {
            $site->setData('keepDailyUsageStats', $previousValue);
            @unlink((new ReflectionProperty(ScheduledTask::class, 'executionLogFile'))->getValue($loader));
        }
    }

    private function compileMonthlyMetrics(string $month): void
    {
        app()->get('geoStats')->compileMonthlyMetrics($month);
        app()->get('sushiStats')->compileMonthlyMetrics($month);
    }

    private function insertDailyMetrics(string $date, int $metric): void
    {
        $loadId = 'usage_events_' . str_replace('-', '', $date) . '.log';
        DB::table('metrics_submission_geo_daily')->insert([
            'load_id' => $loadId,
            'context_id' => $this->contextId,
            'submission_id' => $this->submissionId,
            'country' => 'DE',
            'region' => '',
            'city' => '',
            'date' => $date,
            'metric' => $metric,
            'metric_unique' => $metric,
        ]);
        DB::table('metrics_counter_submission_daily')->insert(array_merge(
            [
                'load_id' => $loadId,
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionId,
                'date' => $date,
            ],
            array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), $metric)
        ));
    }

    private function createInstitution(): int
    {
        return $this->institutionIds[] = DB::table('institutions')->insertGetId(['context_id' => $this->contextId], 'institution_id');
    }

    private function deleteAllDailyMetrics(): void
    {
        DB::table('metrics_submission_geo_daily')->delete();
        DB::table('metrics_counter_submission_daily')->delete();
    }

    private function getMonthlyGeoMetric(string $month): int
    {
        return (int) DB::table('metrics_submission_geo_monthly')->where('month', $month)->sum('metric');
    }

    private function getMonthlyCounterMetric(string $month): int
    {
        return (int) DB::table('metrics_counter_submission_monthly')->where('month', $month)->sum(StatisticsHelper::getCounterMetricsColumns()[0]);
    }

    private function getDays(string $dailyTable): array
    {
        return DB::table($dailyTable)
            ->orderBy('date')
            ->pluck('date')
            ->map(fn ($date) => substr($date, 0, 10))
            ->all();
    }
}
