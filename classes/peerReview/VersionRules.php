<?php

/**
 * @file classes/peerReview/VersionRules.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class VersionRules
 *
 * @brief Rules for how publication versions affect a submission's public peer review status.
 *
 * Review status is calculated differently for pre- and post-publication peer review
 *
 * Review status for submissions with a published PMUR version:
 * - review rounds on PMUR versions DO count, whether the version is published or not
 * - review rounds on VoR versions never/DO NOT count (their reviews are still shown)
 * - a published VoR implies, and therefore marks, peer review status complete for a submission
 *
 * Submissions without a published PMUR count the review rounds on all their published versions
 */

namespace PKP\peerReview;

use APP\publication\enums\VersionStage;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Collection;
use PKP\db\DAORegistry;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submission\reviewRound\ReviewRoundDAO;

final class VersionRules
{
    /**
     * Whether the submission has a published PMUR version
     */
    public static function hasPublishedPmur(Submission $submission): bool
    {
        // `tryFrom` since OPS has no PMUR
        $pmurStage = VersionStage::tryFrom('PMUR');
        if ($pmurStage === null) {
            return false;
        }

        return collect($submission->getPublishedPublications())
            ->contains(fn (Publication $publication) => $publication->getVersion()?->stage === $pmurStage);
    }

    /**
     * Whether a published VoR has ended peer review for a submission: it has a published PMUR and a published VoR
     */
    public static function isEndedByFinalVersion(Submission $submission): bool
    {
        return self::hasPublishedPmur($submission)
            && collect($submission->getPublishedPublications())
                ->contains(
                    fn (Publication $publication) =>
                    $publication->getVersion()?->stage === VersionStage::finalVersionStage()
                );
    }

    /**
     * Whether a review round counts toward a submission's review status.
     * Review rounds associated with a VoR do not count for submissions with a published PMUR
     *
     * @param int[] $finalVersionReviewRoundIds The submission's VoR review round IDs (see `self::finalVersionReviewRoundIds()`)
     */
    public static function countsTowardStatus(int $reviewRoundId, array $finalVersionReviewRoundIds): bool
    {
        return !in_array($reviewRoundId, $finalVersionReviewRoundIds);
    }

    /**
     * Review round IDs associated with a PMUR (both published and unpublished), for submissions with a published PMUR
     * Used when considering a newly started PMUR review round as part of the review summary
     *
     * @param Collection<int, Submission> $submissions
     *
     * @return Collection<int, int[]> Array of review round IDs keyed by submission ID
     */
    public static function pmurReviewRoundIds(Collection $submissions): Collection
    {
        // `tryFrom` since OPS has no PMUR
        $pmurStage = VersionStage::tryFrom('PMUR');
        if ($pmurStage === null) {
            return collect();
        }

        return self::reviewRoundIdsByVersionStage($submissions, $pmurStage);
    }

    /**
     * Review round IDs associated with the final version stage (VoR) for submissions with a published PMUR
     *
     * NB: Reviews in these rounds are still shown, but do not count towards the review status.
     *
     * @param Collection<int, Submission> $submissions
     *
     * @return Collection<int, int[]> Array of review round IDs keyed by submission ID
     */
    public static function finalVersionReviewRoundIds(Collection $submissions): Collection
    {
        return self::reviewRoundIdsByVersionStage($submissions, VersionStage::finalVersionStage());
    }

    /**
     * Publication date of the earliest published VoR, by submission ID, for submissions with a published PMUR
     *
     * @param Collection<int, Submission> $submissions
     *
     * @return Collection<int, string> key: submission ID; value: VoR date published
     */
    public static function finalVersionDatesPublished(Collection $submissions): Collection
    {
        return $submissions
            ->filter(fn (Submission $submission) => self::hasPublishedPmur($submission))
            ->mapWithKeys(function (Submission $submission) {
                $datePublished = collect($submission->getPublishedPublications())
                    ->filter(fn (Publication $publication) => $publication->getVersion()?->stage === VersionStage::finalVersionStage())
                    ->map(fn (Publication $publication) => $publication->getData('datePublished'))
                    ->filter()
                    ->sort()
                    ->first();
                return [$submission->getId() => $datePublished];
            })
            ->filter();
    }

    /**
     * Review round IDs associated with publications (published and unpublished) that are of a VersionStage stage.
     * NB: For use with submissions with a published PMUR only.
     *
     * @param Collection<int, Submission> $submissions
     *
     * @return Collection<int, int[]> Array of review round IDs keyed by submission ID
     */
    private static function reviewRoundIdsByVersionStage(Collection $submissions, VersionStage $versionStage): Collection
    {
        $publicationIds = $submissions
            ->filter(fn (Submission $submission) => self::hasPublishedPmur($submission))
            ->flatMap(fn (Submission $submission) => collect($submission->getData('publications') ?? [])->all())
            ->filter(fn (Publication $publication) => $publication->getVersion()?->stage === $versionStage)
            ->map(fn (Publication $publication) => $publication->getId())
            ->values()
            ->all();

        if (empty($publicationIds)) {
            return collect();
        }

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $reviewRounds = collect($reviewRoundDao->getByPublicationIds($publicationIds)->toIterator());

        return $reviewRounds
            ->groupBy(fn (ReviewRound $round) => $round->getSubmissionId())
            ->map(fn (Collection $rounds) => $rounds->map(fn (ReviewRound $round) => $round->getId())->all());
    }
}
