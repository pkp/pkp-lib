<?php

/**
 * @file api/v1/comments/formRequests/AddComment.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AddComment
 *
 * @brief Handle API requests validation for adding comments.
 */

namespace PKP\API\v1\comments\formRequests;

use APP\core\Application;
use APP\facades\Repo;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use PKP\core\PKPString;
use PKP\publication\PKPPublication;

class AddComment extends FormRequest
{
    /**
     * The validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'submissionId' => [
                'required',
                'integer',
                Rule::exists('submissions', 'submission_id')
                    ->where('context_id', Application::get()->getRequest()->getContext()->getId()),
            ],
            'commentText' => [
                'required',
                'string',
            ],
        ];
    }


    /**
     * Get the validation rules that apply after the initial validation.
     *
     * This method is used to perform additional checks that depend on the
     * results of the initial validation, such as checking if a publication
     * is the current version of a submission.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                // Only run this validation if all initial checks in `rules` passed
                if (!$validator->errors()->count()) {
                    $submissionId = (int) $this->input('submissionId');
                    $contextId = Application::get()->getRequest()->getContext()->getId();
                    $submission = Repo::submission()->get($submissionId, $contextId);
                    $publication = $submission?->getCurrentPublication();

                    // A comment can only be submitted to the latest published version of a submission
                    if ($publication?->getData('status') !== PKPPublication::STATUS_PUBLISHED) {
                        $validator->errors()->add('publicationId', __('api.userComments.400.cannotCommentOnUnpublishedSubmission'));
                    }
                }
            },
        ];
    }

    /**
     * Get the custom error messages for the validation rules.
     */
    public function messages(): array
    {
        return [
            'submissionId.required' => __('api.userComments.form.400.required.submissionId'),
            'submissionId.integer' => __('api.userComments.400.invalidSubmissionId', ['submissionId' => $this->input('submissionId')]),
            'submissionId.exists' => __('api.404.resourceNotFound'),
            'publicationId.required' => __('api.userComments.form.400.required.publicationId'),
            'publicationId.integer' => __('api.userComments.400.invalidPublicationId', ['publicationId' => $this->input('publicationId')]),
            'publicationId.exists' => __('api.404.resourceNotFound'),
            'commentText.required' => __('api.userComments.form.400.required.commentText'),
        ];
    }

    /** @inheritdoc  */
    public function validated($key = null, $default = null)
    {
        $request = $this->validator->validated();
        $request['commentText'] = PKPString::stripUnsafeHtml($this->input('commentText'));
        return $request;
    }
}
