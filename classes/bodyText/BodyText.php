<?php

/**
 * @file classes/bodyText/BodyText.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BodyText
 *
 * @brief Represents a publication's body text stored in a submission file. Doesn't have own database table
 */

namespace PKP\bodyText;

use APP\facades\Repo;
use APP\publication\Publication;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use PKP\submissionFile\exceptions\UnableToCreateFileContentException;
use PKP\submissionFile\SubmissionFile;
use stdClass;
use UnexpectedValueException;

/**
 * @property Publication $publication
 * @property-read string $primaryLocale
 * @property string|null $bodyTextContent Raw file contents; null if the read failed.
 * @property-read stdClass $localizedContent All translations and shared metadata.
 * @property-read list<string> $locales Locales with a saved document.
 * @property-read string $editorContent JSON for the selected translation and shared metadata.
 * @property-read SubmissionFile|null $submissionFile
 * @property-read string|null $loadingContentError
 * @property-read array{content: ?string, error: ?string} $fileRead
 */
class BodyText extends Model
{
    public const DEFAULT_CITATION_STYLE = 'ieee';
    public const DEFAULT_CITATION_STYLE_LABEL = 'IEEE';

    /** Plugin style IDs whose bundled editor CSL files use a different name. */
    public const CITATION_STYLE_ID_MAP = [
        'vancouver' => 'nlm-citation-sequence',
    ];

    public ?string $contentLocale = null;

    protected $fillable = [
        'publication',
        'submissionFile'
    ];

    protected $hidden = [
        'publication',
        'submissionFile'
    ];

    protected function primaryLocale(): Attribute
    {
        return Attribute::get(fn (): string => $this->publication->getData('locale'));
    }

    protected function submissionFile(): Attribute
    {
        return Attribute::get(function (?SubmissionFile $file): ?SubmissionFile {
            if ($file !== null) {
                return $file;
            }
            $publicationId = $this->publication->getId();
            return $publicationId === null ? null : Repo::bodyText()->getSubmissionFiles([$publicationId])->first();
        })->shouldCache();
    }

    protected function fileRead(): Attribute
    {
        return Attribute::get(function (): array {
            $file = $this->submissionFile;
            if ($file === null) {
                return ['content' => '{"doc":{}}', 'error' => null];
            }

            try {
                return ['content' => Repo::submissionFile()->getSubmissionFileContent($file), 'error' => null];
            } catch (UnableToCreateFileContentException $e) {
                return ['content' => null, 'error' => $e->getMessage()];
            }
        })->shouldCache();
    }

    protected function loadingContentError(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->fileRead['error']);
    }

    protected function bodyTextContent(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes): ?string => array_key_exists('bodyTextContent', $attributes)
            ? $value
            : $this->fileRead['content']);
    }

    protected function localizedContent(): Attribute
    {
        return Attribute::make(
            get: function (): stdClass {
                $stored = json_decode($this->bodyTextContent ?? '', flags: JSON_THROW_ON_ERROR);
                // Older files store a single document, either bare or wrapped with metadata.
                if (($stored->type ?? null) === 'doc') {
                    $stored = (object) ['doc' => $stored];
                }
                if (($stored->doc->type ?? null) === 'doc') {
                    $stored->doc = (object) [$this->primaryLocale => $stored->doc];
                }
                if (!(($stored->doc ?? null) instanceof stdClass)) {
                    throw new UnexpectedValueException('Invalid body text document');
                }
                return $stored;
            },
        )->withoutObjectCaching();
    }

    protected function locales(): Attribute
    {
        return Attribute::get(fn (): array => array_keys((array) $this->localizedContent->doc));
    }

    protected function editorContent(): Attribute
    {
        return Attribute::get(function (): string {
            $locale = $this->contentLocale ?? $this->primaryLocale;
            $payload = $this->localizedContent;
            $payload->doc = $payload->doc->{$locale} ?? (object) ['type' => 'doc', 'content' => []];
            return json_encode($payload, JSON_THROW_ON_ERROR);
        });
    }

    public function hasTranslation(string $locale): bool
    {
        return isset($this->localizedContent->doc->{$locale});
    }

    public function replaceTranslation(string $locale, stdClass $document, ?string $citationStyle = null): void
    {
        $stored = $this->localizedContent;
        $stored->doc->{$locale} = $document;
        if ($citationStyle !== null) {
            $stored->citationStyle = $citationStyle;
        }
        $this->bodyTextContent = json_encode($stored, JSON_THROW_ON_ERROR);
    }

    protected function newBaseQueryBuilder()
    {
        throw new LogicException('Body text is stored in a submission file, not a database table.');
    }
}
