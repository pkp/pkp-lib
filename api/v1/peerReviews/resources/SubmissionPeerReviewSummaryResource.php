<?php

/**
 * @file api/v1/peerReviews/resources/SubmissionPeerReviewSummaryResource.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING
 *
 * @class SubmissionPeerReviewSummaryResource
 *
 * @ingroup api_v1_peerReviews
 *
 * @brief Resource that maps a submission to a summary of its peer reviews
 */

namespace PKP\API\v1\peerReviews\resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use PKP\peerReview\SubmissionReviewData;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewRound\enums\PublicReviewStatus;
use PKP\submission\reviewRound\PeerReviewStatusData;

class SubmissionPeerReviewSummaryResource extends JsonResource
{
    use ReviewerRecommendationSummary;

    public function toArray(Request $request)
    {
        /** @var SubmissionReviewData $resource */
        $resource = $this->resource;

        return [
            'submissionId' => $resource->submission->getId(),
            'reviewerRecommendations' => $this->getReviewerRecommendationsSummary($resource->reviewAssignments, $resource->recommendationTypes),
            'submissionPublishedVersionsCount' => count($resource->submission->getPublishedPublications()),
            'reviewerCount' => $this->getReviewerCount($resource->reviewAssignments),
            'submissionCurrentVersion' => $this->getSubmissionLatestPublishedPublication($resource->submission),
            'reviewStatus' => $this->getReviewStatus($resource->reviewAssignments),
        ];
    }

    /**
     * Gets aggregated review round status for submission as a whole.
     *
     * Rounds are derived from assignments, not ReviewRound objects;
     * however, review rounds associated with PMUR publications are included even when
     * they have no valid review assignments yet.
     *
     * Rounds otherwise with no public, accepted assignments do not affect the status.
     *
     * For submissions with a published PMUR (see PeerReviewResourceBuilder):
     * - rounds on a VoR version do not affect the status;
     * - a published VoR overrides the rounds: the status is complete, dated with the latest completed
     *   and editor-confirmed review, or the VoR's publication date if there is none.
     *
     * @param Collection<ReviewAssignment> $reviewAssignments
     *
     * @return array{dateStarted: ?string, dateInProgress: ?string, dateCompleted: ?string}
     */
    private function getReviewStatus(Enumerable $reviewAssignments): array
    {
        /** @var SubmissionReviewData $resource */
        $resource = $this->resource;

        $roundsWithAssignments = $reviewAssignments
            ->reject(
                fn (ReviewAssignment $reviewAssignment) =>
                    in_array($reviewAssignment->getReviewRoundId(), $resource->finalVersionReviewRoundIds)
            )
            ->groupBy(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewRoundId());

        foreach ($resource->pmurReviewRoundIds as $pmurReviewRoundId) {
            if (!$roundsWithAssignments->has($pmurReviewRoundId)) {
                $roundsWithAssignments->put($pmurReviewRoundId, collect());
            }
        }

        $peerReviewStatusData = $roundsWithAssignments
            ->map(
                fn (Enumerable $roundAssignments) =>
                    PeerReviewStatusData::fromReviewAssignments(
                        $roundAssignments,
                        $resource->context->getNumReviewsPerSubmission()
                    )
            );
        $reviewStatus = PeerReviewStatusData::fromPeerReviewStatusData($peerReviewStatusData);

        if ($resource->finalVersionDatePublished !== null) {
            $latestConfirmedReviewDate = $roundsWithAssignments
                ->flatten(1)
                ->filter(fn (ReviewAssignment $reviewAssignment) => PeerReviewStatusData::isCompleteAndConfirmed($reviewAssignment))
                ->map(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getDateCompleted())
                ->sort()
                ->last();

            $reviewStatus = new PeerReviewStatusData(
                PublicReviewStatus::Complete,
                $reviewStatus->dateStarted,
                $reviewStatus->dateInProgress,
                $latestConfirmedReviewDate ?? $resource->finalVersionDatePublished
            );
        }

        return $reviewStatus->toArray();
    }
}
