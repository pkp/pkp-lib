<?php

/**
 * @file api/v1/submissions/AnonymizeData.php
 *
 * Copyright (c) 2014-2024 Simon Fraser University
 * Copyright (c) 2000-2024 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AnonymizeData
 *
 * @ingroup api_v1_submission
 *
 * @brief Trait for anonymizing sensitive submission data.
 *
 */

namespace PKP\API\v1\submissions;

use APP\facades\Repo;
use APP\submission\Submission;
use Illuminate\Support\LazyCollection;
use PKP\core\PKPRequest;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\userGroup\UserGroup;

trait AnonymizeData
{
    abstract public function getRequest(): PKPRequest;

    /**
     * Checks if sensitive review assignment data should be anonymized for authors and reviewers
     *
     * @param LazyCollection<Submission>|Submission $submissions the list of submissions with IDs as keys or a single submission
     * @param ?LazyCollection<ReviewAssignment> $reviewAssignments
     *
     * @return int[] List of review IDs to anonymize
     */
    public function reviewsToAnonymize(LazyCollection|Submission $submissions, ?LazyCollection $reviewAssignments = null): array
    {
        $currentUser = $this->getRequest()->getUser();
        $submissionIds = is_a($submissions, Submission::class) ? [$submissions->getId()] : $submissions->keys()->toArray();
        $reviewAssignments = $reviewAssignments ?? Repo::reviewAssignment()->getCollector()->filterBySubmissionIds($submissionIds)->getMany();

        $currentUserReviewAssignment = Repo::reviewAssignment()->getCollector()
            ->filterBySubmissionIds($submissionIds)
            ->filterByReviewerIds([$currentUser->getId()])
            ->getMany();

        $currentUserUserGroupIds = StageAssignment::withSubmissionIds($submissionIds)
            ->withUserId($currentUser->getId())
            ->pluck('user_group_id')
            ->toArray();

        $currentUserGroups = UserGroup::withUserGroupIds($currentUserUserGroupIds)->get();


        $isAuthor = $currentUserGroups->contains(
            fn (UserGroup $userGroup) =>
            $userGroup->roleId == Role::ROLE_ID_AUTHOR
        );

        if ($currentUserReviewAssignment->isNotEmpty() || $isAuthor) {
            $editorialSubmissionIds = $this->getSubmissionIdsWithEditorialAccess($submissionIds);
            $reviewsToAnonymize = $reviewAssignments->map(function (ReviewAssignment $reviewAssignment, int $reviewId) use ($currentUserReviewAssignment, $editorialSubmissionIds) {
                if ($currentUserReviewAssignment->isNotEmpty() && $currentUserReviewAssignment->has($reviewId)) {
                    return false;
                }
                if (in_array((int) $reviewAssignment->getSubmissionId(), $editorialSubmissionIds, true)) {
                    return false;
                }
                $reviewIsOpenAndConsidered = $reviewAssignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN && $reviewAssignment->isConfirmedByEditor();
                return !$reviewIsOpenAndConsidered;
            })->filter()->keys()->toArray();
        }

        return $reviewsToAnonymize ?? [];
    }

    /**
     * Checks if sensitive author data should be anonymized for reviewers
     *
     * @param LazyCollection<Submission>|Submission $submissions the list of submissions with IDs as keys or a single submission
     * @param ?LazyCollection<ReviewAssignment> $reviewAssignments
     *
     * @return int[] List of submission that should exclude author data
     */
    public function submissionsToAnonymizeByAuthor(LazyCollection|Submission $submissions, ?LazyCollection $reviewAssignments = null): array
    {
        $currentUser = $this->getRequest()->getUser();
        $submissionIds = is_a($submissions, Submission::class) ? [$submissions->getId()] : $submissions->keys()->toArray();
        $reviewAssignments = $reviewAssignments ?? Repo::reviewAssignment()->getCollector()->filterBySubmissionIds($submissionIds)->getMany();

        $editorialSubmissionIds = $this->getSubmissionIdsWithEditorialAccess($submissionIds);
        $submissionsToAnonymizeByAuthor = $reviewAssignments->filter(function (ReviewAssignment $reviewAssignment) use ($currentUser, $editorialSubmissionIds) {
            if ($reviewAssignment->getReviewerId() !== $currentUser->getId()) {
                return false;
            }

            // Users with editorial access to the submission are not anonymized
            if (in_array((int) $reviewAssignment->getSubmissionId(), $editorialSubmissionIds, true)) {
                return false;
            }

            // If the current user is a reviewer, we do not need to anonymize authors if the review type allows it.
            return !in_array(
                $reviewAssignment->getReviewMethod(),
                [
                    ReviewAssignment::SUBMISSION_REVIEW_METHOD_ANONYMOUS,
                    ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN
                ]
            );
        })
            ->map(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->getSubmissionId())
            ->values()
            ->toArray();

        return $submissionsToAnonymizeByAuthor ?? [];
    }

    /**
     * Get the IDs of the given submissions in which the current user has editorial access,
     * either by an editorial stage assignment (manager or sub-editor) or by the manager role
     * in the context. These users must not get anonymized data, even if they were also
     * assigned as a reviewer of the submission.
     *
     * @param int[] $submissionIds
     *
     * @return int[]
     */
    protected function getSubmissionIdsWithEditorialAccess(array $submissionIds): array
    {
        $request = $this->getRequest();
        $currentUser = $request->getUser();
        if (!$currentUser || empty($submissionIds)) {
            return [];
        }

        $context = $request->getContext();
        if ($context && $currentUser->hasRole([Role::ROLE_ID_MANAGER], $context->getId())) {
            return array_map('intval', $submissionIds);
        }

        return StageAssignment::withSubmissionIds($submissionIds)
            ->withUserId($currentUser->getId())
            ->withRoleIds([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR])
            ->pluck('stage_assignments.submission_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();
    }
}
