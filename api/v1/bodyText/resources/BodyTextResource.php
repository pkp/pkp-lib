<?php

/**
 * @file api/v1/bodyText/resources/BodyTextResource.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BodyTextResource
 *
 * @brief Maps one translation of a publication's body text for the editor.
 */

namespace PKP\API\v1\bodyText\resources;

use APP\core\Application;
use APP\facades\Repo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use PKP\bodyText\BodyText;
use PKP\core\traits\ResourceWithData;
use PKP\facades\Locale;

/** @mixin BodyText */
class BodyTextResource extends JsonResource
{
    use ResourceWithData;

    public function toArray(Request $request): array
    {
        [$submission] = $this->getData('submission');
        $fileMetadata = $this->submissionFile
            ? Repo::submissionFile()->getSchemaMap($submission, [])->map($this->submissionFile)
            : [];
        $hasContent = (bool) $this->bodyTextContent;
        $contextId = $submission->getData('contextId');
        $availableStyles = Repo::bodyText()->getCitationStyles($contextId);

        $savedStyleLabel = null;
        if ($hasContent) {
            $savedStyleId = $this->localizedContent->citationStyle ?? null;
            $availableStyleIds = array_column($availableStyles, 'id');
            if (is_string($savedStyleId) && !in_array($savedStyleId, $availableStyleIds, true)) {
                $savedStyleLabel = Repo::bodyText()->getSavedCitationStyleLabel($savedStyleId, $contextId);
            }
        }

        return [
            ...$fileMetadata,
            'citationStyles' => $availableStyles,
            'savedCitationStyleLabel' => $this->whenNotNull($savedStyleLabel),
            'contentLocales' => $this->when($hasContent, fn () => $this->contentLocaleNames()),
            'bodyTextContent' => $this->when($hasContent, fn () => $this->editorContent),
            'loadingContentError' => $this->when((bool) $this->loadingContentError, $this->loadingContentError),
        ];
    }

    /**
     * Include the primary locale and locales saved in the document even if the journal no longer supports them.
     *
     * @return array<string, string> Editor labels keyed by locale code.
     */
    protected function contentLocaleNames(): array
    {
        $names = Application::get()->getRequest()->getContext()->getSupportedSubmissionLocaleNames();
        $locales = [$this->primaryLocale, ...$this->locales];
        $names += Locale::getSubmissionLocaleDisplayNames($locales);

        foreach ($locales as $locale) {
            $names[$locale] ??= $locale;
        }
        return $names;
    }

    /**
     * Require the submission so the schema mapper can retrieve the body text file's metadata.
     */
    protected static function requiredKeys(): array
    {
        return ['submission'];
    }
}
