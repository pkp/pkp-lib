<?php

/**
 * @file classes/peerReview/SubmissionReviewData.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionReviewData
 *
 * @brief Data Transfer Object (DTO) for providing peer-review related API resources with initial and pre-cached data.
 *
 * Built by `PeerReviewLoader`; reach it via `PeerReview::reviewData()`.
 */

namespace PKP\peerReview;

use APP\submission\Submission;
use Illuminate\Support\Collection;
use PKP\context\Context;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewer\recommendation\ReviewerRecommendation;
use PKP\submission\reviewRound\authorResponse\AuthorResponse;
use PKP\submission\reviewRound\ReviewRound;

readonly class SubmissionReviewData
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
        public array $pmurReviewRoundIds = [],
        /** VoR review round IDs that do not count towards the review status (submissions with a published PMUR only) */
        public array $finalVersionReviewRoundIds = [],
        /** Date the earliest VoR was published, for submissions with a published PMUR; null otherwise. */
        public ?string $finalVersionDatePublished = null
    ) {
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
