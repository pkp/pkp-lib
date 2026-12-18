<?php

/**
 * @file controllers/grid/eventLog/SubmissionGenericFieldChangedEventLogFormatter.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionGenericFieldChangedEventLogFormatter
 *
 * @brief Renders the log data for generic submission field changes.
 */

namespace PKP\controllers\grid\eventLog;

use Illuminate\Validation\Rule;
use PKP\core\PKPString;
use PKP\core\traits\LocalizedData;
use PKP\facades\Locale;
use PKP\log\event\SubmissionGenericFieldChange;

class SubmissionGenericFieldChangedEventLogFormatter extends SubmissionGenericEventLogFormatter
{
    use LocalizedData;

    /**
     * The changes of the log entry.
     *
     * @var SubmissionGenericFieldChange[]
     */
    protected array $data = [];

    /**
     * The rules that will be applied when validating a generic field change log entry.
     * The stored data is an assoc array with a key, `SubmissionGenericFieldChange::CHANGES_KEY`, whose value is a list of
     * changes. Each change is the array form of a `SubmissionGenericFieldChange`, see `SubmissionGenericFieldChange::toArray()`.
     *
     * Rules:
     * - `SubmissionGenericFieldChange::CHANGES_KEY` must be an array of at least one entry. Meaning the log must represent
     *   a change in at least one field.
     * - Each entry in `SubmissionGenericFieldChange::CHANGES_KEY` must have a `label` or `labelKey` set to represent the
     *   field name.
     * - `type` in each entry on `SubmissionGenericFieldChange::CHANGES_KEY` is optional and can be one of
     *   `SubmissionGenericFieldChange::TYPE_*` constants.
     * - Each entry in `SubmissionGenericFieldChange::CHANGES_KEY` must have a `new` or `old` set.
     * - A `new` or `old` value of a 'text' type entry must be a string, an integer, a boolean, or an assoc array
     *   representing multilingual text, keyed by locale.
     */
    protected function rules(array $data): array
    {
        $key = SubmissionGenericFieldChange::CHANGES_KEY;

        $rules = [
            $key => ['required', 'array', 'min:1'],
            "{$key}.*" => ['array'],
            "{$key}.*.label" => ["required_without:{$key}.*.labelKey", 'nullable', 'string'],
            "{$key}.*.labelKey" => ["required_without:{$key}.*.label", 'nullable', 'string'],
            "{$key}.*.type" => ['sometimes', Rule::in(SubmissionGenericFieldChange::TYPES)],
            // each change must have a `new` or an `old` set
            "{$key}.*.old" => ["required_without:{$key}.*.new"],
            "{$key}.*.new" => ["required_without:{$key}.*.old"],
        ];

        $changes = is_array($data[$key] ?? null) ? $data[$key] : [];

        foreach ($changes as $i => $change) {
            $isList = is_array($change) && ($change['type'] ?? null) === SubmissionGenericFieldChange::TYPE_LIST;

            foreach (['old', 'new'] as $side) {
                $rules["{$key}.{$i}.{$side}"] = array_merge(
                    $rules["{$key}.*.{$side}"], // keeps required_without for `new` / `old`
                    ['nullable'],
                    $isList
                        ? ['array', 'list']
                        : [Rule::anyOf([['string'], ['integer'], ['boolean'], ['array']])]
                );

                $item = Rule::anyOf([['string'], ['integer'], ['boolean']]);
                $rules["{$key}.{$i}.{$side}.*"] = $isList ? [$item] : ['nullable', $item];
            }
        }

        return $rules;
    }

    /**
     * Map the stored changes to `SubmissionGenericFieldChange` objects, the class that defines the structure of a change.
     *
     * @param array $data The decoded data of the entry, after it has been validated against `rules()`. Each array item has the same shape as SubmissionGenericFieldChange::toArray().
     *
     * @return SubmissionGenericFieldChange[]
     */
    protected function mapToObjects(array $data): array
    {
        return array_map(
            fn (array $change) => SubmissionGenericFieldChange::fromArray($change),
            $data[SubmissionGenericFieldChange::CHANGES_KEY]
        );
    }

    /**
     * Converts the log entry data into HTML for display in a modal.
     */
    public function toHtml(): string
    {
        $html = '';
        $changes = $this->data;

        $hasPreviousFields = !empty(array_filter($changes, fn (SubmissionGenericFieldChange $change) => $change->old !== null));
        $hasUpdatedFields = !empty(array_filter($changes, fn (SubmissionGenericFieldChange $change) => $change->new !== null));

        $requiresSectionHeader = $hasPreviousFields && $hasUpdatedFields;

        foreach (['new' => 'submission.event.field.updated', 'old' => 'submission.event.field.previous'] as $section => $sectionLabel) {
            $body = '';

            foreach ($changes as $change) {
                $fieldValue = $change->{$section};

                if ($fieldValue === null) {
                    continue;
                }

                $labelHtml = '<h2 class="text-secondary">' . $this->label($change) . '</h2>';

                $body .= '<div class="mt-2">' . $labelHtml . $this->value($change->type, $fieldValue) . '</div>';
            }

            if ($body === '') {
                continue;
            }

            // An event might not be recording changes from one value to a new one, example: a new author response submission.
            // In such cases, don't display any top-level header text (Updated Value/Previous Value), only display the value that was submitted
            $sectionTitle = $requiresSectionHeader ? '<h1 class="text-4xl-bold">' . __($sectionLabel) . '</h1>' : '';

            $html .= '<div class="mt-4">' . $sectionTitle . '<div>' . $body . '</div></div>';
        }

        return '<form class="pkp_form"><div class="mt-6">' . $html . '</div></form>';
    }

    /**
     * Get the label for a changed field.
     */
    protected function label(SubmissionGenericFieldChange $change): string
    {
        return htmlspecialchars($change->label ?? __($change->labelKey));
    }

    /**
     * Format the data stored in a field.
     *
     * @param string $type The type of data. One of the SubmissionGenericFieldChange::TYPE_* constants.
     * @param mixed $value The value of the field. If the value is an array and the array is not a sequential list, then the value is assumed to be multilingual text.
     * @param ?string $locale The preferred locale to use.
     */
    protected function value(string $type, mixed $value, ?string $locale = null): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '-';
        }

        if (is_array($value) && !array_is_list($value)) {
            /**
             * Assoc arrays are treated as multilingual text. With more than one
             * language filled in, every language is shown under its name.
             */
            $filled = array_filter($value, fn ($v) => $v !== null && $v !== '');
            if (count($filled) > 1) {
                return implode('', array_map(
                    fn (string $localeKey, mixed $v) => '<div class="mt-1"><div class="text-secondary underline">' . htmlspecialchars(Locale::getMetadata($localeKey)?->getDisplayName() ?? $localeKey) . '</div>' . $this->value($type, $v) . '</div>',
                    array_keys($filled),
                    $filled
                ));
            }

            $value = $this->getBestLocalizedData($value, $locale);
        }

        return match ($type) {
            SubmissionGenericFieldChange::TYPE_LIST => '<ul>' . implode('', array_map(fn ($item) => '<li>' . htmlspecialchars($this->scalar($item)) . '</li>', (array)$value)) . '</ul>',
            default => '<div>' . PKPString::stripUnsafeHtml($this->scalar($value)) . '</div>',
        };
    }

    /**
     * Convert a single value to display text. A boolean is shown as Yes/No; everything else is cast to a string.
     */
    protected function scalar(mixed $value): string
    {
        return is_bool($value)
            ? __($value ? 'common.yes' : 'common.no')
            : (string)$value;
    }
}
