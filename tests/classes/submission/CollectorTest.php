<?php

/**
 * @file tests/classes/submission/CollectorTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CollectorTest
 *
 * @brief Tests for filtering submissions by the date they were submitted.
 */

namespace PKP\tests\classes\submission;

use APP\core\Application;
use APP\facades\Repo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\submission\Collector;
use PKP\tests\PKPTestCase;

#[CoversClass(Collector::class)]
class CollectorTest extends PKPTestCase
{
    /** @var array<string, int> IDs of the test submissions, keyed by their submission date */
    protected array $submissionIds = [];

    protected int $contextId;

    protected function setUp(): void
    {
        parent::setUp();

        $contextId = Application::getContextDAO()->getAll(false)->toIterator()->current()?->getId();
        if (!$contextId) {
            $this->markTestSkipped('There is no context to add test submissions to.');
        }
        $this->contextId = $contextId;

        // The test submissions are removed by the rollback in tearDown()
        DB::beginTransaction();
        foreach (['2026-01-31 23:59:59', '2026-02-01 00:00:00', '2026-02-15 12:00:00', '2026-02-28 23:59:59', '2026-03-01 00:00:00'] as $dateSubmitted) {
            $this->submissionIds[$dateSubmitted] = DB::table('submissions')->insertGetId([
                'context_id' => $this->contextId,
                'date_submitted' => $dateSubmitted,
                'submission_progress' => '',
            ], 'submission_id');
        }
        // A submission that wasn't submitted yet has no date
        $this->submissionIds['incomplete'] = DB::table('submissions')->insertGetId([
            'context_id' => $this->contextId,
            'submission_progress' => 'start',
        ], 'submission_id');
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel()) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public static function dateRanges(): array
    {
        return [
            'both days are included' => ['2026-02-01', '2026-02-28', ['2026-02-01 00:00:00', '2026-02-15 12:00:00', '2026-02-28 23:59:59']],
            'only a start' => ['2026-02-28', null, ['2026-02-28 23:59:59', '2026-03-01 00:00:00']],
            'only an end' => [null, '2026-01-31', ['2026-01-31 23:59:59']],
            'a single day' => ['2026-02-15', '2026-02-15', ['2026-02-15 12:00:00']],
            'no range' => [null, null, ['2026-01-31 23:59:59', '2026-02-01 00:00:00', '2026-02-15 12:00:00', '2026-02-28 23:59:59', '2026-03-01 00:00:00', 'incomplete']],
        ];
    }

    /**
     * @param string[] $expectedDates The submission dates of the expected submissions
     */
    #[DataProvider('dateRanges')]
    public function testFilterByDateSubmitted(?string $start, ?string $end, array $expectedDates): void
    {
        $ids = Repo::submission()->getCollector()
            ->filterByContextIds([$this->contextId])
            ->filterBySubmissionIds(array_values($this->submissionIds))
            ->filterByDateSubmitted($start, $end)
            ->getIds()
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $expectedIds = array_map(fn (string $date) => $this->submissionIds[$date], $expectedDates);
        sort($expectedIds);

        $this->assertSame($expectedIds, $ids);
    }
}
