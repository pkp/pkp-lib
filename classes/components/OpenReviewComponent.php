<?php

/**
 * @file components/OpenReviewComponent.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OpenReviewComponent
 *
 * @ingroup classes_components
 *
 * @brief A class to prepare configurations for PkpOpenReview UI component.
 */

namespace PKP\components;

use APP\submission\Submission;
use PKP\context\Context;
use PKP\peerReview\PeerReviewResourceBuilder;
use PKP\submission\reviewer\recommendation\enums\ReviewerRecommendationType;

class OpenReviewComponent
{
    private array $submissionPeerReviews;
    private array $submissionPeerReviewSummary;

    public function __construct(Submission $submission, Context $context)
    {
        $this->submissionPeerReviews = PeerReviewResourceBuilder::fromSubmission($submission, $context)
            ->make()
            ->resolve();
        $this->submissionPeerReviewSummary = PeerReviewResourceBuilder::fromSubmission($submission, $context)
            ->makeSummary()
            ->resolve();
    }

    /**
     * Get the locale keys to expose for the PkpOpenReviews component.
     */
    public function getLocaleKeys(): array
    {
        return [
            'openReview.sortBy',
            'openReview.sortByReviewerName',
            'openReview.reviewCount',
            'openReview.fullReview',
            'openReview.noCommentsAvailable',
            'reviewer.submission.competingInterests',
            'reviewer.submission.competingInterests.declaredNone',
            'openReview.citeReviewReport',
            'openReview.readReview',
            'openReview.hideReview',
            'openReview.readResponse',
            'openReview.hideResponse',
            'openReview.sortByReviewRound',
            'openReview.citeDoi',
            'common.pagination.previous',
            'common.pagination.next',
            'submission.reviewRound.authorResponse',
            'common.inProgress',
            'submission.submit.contributorType.anonymous',
            'manager.userComment.comments',
            // PkpOpenReview Summary component locale keys
            'openReview.title',
            'openReview.status',
            'openReview.statusInProgress',
            'openReview.statusCompleted',
            'openReview.roundStatusCompleted',
            'openReview.roundStatusInProgress',
            'openReview.roundNumber',
            'openReview.reviewDate',
            'openReview.dataNotAvailable',
            'openReview.inProgressTitle',
            'openReview.inProgressDescription',
            'openReview.noReportsCompleted',
            'openReview.noReportsDescription',
            'openReview.recommendationItem',
            'openReview.reviewersContributed',
            'openReview.howDecisionsSummarized',
            'openReview.howDecisionsSummarizedDescription',
            'openReview.versionsPublished',
            'openReview.currentVersion',
            'openReview.reviewModel',
            'openReview.seeFullRecord',
            'openReview.recommendationItemSeparator',
            'openReview.authorAffiliationSeparator',
            'common.inParenthesis',
            'common.commaListSeparator',
        ];
    }

    /**
     * Get the configuration for the PkpOpenReview component.
     */
    public function getConfig(): array
    {
        return [
            'submissionPeerReviews' => $this->submissionPeerReviews,
            'submissionPeerReviewSummary' => $this->submissionPeerReviewSummary,
        ];
    }

    /**
     * Get the constants for reviewer recommendation types.
     */
    public function getConstants(): array
    {
        return [
            'reviewerRecommendationType' => [
                'APPROVED' => ReviewerRecommendationType::APPROVED->value,
                'NOT_APPROVED' => ReviewerRecommendationType::NOT_APPROVED->value,
                'REVISIONS_REQUESTED' => ReviewerRecommendationType::REVISIONS_REQUESTED->value,
                'WITH_COMMENTS' => ReviewerRecommendationType::WITH_COMMENTS->value,
            ],
        ];
    }

    /**
     * Get SVG icons used by the PkpOpenReview component.
     */
    public function getSvgIcons(): array
    {
        return [
            'ReviewApproved',
            'ReviewNotApproved',
            'ReviewRevisionsRequested',
            'ReviewComments',
            'ReviewAuthorResponse',
        ];
    }
}
