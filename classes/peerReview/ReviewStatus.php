<?php

/**
 * @file classes/peerReview/ReviewStatus.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewStatus
 *
 * @brief Public peer review status and its related dates, for a review round or a whole submission.
 */

namespace PKP\peerReview;

use Illuminate\Support\Enumerable;
use PKP\context\Context;
use PKP\peerReview\enums\PeerReviewStatus;
use PKP\submission\reviewAssignment\ReviewAssignment;

readonly class ReviewStatus
{
    /** @var PeerReviewStatus Overall review state */
    public PeerReviewStatus $status;
    /** Oldest date a reviewer was assigned (helpful fallback when assignments present but not in progress) */
    public ?string $dateStarted;
    /** Oldest date a reviewer has accepted to complete a review (when in progress starts) */
    public ?string $dateInProgress;
    /**
     * Most recent completion date among the completed and editor-confirmed review assignments;
     * set only when the status is complete (see `PeerReviewStatus::Complete`), null otherwise.
     * The fallback date if no review was confirmed in some post-publication peer review cases (see `self::completedBy()`).
     */
    public ?string $dateCompleted;

    public function __construct(
        PeerReviewStatus   $status,
        ?string            $dateStarted = null,
        ?string            $dateInProgress = null,
        ?string            $dateCompleted = null,
    ) {
        $this->status = $status;
        $this->dateStarted = $dateStarted;
        $this->dateInProgress = $dateInProgress;
        $this->dateCompleted = $dateCompleted;
    }

    /**
     * Status of a single review round, from its review assignments
     *
     * @param Enumerable<int, ReviewAssignment> $reviewAssignments
     */
    public static function forRound(Enumerable $reviewAssignments, int $minimumRequiredReviews): self
    {
        // Review assignment should already be filtered for accepted only, but check just in case
        $eligibleAssignments = $reviewAssignments->filter(
            fn (ReviewAssignment $assignment) => !$assignment->getDeclined() && !$assignment->getCancelled()
        );

        // A review is only considered complete for public status purposes once an editor has confirmed it
        $confirmedCompleteAssignments = $eligibleAssignments->filter(
            fn (ReviewAssignment $assignment) => $assignment->isCompleteAndConfirmed()
        );

        $allEligibleAssignmentsAreComplete = $confirmedCompleteAssignments->count() === $eligibleAssignments->count();

        $passesMinimumReviewCheck = self::meetsConfiguredMinimumReviewCount($eligibleAssignments, $minimumRequiredReviews);

        return self::fromFlagsAndDates(
            isNotStarted: $eligibleAssignments->isEmpty(),
            // Complete when reviews are done or when complete count passes minimum configured check
            // since the minimum is an advisory and does not block progression.
            // see also: RequestAuthorResponse::passedValidation()
            isComplete: $allEligibleAssignmentsAreComplete || $passesMinimumReviewCheck,
            dateStarted: self::earliest($reviewAssignments->map(fn (ReviewAssignment $assignment) => $assignment->getDateAssigned())),
            dateInProgress: self::earliest($eligibleAssignments->map(fn (ReviewAssignment $assignment) => $assignment->getDateConfirmed())),
            completionDates: $confirmedCompleteAssignments->map(fn (ReviewAssignment $assignment) => $assignment->getDateCompleted()),
        );
    }

    /**
     * Status of a whole submission, combined from the status of each of its review rounds
     *
     * @param Enumerable<int, ReviewStatus> $roundStatuses
     */
    public static function combine(Enumerable $roundStatuses): self
    {
        return self::fromFlagsAndDates(
            isNotStarted: $roundStatuses->every(fn (ReviewStatus $roundStatus) => $roundStatus->status === PeerReviewStatus::NotStarted),
            isComplete: $roundStatuses->every(fn (ReviewStatus $roundStatus) => $roundStatus->dateCompleted !== null),
            dateStarted: self::earliest($roundStatuses->map(fn (ReviewStatus $roundStatus) => $roundStatus->dateStarted)),
            dateInProgress: self::earliest($roundStatuses->map(fn (ReviewStatus $roundStatus) => $roundStatus->dateInProgress)),
            completionDates: $roundStatuses->map(fn (ReviewStatus $roundStatus) => $roundStatus->dateCompleted),
        );
    }

    /**
     * Special case for published VoR's to supersede previous PMURs and mark them complete.
     *
     * A copy of this status marked complete, dated with the latest completed and
     * editor-confirmed review among the passed assignments, or the fallback date if there is none.
     *
     * NB: The caller decides when the override applies (see `VersionRules`).
     *
     * @param Enumerable<int, ReviewAssignment> $reviewAssignments
     */
    public function completedBy(?string $fallbackDate, Enumerable $reviewAssignments): self
    {
        $latestConfirmedReviewDate = $reviewAssignments
            ->filter(fn (ReviewAssignment $assignment) => $assignment->isCompleteAndConfirmed())
            ->map(fn (ReviewAssignment $assignment) => $assignment->getDateCompleted())
            ->sort()
            ->last();

        return new self(
            PeerReviewStatus::Complete,
            $this->dateStarted,
            $this->dateInProgress,
            $latestConfirmedReviewDate ?? $fallbackDate
        );
    }

    /**
     * Checks if a minimum review count is configured and enough of the passed review assignments are
     * completed and confirmed by an editor to meet it.
     *
     * NB: Returns false when no minimum is configured, e.g. $minimumRequiredCount === Context::REVIEWS_DEFAULT_COUNT (0)
     *
     * @param Enumerable<int, ReviewAssignment> $reviewAssignments
     */
    public static function meetsConfiguredMinimumReviewCount(Enumerable $reviewAssignments, int $minimumRequiredCount): bool
    {
        if ($minimumRequiredCount <= Context::REVIEWS_DEFAULT_COUNT) {
            return false;
        }

        return $reviewAssignments
            ->filter(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->isCompleteAndConfirmed())
            ->count() >= $minimumRequiredCount;
    }

    /**
     * @return array{status: string, dateStarted: ?string, dateInProgress: ?string, dateCompleted: ?string}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'dateStarted' => $this->dateStarted,
            'dateInProgress' => $this->dateInProgress,
            'dateCompleted' => $this->dateCompleted,
        ];
    }

    /**
     * Shared status rules for a round and for a whole submission
     *
     * @param Enumerable<int, ?string> $completionDates Only used when complete: the latest becomes dateCompleted
     */
    private static function fromFlagsAndDates(
        bool $isNotStarted,
        bool $isComplete,
        ?string $dateStarted,
        ?string $dateInProgress,
        Enumerable $completionDates,
    ): self {
        $dateCompleted = null;

        if ($isNotStarted) {
            $status = PeerReviewStatus::NotStarted;
        } elseif ($isComplete) {
            $status = PeerReviewStatus::Complete;
            $dateCompleted = $completionDates->sort()->last();
        } elseif ($dateInProgress !== null) {
            $status = PeerReviewStatus::InProgress;
        } else {
            $status = PeerReviewStatus::NotStarted;
        }

        return new self($status, $dateStarted, $dateInProgress, $dateCompleted);
    }

    /**
     * Earliest of the passed dates, ignoring empty values
     *
     * @param Enumerable<int, ?string> $dates
     */
    private static function earliest(Enumerable $dates): ?string
    {
        return $dates->filter()->sort()->first();
    }
}
