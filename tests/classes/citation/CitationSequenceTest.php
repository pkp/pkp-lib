<?php

/**
 * @file tests/classes/citation/CitationSequenceTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CitationSequenceTest
 *
 * @ingroup tests_classes_citation
 *
 * @see \PKP\citation\Repository
 *
 * @brief Test that saving bibliography order preserves citation IDs and keeps uncited references last.
 */

namespace PKP\tests\classes\citation;

use APP\facades\Repo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\citation\Repository;
use PKP\tests\DatabaseTestCase;

#[CoversClass(Repository::class)]
class CitationSequenceTest extends DatabaseTestCase
{
    public function testSaveOrderPreservesIdsAndAppendsUncitedReferences(): void
    {
        $publicationId = DB::table('publications')->min('publication_id');
        if (!$publicationId) {
            $this->markTestSkipped('Needs a publication.');
        }

        DB::beginTransaction();
        try {
            $rows = DB::table('citations')->where('publication_id', $publicationId);
            $order = fn () => (clone $rows)->orderBy('seq')->pluck('citation_id')->map(fn ($id) => (int) $id)->all();
            $originalIds = $order();
            $seq = (int) (clone $rows)->max('seq');
            $ids = [];
            foreach (['Adams', 'Lee', 'Zhang'] as $name) {
                $ids[] = DB::table('citations')->insertGetId([
                    'publication_id' => $publicationId,
                    'raw_citation' => $name,
                    'seq' => ++$seq,
                ], 'citation_id');
            }

            $repository = Repo::citation();
            $cited = [(string) $ids[2], (string) $ids[0]];
            $repository->syncBibliographyOrder($publicationId, $cited);
            $expected = [$ids[2], $ids[0], ...$originalIds, $ids[1]];
            $this->assertSame($expected, $order());
            $this->assertEquals(range(1, count($expected)), (clone $rows)->orderBy('seq')->pluck('seq')->all());
            $repository->syncBibliographyOrder($publicationId, $cited);
            $repository->syncBibliographyOrder($publicationId, []);
            $this->assertSame($expected, $order());
        } finally {
            DB::rollBack();
        }
    }
}
