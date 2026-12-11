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
 * @brief Validate one editor document and its optional shared citation style and bibliography order.
 */

namespace PKP\API\v1\bodyText\formRequests;

use APP\core\Application;
use APP\facades\Repo;
use Closure;

class SaveBodyText extends BodyTextRequest
{
    protected bool $requiresContentLocale = true;

    /**
     * Read the editor document from the raw JSON so spaces in text nodes and
     * empty objects like `"attrs": {}` survive the trip through validation.
     *
     * The validated data would then have the following shape
     * $data = [
     *   'contentLocale' => 'fr_CA',
     *   'citationStyle' => 'apa',
     *   'citationOrder' => ['42', '17'],
     *   'doc' => (object) [
     *     'type' => 'doc',
     *     'attrs' => (object) [],
     *     'content' => [],
     *   ],
     * ];
     */
    public function validationData(): array
    {
        $data = parent::validationData();
        $data['contentLocale'] = $this->query('contentLocale');
        $body = $this->isJson() ? json_decode($this->getContent()) : null;
        $data['doc'] = $body->doc ?? null;
        return $data;
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            // TODO - validate the SciFlow document structure and content according to ProseMirror schema
            'doc' => [
                'bail',
                'required',
                function (string $attribute, mixed $doc, Closure $fail) {
                    if (($doc->type ?? null) !== 'doc' || (property_exists($doc, 'content') && !is_array($doc->content))) {
                        $fail(__('api.400.invalidValue', ['param' => $attribute]));
                    }
                },
            ],
            'citationOrder' => ['sometimes', 'list'],
            'citationOrder.*' => ['bail', 'required', 'integer', 'min:1', 'distinct'],
            'citationStyle' => [
                'bail',
                'sometimes',
                'required',
                'string',
                function (string $attribute, string $style, Closure $fail) {
                    $context = Application::get()->getRequest()->getContext();
                    if (!in_array($style, Repo::bodyText()->getCitationStyleIds($context->getId()), true)) {
                        $fail(__('api.400.invalidValue', ['param' => $attribute]));
                    }
                },
            ],
        ];
    }
}
