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
 * @brief Resource that maps a submission via its `OpenReviewSubmissionData` to a summary of its peer reviews
 */

namespace PKP\API\v1\peerReviews\resources;

use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Enumerable;
use PKP\peerReview\OpenReviewSubmissionData;
use PKP\submission\reviewAssignment\ReviewAssignment;

class SubmissionPeerReviewSummaryResource extends JsonResource
{
    use ReviewerRecommendationSummary;

    public function toArray(Request $request)
    {
        /** @var OpenReviewSubmissionData $resource */
        $resource = $this->resource;

        return [
            'submissionId' => $resource->submission->getId(),
            'reviewerRecommendations' => $this->getReviewerRecommendationsSummary($resource->reviewAssignments, $resource->recommendationTypes),
            'submissionPublishedVersionsCount' => count($resource->submission->getPublishedPublications()),
            'reviewerCount' => $this->getReviewerCount($resource->reviewAssignments),
            'submissionCurrentVersion' => $this->getSubmissionLatestPublishedPublication($resource->submission),
            'reviewStatus' => $resource->reviewStatus()->toArray(),
        ];
    }

    /**
     * Get count of reviewers who have completed, editor-confirmed reviews.
     *
     * @param Enumerable<int, ReviewAssignment> $reviewAssignments
     */
    private function getReviewerCount(Enumerable $reviewAssignments): int
    {
        $reviewerIds = $reviewAssignments
            ->filter(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->isCompleteAndConfirmed())
            ->map(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getReviewerId())
            ->all();

        return count(array_unique($reviewerIds));
    }

    /**
     * Get info for the latest published publication for a submission.
     *
     * @return array{'versionString': string, 'datePublished': string}|null
     * - versionString: The version string of the latest published publication.
     * - datePublished: The publication date as a string.
     */
    private function getSubmissionLatestPublishedPublication(Submission $submission): ?array
    {
        /** @var Publication $latestVersion */
        $latestVersion = collect(array_reverse($submission->getPublishedPublications()))->first();

        return $latestVersion ? [
            'versionString' => $latestVersion->getData('versionString'),
            'datePublished' => $latestVersion->getData('datePublished'),
        ] : null;
    }
}
