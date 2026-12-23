<?php

/**
 * @file tests/classes/statistics/UsageStatsClicksTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsClicksTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests for the removal of double clicks and the counting of unique clicks
 *  in the usage stats temporary tables, following COUNTER 7.2 and 7.3.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\db\DAORegistry;
use PKP\statistics\PKPTemporaryItemInvestigationsDAO;
use PKP\statistics\PKPTemporaryItemRequestsDAO;
use PKP\statistics\PKPTemporaryTotalsDAO;
use PKP\tests\DatabaseTestCase;

#[CoversClass(PKPTemporaryItemInvestigationsDAO::class)]
#[CoversClass(PKPTemporaryItemRequestsDAO::class)]
#[CoversClass(PKPTemporaryTotalsDAO::class)]
class UsageStatsClicksTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20260101.log';
    private const OTHER_LOAD_ID = 'usage_events_20260102.log';

    private int $contextId;

    /** @var int[] */
    private array $submissionIds;

    protected function getAffectedTables(): array
    {
        return [
            'usage_stats_total_temporary_records',
            'usage_stats_unique_item_investigations_temporary_records',
            'usage_stats_unique_item_requests_temporary_records',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The temporary tables have foreign keys to the journal/server and submission tables
        $contextIdColumn = Application::getContextDAO()->primaryKeyColumn;
        $contextId = DB::table(Application::getContextDAO()->tableName)->min($contextIdColumn);
        $submissionIds = $contextId ? DB::table('submissions')->where('context_id', $contextId)->orderBy('submission_id')->limit(3)->pluck('submission_id')->all() : [];
        if (count($submissionIds) < 3) {
            $this->markTestSkipped('Needs a context with at least three submissions.');
        }
        $this->contextId = (int) $contextId;
        $this->submissionIds = array_map('intval', $submissionIds);

        foreach ($this->getAffectedTables() as $table) {
            DB::table($table)->delete();
        }
    }

    /**
     * Each row: [line number, time, submission (index 0-2), ip, user agent, load ID].
     * Rows of the same reader (IP + user agent) for the same submission in the same clock hour
     * are one unique click; only the last one is kept.
     */
    public static function uniqueClicksProvider(): array
    {
        return [
            'two clicks in the same hour' => [
                [[1, '10:05:00'], [2, '10:40:00']],
                [2],
            ],
            'clicks in two hours, less than 60 minutes apart' => [
                [[1, '10:59:00'], [2, '11:01:00']],
                [1, 2],
            ],
            'clicks less than 60 minutes apart from each other, over two hours' => [
                [[1, '10:10:00'], [2, '10:50:00'], [3, '11:30:00']],
                [2, 3],
            ],
            'different submissions' => [
                [[1, '10:05:00', 0], [2, '10:06:00', 1]],
                [1, 2],
            ],
            'different IPs' => [
                [[1, '10:05:00', 0, 'ip1'], [2, '10:06:00', 0, 'ip2']],
                [1, 2],
            ],
            'different user agents' => [
                [[1, '10:05:00', 0, 'ip1', 'ua1'], [2, '10:06:00', 0, 'ip1', 'ua2']],
                [1, 2],
            ],
            'crawler with many clicks' => [
                [
                    [1, '10:00:00', 0], [2, '10:00:05', 1], [3, '10:00:10', 2],
                    [4, '10:20:00', 0], [5, '10:20:05', 1], [6, '10:20:10', 2],
                    [7, '10:40:00', 0], [8, '10:40:05', 1], [9, '10:40:10', 2],
                    [10, '11:45:00', 0], [11, '11:45:05', 1], [12, '11:45:10', 2],
                ],
                [7, 8, 9, 10, 11, 12],
            ],
        ];
    }

    #[DataProvider('uniqueClicksProvider')]
    public function testCompileUniqueInvestigations(array $rows, array $expectedLineNumbers): void
    {
        $this->assertUniqueClicks('TemporaryItemInvestigationsDAO', 'usage_stats_unique_item_investigations_temporary_records', $rows, $expectedLineNumbers);
    }

    #[DataProvider('uniqueClicksProvider')]
    public function testCompileUniqueRequests(array $rows, array $expectedLineNumbers): void
    {
        $this->assertUniqueClicks('TemporaryItemRequestsDAO', 'usage_stats_unique_item_requests_temporary_records', $rows, $expectedLineNumbers);
    }

    public function testCompileUniqueClicksOnlyConsidersTheLoadId(): void
    {
        $table = 'usage_stats_unique_item_investigations_temporary_records';
        $this->insertUniqueClicksRows($table, [
            [1, '10:05:00'],
            [2, '10:40:00'],
            [1, '10:05:00', 0, 'ip1', 'ua1', self::OTHER_LOAD_ID],
            [2, '10:40:00', 0, 'ip1', 'ua1', self::OTHER_LOAD_ID],
        ]);

        DAORegistry::getDAO('TemporaryItemInvestigationsDAO')->compileUniqueClicks(self::LOAD_ID);

        $this->assertSame([2], $this->getLineNumbers($table, self::LOAD_ID));
        $this->assertSame([1, 2], $this->getLineNumbers($table, self::OTHER_LOAD_ID));
    }

    /**
     * Each row: [line number, time, URL, load ID].
     * Clicks on the same URL by the same reader less than 30 seconds apart are a double click;
     * the earlier one is removed.
     */
    public static function doubleClicksProvider(): array
    {
        return [
            'second click within 30 seconds' => [
                [[1, '10:00:00'], [2, '10:00:20']],
                [2],
            ],
            'two clicks in the same second' => [
                [[1, '10:00:00'], [2, '10:00:00']],
                [2],
            ],
            'second click after 29 seconds' => [
                [[1, '10:00:00'], [2, '10:00:29']],
                [2],
            ],
            'second click after exactly 30 seconds' => [
                [[1, '10:00:00'], [2, '10:00:30']],
                [1, 2],
            ],
            'second click after more than 30 seconds' => [
                [[1, '10:00:00'], [2, '10:00:35']],
                [1, 2],
            ],
            'several clicks, each within 30 seconds of the next' => [
                [[1, '10:00:00'], [2, '10:00:20'], [3, '10:00:40']],
                [3],
            ],
            'different URLs' => [
                [[1, '10:00:00', 'url1'], [2, '10:00:10', 'url2']],
                [1, 2],
            ],
        ];
    }

    #[DataProvider('doubleClicksProvider')]
    public function testRemoveDoubleClicks(array $rows, array $expectedLineNumbers): void
    {
        $table = 'usage_stats_total_temporary_records';
        $this->insertDoubleClicksRows($table, $rows);

        DAORegistry::getDAO('TemporaryTotalsDAO')->removeDoubleClicks(self::LOAD_ID, 30);

        $this->assertSame($expectedLineNumbers, $this->getLineNumbers($table, self::LOAD_ID));
    }

    public function testRemoveDoubleClicksOnlyConsidersTheLoadId(): void
    {
        $table = 'usage_stats_total_temporary_records';
        $this->insertDoubleClicksRows($table, [
            [1, '10:00:00'],
            [2, '10:00:20'],
            [1, '10:00:00', 'url1', self::OTHER_LOAD_ID],
            [2, '10:00:20', 'url1', self::OTHER_LOAD_ID],
        ]);

        DAORegistry::getDAO('TemporaryTotalsDAO')->removeDoubleClicks(self::LOAD_ID, 30);

        $this->assertSame([2], $this->getLineNumbers($table, self::LOAD_ID));
        $this->assertSame([1, 2], $this->getLineNumbers($table, self::OTHER_LOAD_ID));
    }

    private function assertUniqueClicks(string $daoName, string $table, array $rows, array $expectedLineNumbers): void
    {
        $this->insertUniqueClicksRows($table, $rows);

        DAORegistry::getDAO($daoName)->compileUniqueClicks(self::LOAD_ID);

        $this->assertSame($expectedLineNumbers, $this->getLineNumbers($table, self::LOAD_ID));
    }

    private function insertUniqueClicksRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            [$lineNumber, $time, $submission, $ip, $userAgent, $loadId] = $row + [2 => 0, 'ip1', 'ua1', self::LOAD_ID];
            DB::table($table)->insert([
                'date' => $this->getDate($loadId, $time),
                'ip' => $ip,
                'user_agent' => $userAgent,
                'line_number' => $lineNumber,
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionIds[$submission],
                'assoc_type' => Application::ASSOC_TYPE_SUBMISSION,
                'load_id' => $loadId,
            ]);
        }
    }

    private function insertDoubleClicksRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            [$lineNumber, $time, $url, $loadId] = $row + [2 => 'url1', self::LOAD_ID];
            DB::table($table)->insert([
                'date' => $this->getDate($loadId, $time),
                'ip' => 'ip1',
                'user_agent' => 'ua1',
                'line_number' => $lineNumber,
                'canonical_url' => $url,
                'context_id' => $this->contextId,
                'submission_id' => $this->submissionIds[0],
                'assoc_type' => Application::ASSOC_TYPE_SUBMISSION,
                'load_id' => $loadId,
            ]);
        }
    }

    /**
     * The rows of a log file are from the day in its name.
     */
    private function getDate(string $loadId, string $time): string
    {
        return date('Y-m-d', strtotime(substr($loadId, -12, 8))) . ' ' . $time;
    }

    private function getLineNumbers(string $table, string $loadId): array
    {
        return DB::table($table)
            ->where('load_id', $loadId)
            ->orderBy('line_number')
            ->pluck('line_number')
            ->map(fn ($lineNumber) => (int) $lineNumber)
            ->all();
    }
}
