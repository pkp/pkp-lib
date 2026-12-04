<?php

/**
 * @file classes/peerReview/enums/PeerReviewStatus.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @enum PeerReviewStatus
 *
 * @brief Public-facing open peer review status.
 */

namespace PKP\peerReview\enums;

enum PeerReviewStatus: string
{
    /** No review assignments are present, or no present review assignments have been accepted yet */
    case NotStarted = 'notStarted';
    /** At least one review assignment has been accepted */
    case InProgress = 'inProgress';
    /**
     * Every accepted review assignment in the round that was not declined or cancelled has been completed
     * and confirmed by an editor, or at least the configured minimum number of reviews has been completed
     * and confirmed by an editor.
     *
     * A published VoR can also mark a submission's status complete (see `VersionRules`).
     */
    case Complete = 'complete';
}
