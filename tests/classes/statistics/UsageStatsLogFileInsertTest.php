<?php

/**
 * @file tests/classes/statistics/UsageStatsLogFileInsertTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class UsageStatsLogFileInsertTest
 *
 * @ingroup tests_classes_statistics
 *
 * @brief Tests that the log entries, inserted in batches, all end up in the usage stats temporary tables,
 *  and that an entry that cannot be inserted into a table does not affect the others of its batch,
 *  nor the other tables, except that an entry missing in the totals table is left out of all of them.
 */

namespace PKP\tests\classes\statistics;

use APP\core\Application;
use APP\jobs\statistics\ProcessUsageStatsLogFile;
use APP\statistics\StatisticsHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\jobs\statistics\PKPProcessUsageStatsLogFile;
use PKP\task\FileLoader;
use PKP\tests\DatabaseTestCase;

#[CoversClass(PKPProcessUsageStatsLogFile::class)]
class UsageStatsLogFileInsertTest extends DatabaseTestCase
{
    private const LOAD_ID = 'usage_events_20200114.log';
    /** More than two batches, the last one not full */
    private const LINES = 250;

    private int $contextId;
    private int $submissionId;
    private ?int $institutionId = null;

    protected function getAffectedTables(): array
    {
        return [
            'usage_stats_total_temporary_records',
            'usage_stats_institution_temporary_records',
            ...$this->getUniqueTables('investigations'),
            ...$this->getUniqueTables('requests'),
        ];
    }

    /**
     * Get the temporary tables for the unique investigations or requests. OMP also has one for the titles.
     */
    private function getUniqueTables(string $type): array
    {
        return array_values(array_filter([
            "usage_stats_unique_item_{$type}_temporary_records",
            "usage_stats_unique_title_{$type}_temporary_records",
        ], fn (string $table) => Schema::hasTable($table)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $contextIdColumn = Application::getContextDAO()->primaryKeyColumn;
        $contextId = DB::table(Application::getContextDAO()->tableName)->min($contextIdColumn);
        $submissionId = $contextId ? DB::table('submissions')->where('context_id', $contextId)->min('submission_id') : null;
        if (!$submissionId) {
            $this->markTestSkipped('Needs a context with a submission.');
        }
        $this->contextId = (int) $contextId;
        $this->submissionId = (int) $submissionId;
        $this->institutionId = DB::table('institutions')->insertGetId(['context_id' => $this->contextId], 'institution_id');
        $this->mockRequest();
    }

    protected function tearDown(): void
    {
        @unlink($this->getDispatchFilePath());
        DB::table('institutions')->where('institution_id', $this->institutionId)->delete();
        parent::tearDown();
    }

    public function testAllEntriesAreInserted(): void
    {
        $errors = $this->processLines([]);

        $all = range(1, self::LINES);
        $this->assertSame('', $errors);
        $this->assertSame($all, $this->getLineNumbers('usage_stats_total_temporary_records'));
        foreach ($this->getUniqueTables('investigations') as $table) {
            $this->assertSame($this->filter($all, 2), $this->getLineNumbers($table), $table);
        }
        foreach ($this->getUniqueTables('requests') as $table) {
            $this->assertSame($this->filter($all, 4), $this->getLineNumbers($table), $table);
        }
        $this->assertSame($this->filter($all, 5), $this->getLineNumbers('usage_stats_institution_temporary_records'));
    }

    public function testOnlyInvalidEntriesAreSkipped(): void
    {
        $unknownSubmissionId = DB::table('submissions')->max('submission_id') + 1000;
        $unknownInstitutionId = $this->institutionId + 1000;

        $errors = $this->processLines([
            40 => ['submissionId' => $unknownSubmissionId],
            160 => ['institutionIds' => [$unknownInstitutionId]],
        ]);

        $all = range(1, self::LINES);
        $this->assertSame(2, substr_count($errors, self::LOAD_ID . ' '), $errors);
        $valid = array_diff($all, [40]);
        $this->assertSame(array_values($valid), $this->getLineNumbers('usage_stats_total_temporary_records'));
        foreach ($this->getUniqueTables('investigations') as $table) {
            $this->assertSame($this->filter($valid, 2), $this->getLineNumbers($table), $table);
        }
        foreach ($this->getUniqueTables('requests') as $table) {
            $this->assertSame($this->filter($valid, 4), $this->getLineNumbers($table), $table);
        }
        // Without its institution, the entry of line 160 is still a view or download, also a unique one
        $this->assertSame($this->filter(array_diff($valid, [160]), 5), $this->getLineNumbers('usage_stats_institution_temporary_records'));
    }

    /**
     * Process a log file in which every second line is of a submission, every fourth a download, and every fifth has an institution
     *
     * @param array $changes Line number => changed properties
     *
     * @return string The logged errors
     */
    private function processLines(array $changes): string
    {
        $lines = [];
        for ($i = 1; $i <= self::LINES; $i++) {
            $lines[] = json_encode(array_merge([
                'time' => date('Y-m-d H:i:s', strtotime('2020-01-14 10:00:00') + $i),
                'ip' => hash('sha256', 'ip' . $i),
                'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
                'canonicalUrl' => 'https://example.org/index.php/test/' . $i,
                'assocType' => match (true) {
                    $i % 4 === 0 => Application::ASSOC_TYPE_SUBMISSION_FILE,
                    $i % 2 === 0 => Application::ASSOC_TYPE_SUBMISSION,
                    default => Application::getContextAssocType(),
                },
                'contextId' => $this->contextId,
                'submissionId' => $i % 2 === 0 ? $this->submissionId : null,
                'representationId' => null,
                'submissionFileId' => null,
                'fileType' => null,
                'country' => null,
                'region' => null,
                'city' => null,
                'institutionIds' => $i % 5 === 0 ? [$this->institutionId] : [],
                'version' => Application::get()->getCurrentVersion()->getVersionString(),
                'issueId' => null,
                'issueGalleyId' => null,
                'chapterId' => null,
                'seriesId' => null,
            ], $changes[$i] ?? []));
        }
        file_put_contents($this->getDispatchFilePath(), implode("\n", $lines) . "\n");

        $errorLog = tempnam(sys_get_temp_dir(), 'errorLog');
        $previousErrorLog = ini_set('error_log', $errorLog);
        try {
            (new ProcessUsageStatsLogFile(self::LOAD_ID))->handle();
            return file_get_contents($errorLog);
        } finally {
            ini_set('error_log', $previousErrorLog);
            @unlink($errorLog);
        }
    }

    /**
     * Get the line numbers that are multiples of $divisor
     */
    private function filter(array $lineNumbers, int $divisor): array
    {
        return array_values(array_filter($lineNumbers, fn (int $lineNumber) => $lineNumber % $divisor === 0));
    }

    private function getLineNumbers(string $table): array
    {
        return DB::table($table)
            ->where('load_id', self::LOAD_ID)
            ->orderBy('line_number')
            ->pluck('line_number')
            ->map(fn ($lineNumber) => (int) $lineNumber)
            ->all();
    }

    private function getDispatchFilePath(): string
    {
        return StatisticsHelper::getUsageStatsDirPath() . '/' . FileLoader::FILE_LOADER_PATH_DISPATCH . '/' . self::LOAD_ID;
    }
}
