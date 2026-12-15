<?php

/**
 * @file api/v1/bodyText/formRequests/BodyTextRequest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BodyTextRequest
 *
 * @brief Validate the content language for body text and galley requests.
 */

namespace PKP\API\v1\bodyText\formRequests;

use APP\core\Application;
use APP\facades\Repo;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use PKP\bodyText\BodyText;

class BodyTextRequest extends FormRequest
{
    protected bool $requiresContentLocale = false;

    public function rules(): array
    {
        return [
            'contentLocale' => [
                'bail',
                ...($this->requiresContentLocale ? [] : ['sometimes']),
                'required',
                'string',
                'max:28',
                function (string $attribute, string $locale, Closure $fail) {
                    $context = Application::get()->getRequest()->getContext();
                    if (in_array($locale, $context->getSupportedSubmissionLocales(), true)) {
                        return;
                    }

                    // Always allow publication locale, even it was removed from the context's supported locales.
                    $publication = Repo::publication()->get((int) $this->route('publicationId'));
                    if ($publication->getData('locale') === $locale) {
                        return;
                    }

                    /*
                     * If locale isn't supported, check if the body text file has content for that locale.
                     * This allows for legacy content to be retrieved even if the locale is no longer supported.
                     */
                    $bodyText = new BodyText(['publication' => $publication]);
                    if (!$bodyText->hasTranslation($locale)) {
                        $fail(__('api.400.invalidValue', ['param' => $attribute]));
                    }
                },
            ],
        ];
    }
}
