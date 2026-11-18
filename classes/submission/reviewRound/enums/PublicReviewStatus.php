<?php

/**
 * @file classes/submission/reviewRound/enums/PublicReviewStatus.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @enum PublicReviewStatus
 *
 * @ingroup submission_reviewRound
 *
 * @brief Public-facing open peer review status.
 */

namespace PKP\submission\reviewRound\enums;

enum PublicReviewStatus: string
{
    /** No review assignments are present, or no present review assignments have been accepted yet */
    case NotStarted = 'notStarted';
    /** At least one review assignment has been accepted */
    case InProgress = 'inProgress';
    /**
     * Every accepted review assignment in the round that was not declined or cancelled has been completed
     * and confirmed by an editor, or at least the configured minimum number of reviews has been completed
     * and confirmed by an editor.
     * For a submission with a published PMUR, a published VoR also marks the submission's status complete
     * (see `SubmissionPeerReviewSummaryResource::getReviewStatus()`).
     */
    case Complete = 'complete';
}
