<?php

/**
 * @file classes/peerReview/OpenPeerReview.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OpenPeerReview
 *
 * @brief Entry point for the public peer review record and summary of one or more submissions.
 *
 * The data is loaded once, on first use, and shared by every method.
 * NB: All instances of `SubmissionPeerReviewResource` and `SubmissionPeerReviewSummaryResource`
 * should be created through this class.
 *
 * Usage:
 *   $peerReview = OpenPeerReview::forSubmission($submission, $context);
 *   $record = $peerReview->record()->resolve();
 *   $summary = $peerReview->summary()->resolve();
 *
 * See `OpenPeerReviewVersionRules` for how publication versions affect review status.
 */

namespace PKP\peerReview;

use APP\submission\Submission;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use PKP\API\v1\peerReviews\resources\SubmissionPeerReviewResource;
use PKP\API\v1\peerReviews\resources\SubmissionPeerReviewSummaryResource;
use PKP\context\Context;

final class OpenPeerReview
{
    /** @var Collection<int, Submission> $submissions */
    private readonly Collection $submissions;

    /** @var Collection<int, OpenReviewSubmissionData>|null Loaded on first use */
    private ?Collection $reviewData = null;

    private function __construct(Enumerable $submissions, private readonly Context $context)
    {
        $this->submissions = $submissions->collect();
    }

    /**
     * NB: All submissions are assumed to belong to the given context.
     *
     * @param Enumerable<int, Submission> $submissions
     */
    public static function forSubmissions(Enumerable $submissions, Context $context): self
    {
        return new self($submissions, $context);
    }

    public static function forSubmission(Submission $submission, Context $context): self
    {
        return new self(collect([$submission]), $context);
    }

    /**
     * The loaded review data, for consumers that need more than the API resources expose.
     *
     * @return Collection<int, OpenReviewSubmissionData> keyed by submission ID
     */
    public function reviewData(): Collection
    {
        return $this->reviewData ??= PeerReviewLoader::load($this->submissions, $this->context);
    }

    /**
     * The peer review record of each submission. Call preserveKeys() before resolve() to key the result by submission ID.
     */
    public function records(): AnonymousResourceCollection
    {
        return SubmissionPeerReviewResource::collection($this->reviewData());
    }

    /**
     * The peer review summary of each submission. Call preserveKeys() before resolve() to key the result by submission ID.
     */
    public function summaries(): AnonymousResourceCollection
    {
        return SubmissionPeerReviewSummaryResource::collection($this->reviewData());
    }

    /**
     * The peer review record of a singular submission.
     */
    public function record(): SubmissionPeerReviewResource
    {
        return new SubmissionPeerReviewResource($this->singleReviewData());
    }

    /**
     * The peer review summary of a singular submission.
     */
    public function summary(): SubmissionPeerReviewSummaryResource
    {
        return new SubmissionPeerReviewSummaryResource($this->singleReviewData());
    }

    private function singleReviewData(): OpenReviewSubmissionData
    {
        if ($this->submissions->count() !== 1) {
            throw new \LogicException(
                "OpenPeerReview::singleReviewData() needs exactly one submission, got {$this->submissions->count()}; use records() or summaries() instead."
            );
        }
        return $this->reviewData()->first();
    }
}
