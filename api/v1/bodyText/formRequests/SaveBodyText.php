<?php

/**
 * @file api/v1/bodyText/formRequests/SaveBodyText.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SaveBodyText
 *
 * @brief Validate one editor document and its optional shared citation style.
 */

namespace PKP\API\v1\bodyText\formRequests;

use APP\core\Application;
use APP\facades\Repo;
use Illuminate\Validation\Validator;

class SaveBodyText extends BodyTextRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'bodyText' => ['required', 'string']];
    }

    /**
     * @return array{bodyText: string, contentLocale: string, citationStyle?: string}
     * report errors after BodyText validation, including the document structure and citation style.
     * TODO - validate the SciFlow document structure and content according to ProseMirror schema.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->has('bodyText')) {
                return;
            }
            $input = json_decode($this->input('bodyText'));
            $doc = $input->doc ?? $input;
            if (($doc->type ?? null) !== 'doc' || (isset($doc->content) && !is_array($doc->content))) {
                $validator->errors()->add('bodyText', __('api.400.invalidValue', ['param' => 'bodyText']));
            }
            if (isset($input->citationStyle)) {
                $context = Application::get()->getRequest()->getContext();
                if (!in_array($input->citationStyle, Repo::bodyText()->getCitationStyleIds($context->getId()), true)) {
                    $validator->errors()->add('citationStyle', __('api.400.invalidValue', ['param' => 'citationStyle']));
                }
            }
        }];
    }
}
