<?php

/**
 * @file classes/peerReview/PeerReviewLoader.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PeerReviewLoader
 *
 * @brief Loads the data behind the public peer review record and summary for a set of submissions.
 *
 * All queries run once for the whole set. Use the `OpenPeerReview` facade rather than calling this directly.
 *
 * See `OpenPeerReviewVersionRules` for how publication versions affect review status.
 */

namespace PKP\peerReview;

use APP\facades\Repo;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use PKP\context\Context;
use PKP\db\DAORegistry;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewer\recommendation\ReviewerRecommendation;
use PKP\submission\reviewRound\authorResponse\AuthorResponse;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submission\reviewRound\ReviewRoundDAO;

final readonly class PeerReviewLoader
{
    /** @var Collection<int, Submission> $submissions */
    private Collection $submissions;

    private function __construct(Enumerable $submissions, private Context $context)
    {
        // Materialize the submission collection once here for reuse.
        $this->submissions = $submissions->collect();
    }

    /**
     * Load the review data for the given submissions.
     *
     * NB: All submissions are assumed to belong to the given context.
     *
     * @param Enumerable<int, Submission> $submissions
     *
     * @return Collection<int, OpenReviewSubmissionData> keyed by submission ID
     */
    public static function load(Enumerable $submissions, Context $context): Collection
    {
        return (new self($submissions, $context))->loadReviewData();
    }

    /**
     * @return Collection<int, OpenReviewSubmissionData> keyed by submission ID
     */
    private function loadReviewData(): Collection
    {
        $allPublishedPublicationIds = $this->getPublishedPublicationIds()
            ->flatten()
            ->toArray();

        $acceptedReviewAssignments = $this->getAcceptedReviewAssignments($allPublishedPublicationIds);
        $publicReviewRounds = $this->getPublicReviewRounds($allPublishedPublicationIds);
        $authorResponses = $this->getAuthorResponses($publicReviewRounds);
        $recommendationTypes = ReviewerRecommendation::withContextId($this->context->getId())
            ->get()
            ->keyBy('reviewerRecommendationId');

        $pmurReviewRoundIds = OpenPeerReviewVersionRules::pmurReviewRoundIds($this->submissions);
        $finalVersionReviewRoundIds = OpenPeerReviewVersionRules::finalVersionReviewRoundIds($this->submissions);
        $finalVersionDatesPublished = OpenPeerReviewVersionRules::finalVersionDatesPublished($this->submissions);

        return $this->submissions
            ->keyBy(fn (Submission $submission) => $submission->getId())
            ->map(
                function (Submission $submission, int $submissionId) use (
                    $acceptedReviewAssignments,
                    $publicReviewRounds,
                    $authorResponses,
                    $recommendationTypes,
                    $pmurReviewRoundIds,
                    $finalVersionReviewRoundIds,
                    $finalVersionDatesPublished
                ) {
                    $reviewAssignments = $acceptedReviewAssignments->get($submissionId, collect());
                    $reviewRounds = $publicReviewRounds->get($submissionId, collect());
                    return new OpenReviewSubmissionData(
                        $submission,
                        $this->context,
                        $reviewAssignments,
                        $reviewRounds,
                        $authorResponses->only($reviewRounds->keys()),
                        $recommendationTypes,
                        $pmurReviewRoundIds->get($submissionId, []),
                        $finalVersionReviewRoundIds->get($submissionId, []),
                        $finalVersionDatesPublished->get($submissionId)
                    );
                }
            );
    }

    /**
     * Returns collection of published publication IDs by submission ID
     *
     * @return Collection<int, int[]> key: submission ID; value published publication IDs
     */
    private function getPublishedPublicationIds(): Collection
    {
        return $this->submissions
            ->mapWithKeys(function (Submission $submission) {
                $publishedPublicationIds = Arr::map(
                    $submission->getPublishedPublications(),
                    fn (Publication $publication) => $publication->getId()
                );

                return [$submission->getId() => $publishedPublicationIds];
            });
    }

    /**
     * Get all accepted, publicly visible review assignments on published publications keyed by submission ID.
     * Completed/editor-confirmed reviews are exposed/counted while unconfirmed ones are used as part of
     * tracking review status across rounds in progress.
     *
     * NB: Private (i.e. not publicly visible) reviews and unaccepted invitations are deliberately excluded here.
     *
     * @return Collection<int, Collection<int, ReviewAssignment>> [submissionId => [reviewAssignmentId => reviewAssignment]]
     */
    private function getAcceptedReviewAssignments(array $allPublishedPublicationIds): Collection
    {
        return Repo::reviewAssignment()
            ->getCollector()
            ->filterByPublicationIds($allPublishedPublicationIds)
            ->filterByIsPubliclyVisible(true)
            ->filterByIsAccepted(true)
            ->getMany()
            // Materialize the lazy collection: it is iterated once per consumer
            // below and each LazyCollection iteration re-runs the query and
            // re-hydrates every assignment
            ->collect()
            ->groupBy(
                fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getSubmissionId(),
                preserveKeys: true
            );
    }

    /**
     * Get the review rounds that are part of the public peer review record, keyed by submission ID.
     * NB: Only review rounds associated with a published publication are considered.
     *
     * @param int[] $allPublishedPublicationIds
     *
     * @return Collection<int, Collection<int, ReviewRound>> [submissionId => [reviewRoundId => reviewRound]]
     */
    private function getPublicReviewRounds(array $allPublishedPublicationIds): Collection
    {
        if (empty($allPublishedPublicationIds)) {
            return collect();
        }

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');

        return collect($reviewRoundDao->getByPublicationIds($allPublishedPublicationIds)->toAssociativeArray())
            ->groupBy(
                fn (ReviewRound $reviewRound) => $reviewRound->getSubmissionId(),
                preserveKeys: true
            );
    }

    /**
     * Get the author responses for the given review rounds, keyed by review round ID.
     *
     * @param Collection<int, Collection<int, ReviewRound>> $publicReviewRounds as returned by getPublicReviewRounds()
     *
     * @return Collection<int, Collection<int, AuthorResponse>> [reviewRoundId => authorResponses]
     */
    private function getAuthorResponses(Collection $publicReviewRounds): Collection
    {
        $allReviewRoundIds = $publicReviewRounds
            ->flatMap(fn (Collection $reviewRounds) => $reviewRounds->keys())
            ->all();

        return empty($allReviewRoundIds)
            ? collect()
            : AuthorResponse::withReviewRoundIds($allReviewRoundIds)
                ->get()
                // Use a base collection to get around Eloquent behaviour
                // where `only()` filters by model key, not by array key
                ->toBase()
                ->groupBy('reviewRoundId');
    }
}
