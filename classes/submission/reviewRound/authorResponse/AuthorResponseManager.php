<?php

/**
 * @file classes/submission/reviewRound/authorResponse/AuthorResponseManager.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuthorResponseManager
 *
 * @brief class with methods to manage author responses to review rounds
 */

namespace PKP\submission\reviewRound\authorResponse;

use APP\core\Request;
use APP\facades\Repo;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\decision\types\traits\NotifyAuthors;
use PKP\mail\EmailData;
use PKP\mail\Mailable;
use PKP\mail\mailables\RequestReviewRoundAuthorResponse;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewRound\ReviewRound;
use PKP\user\User;

class AuthorResponseManager
{
    use NotifyAuthors;

    private ReviewRound $reviewRound;
    private Submission $submission;
    private Context $context;
    private array $locales;
    private Request $request;

    public function __construct(ReviewRound $reviewRound, Submission $submission, Context $context, Request $request)
    {
        $this->reviewRound = $reviewRound;
        $this->submission = $submission;
        $this->context = $context;
        $this->locales = $context->getSupportedLocales();
        $this->request = $request;
    }

    /** @inheritDoc */
    public function getStageId(): int
    {
        return $this->reviewRound->getStageId();
    }

    /** @inheritDoc */
    public function getAssignedAuthorIds(Submission $submission): array
    {
        return StageAssignment::withSubmissionIds([$submission->getId()])
            ->withRoleIds([Role::ROLE_ID_AUTHOR])
            ->withStageIds([$this->getStageId()])
            ->get()
            ->pluck('user_id')
            ->all();
    }

    /**
     * Get the assigned authors on the submission, keyed by user ID. Authors whose accounts are disabled will not be included.
     *
     * @return array<int,User>
     */
    public function getAssignedAuthors(): array
    {
        $authors = [];

        foreach (array_unique($this->getAssignedAuthorIds($this->submission)) as $userId) {
            $user = Repo::user()->get((int) $userId);

            // Disabled accounts come back as null. Skip them.
            if ($user) {
                $authors[$user->getId()] = $user;
            }
        }

        return $authors;
    }

    /**
     * Get the mailable to use.
     */
    public function getMailable(): Mailable
    {
        return new RequestReviewRoundAuthorResponse(
            $this->context,
            $this->submission,
            $this->getConfirmedReviewAssignments(),
            $this->reviewRound
        );
    }

    /**
     * Get accepted, completed, and editor-confirmed review assignments to quote in the email.
     * Uses the same set and rule as RequestAuthorResponse::passedValidation(),
     * so the email quotes exactly the reviews that allowed the request.
     */
    private function getConfirmedReviewAssignments(): array
    {
        // Should not use filterByCompleted() on the review assignment collector
        // as it excludes published items, which is not intended for a post-publication review process.
        return Repo::reviewAssignment()->getCollector()
            ->filterByReviewRoundIds([$this->reviewRound->getId()])
            ->filterBySubmissionIds([$this->submission->getId()])
            ->filterByStageId($this->reviewRound->getStageId())
            ->filterByIsAccepted(true)
            ->filterByIsConfirmedByEditor(true)
            ->getMany()
            ->filter(fn (ReviewAssignment $reviewAssignment) => $reviewAssignment->isCompleteAndConfirmed())
            ->toArray();
    }


    /**
     * Send author request email.
     */
    public function sendAuthorRequest(EmailData $emailData, User $sender): void
    {
        $mailable = $this->getMailable();
        $this->sendAuthorEmail($mailable, $emailData, $sender, $this->submission, $this->context);
    }

    /**
     * Populate mailable with email data.
     */
    protected function addEmailDataToMailable(Mailable $mailable, User $user, EmailData $email): Mailable
    {
        $mailable
            ->sender($user)
            ->bcc($email->bcc)
            ->cc($email->cc)
            ->subject($email->subject)
            ->body($email->body);

        if (!empty($email->attachments)) {
            foreach ($email->attachments as $attachment) {
                if (isset($attachment[Mailable::ATTACHMENT_TEMPORARY_FILE])) {
                    $mailable->attachTemporaryFile(
                        $attachment[Mailable::ATTACHMENT_TEMPORARY_FILE],
                        $attachment['name'],
                        $user->getId()
                    );
                } elseif (isset($attachment[Mailable::ATTACHMENT_SUBMISSION_FILE])) {
                    $mailable->attachSubmissionFile(
                        $attachment[Mailable::ATTACHMENT_SUBMISSION_FILE],
                        $attachment['name']
                    );
                } elseif (isset($attachment[Mailable::ATTACHMENT_LIBRARY_FILE])) {
                    $mailable->attachLibraryFile(
                        $attachment[Mailable::ATTACHMENT_LIBRARY_FILE],
                        $attachment['name']
                    );
                }
            }
        }

        return $mailable;
    }
}
