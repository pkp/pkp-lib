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
use PKP\facades\Locale;

/** @mixin BodyText */
class BodyTextResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $fileMetadata = $this->submissionFile
            ? Repo::submissionFile()->getSchemaMap($this->submission, [])->map($this->submissionFile)
            : [];
        $hasContent = (bool) $this->bodyTextContent;
        $contextId = $this->submission->getData('contextId');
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
            // Translate the bibliography heading into the language of the selected body text.
            'bibliographyHeading' => __('submission.citations', locale: $this->contentLocale ?? $this->primaryLocale),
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
}
