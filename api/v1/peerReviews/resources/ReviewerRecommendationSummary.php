<?php

/**
 * @file api/v1/peerReviews/resources/ReviewerRecommendationSummary.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING
 *
 * @class ReviewerRecommendationSummary
 *
 * @ingroup api_v1_peerReviews
 *
 * @brief Trait for calculating reviewer recommendations, shared by the peer review record and summary resources.
 */

namespace PKP\API\v1\peerReviews\resources;

use APP\facades\Repo;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewer\recommendation\ReviewerRecommendation;

trait ReviewerRecommendationSummary
{
    /**
     * Aggregates reviewer recommendations into summary counts.
     *  - If a reviewer participates in multiple rounds, only their latest completed/editor-confirmed review counts
     *  - Only reviews that are completed and confirmed by the editor are counted
     *
     * @param Enumerable $reviewAssignments The Review Assignments to create summary from.
     * @param Collection<int, ReviewerRecommendation> $recommendationTypes keyed by reviewerRecommendationId
     */
    private function getReviewerRecommendationsSummary(Enumerable $reviewAssignments, Collection $recommendationTypes): array
    {
        $reviewAssignmentsGroupedByRoundId = $reviewAssignments
            ->groupBy(fn (ReviewAssignment $ra) => $ra->getReviewRoundId())
            ->map(
                fn ($assignments) => $assignments->filter(fn (ReviewAssignment $ra) => $ra->isCompleteAndConfirmed())
            )
            ->sortKeys();

        return $this->getSummaryCountForReviewerRecommendation($reviewAssignmentsGroupedByRoundId, $recommendationTypes);
    }

    /**
     * Get the summary count for reviews.
     */
    private function getSummaryCountForReviewerRecommendation(Enumerable $reviewAssignmentsGroupedByRoundId, Collection $recommendationTypes): array
    {
        $responses = collect();

        foreach ($reviewAssignmentsGroupedByRoundId as $reviews) {
            /** @var ReviewAssignment $review */
            foreach ($reviews as $review) {
                // For each review in each round, record the reviewer's decision, overriding any decision from previous rounds, keeping their latest recommendation
                $responses->put(
                    $review->getReviewerId(),
                    $recommendationTypes->get($review->getReviewerRecommendationId())?->type,
                );
            }
        }

        return $this->buildSummaryCount($responses->countBy(), $recommendationTypes);
    }

    /**
     * Tally review recommendations for each Recommendation type
     */
    private function buildSummaryCount(Enumerable $reviewerResponseCount, $recommendationTypes): array
    {
        $summary = [];
        // Custom recommendation types may have no machine-readable type so this ignores them.
        // It shouldn't happen in practice but may otherwise skew data.
        $recommendationTypes = $recommendationTypes->whereNotNull('type')->groupBy('type');
        $recommendationTypeLabels = Repo::reviewerRecommendation()->getRecommendationTypeLabels();

        foreach ($recommendationTypes as $typeId => $recommendation) {
            $summary[] = [
                'recommendationTypeId' => $typeId,
                'recommendationTypeLabel' => $recommendationTypeLabels[$typeId],
                'count' => $reviewerResponseCount->get($typeId, 0),
            ];
        }
        return $summary;
    }
}
