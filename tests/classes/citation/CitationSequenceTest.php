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
 * @brief Test that saving citation order preserves citation IDs and keeps uncited references last.
 */

namespace PKP\tests\classes\citation;

use APP\facades\Repo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\citation\enum\CitationProcessingStatus;
use PKP\citation\Repository;
use PKP\jobs\citation\ExtractPidsJob;
use PKP\plugins\Hook;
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
            // Leave a gap as if references had been deleted before the editor saved.
            $seq = (int) (clone $rows)->max('seq') + 2;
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

    public function testMetadataJobPreservesOrderChangedAfterItReadTheCitation(): void
    {
        $publicationId = DB::table('publications')->min('publication_id');
        if (!$publicationId) {
            $this->markTestSkipped('Needs a publication.');
        }

        $hooks = & Hook::getHooks();
        $originalHooks = $hooks;
        DB::beginTransaction();
        try {
            $repository = Repo::citation();
            $seq = $repository->getLastSeq($publicationId) + 2;
            $citation = $repository->newDataObject([
                'publicationId' => $publicationId,
                'rawCitation' => 'Zhang. https://doi.org/10.1234/example',
                'processingStatus' => CitationProcessingStatus::QUEUED->value,
                'seq' => $seq,
            ]);
            $id = $repository->add($citation);

            // Simulate an editor moving the reference just before the job saves its results.
            Hook::add('Citation::edit', function ($hookName, $args) use ($repository, $publicationId, $id, $seq) {
                self::assertSame($seq, $args[0]->getSequence());
                self::assertSame($seq, $args[1]->getSequence());
                $repository->syncBibliographyOrder($publicationId, [$id]);
                return Hook::CONTINUE;
            });
            (new ExtractPidsJob(1, $id))->handle();

            $saved = $repository->get($id);
            self::assertSame(1, $saved->getSequence());
            self::assertSame('10.1234/example', $saved->getData('doi'));
            self::assertSame(CitationProcessingStatus::PID_EXTRACTED->value, $saved->getProcessingStatus());
        } finally {
            $hooks = $originalHooks;
            DB::rollBack();
        }
    }

    public function testOrderIgnoresReferencesFromAnotherPublication(): void
    {
        $publicationIds = DB::table('publications')->orderBy('publication_id')->limit(2)->pluck('publication_id');
        if ($publicationIds->count() < 2) {
            $this->markTestSkipped('Needs two publications.');
        }

        DB::beginTransaction();
        try {
            $ids = [];
            foreach ($publicationIds as $publicationId) {
                $seq = DB::table('citations')->where('publication_id', $publicationId)->max('seq');
                $ids[] = DB::table('citations')->insertGetId([
                    'publication_id' => $publicationId,
                    'raw_citation' => 'Adams',
                    'seq' => (int) $seq + 2,
                ], 'citation_id');
            }

            // A stale ID must neither take a position here nor move the other publication's reference.
            $foreign = DB::table('citations')->where('publication_id', $publicationIds[1]);
            $before = (clone $foreign)->orderBy('seq')->pluck('seq', 'citation_id')->all();
            Repo::citation()->syncBibliographyOrder($publicationIds[0], [$ids[1], $ids[0]]);
            self::assertSame($ids[0], (int) DB::table('citations')->where('publication_id', $publicationIds[0])->where('seq', 1)->value('citation_id'));
            self::assertSame($before, $foreign->orderBy('seq')->pluck('seq', 'citation_id')->all());
        } finally {
            DB::rollBack();
        }
    }
}
