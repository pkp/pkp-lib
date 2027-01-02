<?php

/**
 * @file tests/classes/statistics/UsageStatsInstitutionMetricsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsInstitutionMetricsTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests compiling the daily COUNTER metrics per institution from the usage stats temporary tables.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\jobs\statistics\CompileCounterSubmissionInstitutionDailyMetrics;
use APP\statistics\StatisticsHelper;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\statistics\PKPTemporaryItemInvestigationsDAO;
use PKP\statistics\PKPTemporaryItemRequestsDAO;
use PKP\statistics\PKPTemporaryTotalsDAO;
use PKP\tests\DatabaseTestCase;

#[CoversClass(PKPTemporaryTotalsDAO::class)]
#[CoversClass(PKPTemporaryItemInvestigationsDAO::class)]
#[CoversClass(PKPTemporaryItemRequestsDAO::class)]
class UsageStatsInstitutionMetricsTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20200113.log';

    private int $contextId;
    private int $submissionId;

    protected function getAffectedTables(): array
    {
        return [
            'usage_stats_total_temporary_records',
            'usage_stats_unique_item_investigations_temporary_records',
            'usage_stats_unique_item_requests_temporary_records',
            'usage_stats_institution_temporary_records',
            'metrics_counter_submission_institution_daily',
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
        // The temporary and metrics tables have foreign keys to the journal/server, submission and institution tables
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

    public function testCompileInstitutionDailyMetrics(): void
    {
        $institutionA = $this->institutionIds[] = DB::table('institutions')->insertGetId(['context_id' => $this->contextId], 'institution_id');
        $institutionB = $this->institutionIds[] = DB::table('institutions')->insertGetId(['context_id' => $this->contextId], 'institution_id');
        // line number => [assoc type, institutions]
        $lines = [
            1 => [Application::ASSOC_TYPE_SUBMISSION, [$institutionA, $institutionB]],
            2 => [Application::ASSOC_TYPE_SUBMISSION, [$institutionA]],
            3 => [Application::ASSOC_TYPE_SUBMISSION_FILE, [$institutionB]],
            4 => [Application::ASSOC_TYPE_SUBMISSION_FILE, []],
        ];
        foreach ($lines as $lineNumber => [$assocType, $institutionIds]) {
            $this->insertTemporaryRecord('usage_stats_total_temporary_records', $lineNumber, $assocType);
            foreach ($institutionIds as $institutionId) {
                DB::table('usage_stats_institution_temporary_records')->insert(['load_id' => self::LOAD_ID, 'line_number' => $lineNumber, 'institution_id' => $institutionId]);
            }
        }
        // The unique investigations: the temporary table contains only the unique clicks
        $this->insertTemporaryRecord('usage_stats_unique_item_investigations_temporary_records', 1, Application::ASSOC_TYPE_SUBMISSION);
        $this->insertTemporaryRecord('usage_stats_unique_item_investigations_temporary_records', 2, Application::ASSOC_TYPE_SUBMISSION);

        // Investigations include the requests (COUNTER), so the request of line 3 is also an investigation
        $expected = [
            $institutionA => [2, 2, 0],
            $institutionB => [2, 1, 1],
        ];
        (new CompileCounterSubmissionInstitutionDailyMetrics(self::LOAD_ID))->handle();
        $this->assertSame($expected, $this->getInstitutionMetrics());

        // Compiling again replaces the metrics
        (new CompileCounterSubmissionInstitutionDailyMetrics(self::LOAD_ID))->handle();
        $this->assertSame($expected, $this->getInstitutionMetrics());
    }

    private function insertTemporaryRecord(string $table, int $lineNumber, int $assocType): void
    {
        $record = [
            'date' => '2020-01-13 10:0' . $lineNumber . ':00',
            'ip' => 'ip' . $lineNumber,
            'user_agent' => 'ua1',
            'line_number' => $lineNumber,
            'context_id' => $this->contextId,
            'submission_id' => $this->submissionId,
            'assoc_type' => $assocType,
            'country' => '',
            'region' => '',
            'city' => '',
            'load_id' => self::LOAD_ID,
        ];
        if ($table === 'usage_stats_total_temporary_records') {
            $record['canonical_url'] = 'url' . $lineNumber;
        }
        DB::table($table)->insert($record);
    }

    /**
     * @return array Institution ID => [investigations, unique investigations, requests]
     */
    private function getInstitutionMetrics(): array
    {
        $columns = array_slice(StatisticsHelper::getCounterMetricsColumns(), 0, 3);
        $metrics = [];
        foreach (DB::table('metrics_counter_submission_institution_daily')->where('load_id', self::LOAD_ID)->orderBy('institution_id')->get() as $row) {
            $metrics[(int) $row->institution_id] = array_map(fn (string $column) => (int) $row->{$column}, $columns);
        }
        return $metrics;
    }
}
