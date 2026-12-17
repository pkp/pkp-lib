<?php

/**
 * @file classes/peerReview/OpenReviewSubmissionData.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OpenReviewSubmissionData
 *
 * @brief Data Transfer Object (DTO) for providing peer-review related API resources with initial and pre-cached data.
 *
 * Built by `PeerReviewLoader`; reach it via `OpenPeerReview::reviewData()`.
 */

namespace PKP\peerReview;

use APP\submission\Submission;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use PKP\peerReview\enums\OpenReviewStatus;
use PKP\context\Context;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewer\recommendation\ReviewerRecommendation;
use PKP\submission\reviewRound\authorResponse\AuthorResponse;
use PKP\submission\reviewRound\ReviewRound;

readonly class OpenReviewSubmissionData
{
    public function __construct(
        public Submission $submission,
        public Context $context,
        /** @var Collection<int, ReviewAssignment> accepted, publicly visible assignments on published versions */
        public Collection $reviewAssignments,
        /** @var Collection<int, ReviewRound> review rounds on published versions, keyed by review round ID*/
        public Collection $reviewRounds,
        /** @var Collection<int, Collection<int, AuthorResponse>> keyed by review round ID */
        public Collection $authorResponses,
        /** @var Collection<int, ReviewerRecommendation> keyed by reviewer recommendation ID */
        public Collection $recommendationTypes,
        /** Review round IDs on PMUR versions (published or not), for submissions with a published PMUR; counted even without reviews */
        public array $pmurReviewRoundIds = [],
        /** VoR review round IDs that do not count towards the review status (submissions with a published PMUR only) */
        public array $finalVersionReviewRoundIds = [],
        /** Date the earliest VoR was published, for submissions with a published VoR; null otherwise. */
        public ?string $finalVersionDatePublished = null
    ) {
    }

    /**
     * The public peer review status of the submission as a whole.
     *
     * Rounds are derived from assignments, not ReviewRound objects.
     * Rounds with no public, accepted assignments do not affect the status.
     *
     * For submissions with a published PMUR (see OpenPeerReviewVersionRules):
     * - rounds on a PMUR version are included even when they have no valid review assignments yet
     * - rounds on a VoR version do not affect the status
     *
     * For all submissions, a published VoR overrides the rounds once review has started:
     * the status is "complete," dated with the latest completed and editor-confirmed review,
     * or the VoR's publication date if there is none.
     *
     * NB: DatabaseEngine::filterByPeerReviewStatuses() mirrors these rules in SQL; keep them in step.
     */
    public function reviewStatus(): OpenReviewStatusData
    {
        /** @var Collection<int, Collection<int, ReviewAssignment>> $roundsWithAssignments keyed by review round ID */
        $roundsWithAssignments = $this->reviewAssignments
            ->filter(
                fn (ReviewAssignment $reviewAssignment) =>
                    OpenPeerReviewVersionRules::countsTowardStatus($reviewAssignment->getReviewRoundId(), $this->finalVersionReviewRoundIds)
            )
            ->groupBy(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewRoundId());

        foreach ($this->pmurReviewRoundIds as $pmurReviewRoundId) {
            if (!$roundsWithAssignments->has($pmurReviewRoundId)) {
                $roundsWithAssignments->put($pmurReviewRoundId, collect());
            }
        }

        $reviewStatus = OpenReviewStatusData::combine(
            $roundsWithAssignments->map(
                fn (Enumerable $roundAssignments) =>
                    OpenReviewStatusData::forRound($roundAssignments, $this->context->getNumReviewsPerSubmission())
            )
        );

        if (OpenPeerReviewVersionRules::isEndedByFinalVersion($this->submission) && $reviewStatus->status !== OpenReviewStatus::NotStarted) {
            $reviewStatus = $reviewStatus->completedBy($this->finalVersionDatePublished, $roundsWithAssignments->flatten(1));
        }

        return $reviewStatus;
    }

    /**
     * The open (non-anonymous), editor-confirmed review assignments, one per reviewer.
     * Used for naming the reviewers publicly.
     *
     * @return Collection<int, ReviewAssignment>
     */
    public function openConfirmedReviewAssignments(): Collection
    {
        return $this->reviewAssignments
            ->filter(
                fn (ReviewAssignment $reviewAssignment) =>
                    $reviewAssignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN
                    && $reviewAssignment->isConfirmedByEditor()
            )
            ->unique(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewerId());
    }
}
