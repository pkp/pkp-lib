<?php

/**
 * @file tests/classes/statistics/UsageStatsDailyMetricsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsDailyMetricsTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests that compiling a log file first deletes the daily metrics of its day,
 *  also those stored under another load ID, so that the day is not counted twice.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\statistics\StatisticsHelper;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\db\DAORegistry;
use PKP\statistics\PKPTemporaryTotalsDAO;
use PKP\tests\DatabaseTestCase;

#[CoversClass(PKPTemporaryTotalsDAO::class)]
class UsageStatsDailyMetricsTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20200110.log';

    private int $contextId;
    private int $submissionId;

    protected function getAffectedTables(): array
    {
        return [
            'metrics_context',
            'metrics_submission',
            'metrics_submission_geo_daily',
            'metrics_counter_submission_daily',
            'metrics_counter_submission_institution_daily',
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
        // The metrics tables have foreign keys to the journal/server, submission and institution tables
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

    public static function dailyMetricsProvider(): array
    {
        return [
            'context' => ['metrics_context', 'compileContextMetrics'],
            'submission' => ['metrics_submission', 'compileSubmissionMetrics'],
            'geo' => ['metrics_submission_geo_daily', 'deleteSubmissionGeoDailyByLoadId'],
            'COUNTER' => ['metrics_counter_submission_daily', 'deleteCounterSubmissionDailyByLoadId'],
            'COUNTER institutions' => ['metrics_counter_submission_institution_daily', 'deleteCounterSubmissionInstitutionDailyByLoadId'],
        ];
    }

    #[DataProvider('dailyMetricsProvider')]
    public function testCompilingALogFileDeletesTheMetricsOfItsDay(string $table, string $method): void
    {
        $this->insertMetrics($table, self::LOAD_ID, '2020-01-10');
        // e.g. from a log file of that day that was renamed
        $this->insertMetrics($table, 'renamed_usage_events_20200110.log', '2020-01-10');
        $this->insertMetrics($table, 'usage_events_20200111.log', '2020-01-11');

        /** @var PKPTemporaryTotalsDAO $temporaryTotalsDao */
        $temporaryTotalsDao = DAORegistry::getDAO('TemporaryTotalsDAO');
        $temporaryTotalsDao->$method(self::LOAD_ID);

        $this->assertSame(['2020-01-11'], DB::table($table)->pluck('date')->map(fn ($date) => substr($date, 0, 10))->all());
    }

    private function insertMetrics(string $table, string $loadId, string $date): void
    {
        $row = ['load_id' => $loadId, 'context_id' => $this->contextId, 'date' => $date];
        $row += match ($table) {
            'metrics_context' => ['metric' => 1],
            'metrics_submission' => ['submission_id' => $this->submissionId, 'assoc_type' => Application::ASSOC_TYPE_SUBMISSION, 'metric' => 1],
            'metrics_submission_geo_daily' => ['submission_id' => $this->submissionId, 'metric' => 1, 'metric_unique' => 1],
            default => ['submission_id' => $this->submissionId] + array_fill_keys(StatisticsHelper::getCounterMetricsColumns(), 1),
        };
        if ($table === 'metrics_counter_submission_institution_daily') {
            $row['institution_id'] = $this->institutionIds[] = DB::table('institutions')->insertGetId(['context_id' => $this->contextId], 'institution_id');
        }
        DB::table($table)->insert($row);
    }
}
