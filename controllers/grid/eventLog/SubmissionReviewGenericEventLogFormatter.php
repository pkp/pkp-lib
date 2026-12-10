<?php

/**
 * @file classes/log/event/SubmissionReviewGenericEventLogFormatter.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionReviewGenericEventLogFormatter
 *
 * @brief Renders the log data for review-related changes.
 */

namespace PKP\controllers\grid\eventLog;

use Illuminate\Validation\Rule;
use PKP\core\PKPString;
use PKP\core\traits\LocalizedData;
use PKP\facades\Locale;

class SubmissionReviewGenericEventLogFormatter extends SubmissionGenericEventLogFormatter
{
    use LocalizedData;

    /**
     * The log entry data. Each item in `changes` is one changed field (e.g. `authorResponse`, `associatedAuthors`):
     *
     * - `label`: text displayed above the changed field data, shown as-is. (required when `labelKey` is not set)
     * - `labelKey`: locale key for the label. Used when `label` is not set. (required when `label` is not set)
     * - `type`: how the data is presented. `list` for lists; `text` for everything else, including multilingual text. (optional, defaults to `text`)
     * - `new`: new value, scalar or multilingual.
     * - `old`: previous value, same format as `new`.
     *
     * @var array{
     *     changes: array<array{
     *         label?: string,
     *         labelKey?: string,
     *         type?: 'text'|'list',
     *         new?: string|int|bool|array,
     *         old?: string|int|bool|array
     *     }>
     * }
     */
    protected array $data = [];

    /**
     * The rules that will be applied when validating a review related generic log entry.
     * Rules:
     * - `changes` must be an array of at least one entry. Meaning the log must represent a change in at least one field
     * - Each entry in `changes` must have a `label` or `labelKey` set to represent the field name.
     * - `type` in each entry on `changes` is optional and can be either 'text' or 'list'.
     * - Each entry in `changes` must have a `new` or `old` set.
     * - A `new` or `old` value of a 'text' entry must be a string, an integer, a boolean, or an assoc array representing multilingual text, keyed by locale. A locale entry in that array may be `null`.
     */
    protected function rules(array $data): array
    {
        $rules = [
            'changes' => ['required', 'array', 'min:1'],
            'changes.*' => ['array'],
            'changes.*.label' => ['required_without:changes.*.labelKey', 'string'],
            'changes.*.labelKey' => ['required_without:changes.*.label', 'string'],
            'changes.*.type' => ['sometimes', Rule::in(['text', 'list'])],
            // each change must have a `new` or an `old` set
            'changes.*.old' => ['required_without:changes.*.new'],
            'changes.*.new' => ['required_without:changes.*.old'],
        ];

        $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];

        foreach ($changes as $i => $change) {
            $isList = is_array($change) && ($change['type'] ?? null) === 'list';

            foreach (['old', 'new'] as $side) {
                $rules["changes.{$i}.{$side}"] = array_merge(
                    $rules["changes.*.{$side}"], // keeps required_without:changes.*.new / .old
                    $isList
                        ? ['array', 'list']
                        : [Rule::anyOf([['string'], ['integer'], ['boolean'], ['array']])]
                );

                $item = Rule::anyOf([['string'], ['integer'], ['boolean']]);
                $rules["changes.{$i}.{$side}.*"] = $isList ? [$item] : ['nullable', $item];
            }
        }

        return $rules;
    }


    /**
     * Converts the log entry data into HTML for display in a modal.
     */
    public function toHtml(): string
    {
        $html = '';
        $value = $this->data;

        $hasPreviousFields = !empty(array_filter(
            $value['changes'] ?? [],
            fn (array $item) => array_key_exists('old', $item)
        ));

        $hasUpdatedFields = !empty(array_filter(
            $value['changes'] ?? [],
            fn (array $item) => array_key_exists('new', $item)
        ));

        $requiresSectionHeader = $hasPreviousFields && $hasUpdatedFields;

        foreach (['new' => 'submission.event.field.updated', 'old' => 'submission.event.field.previous'] as $section => $sectionLabel) {
            $body = '';

            foreach ($value['changes'] ?? [] as $field) {
                if (!array_key_exists($section, $field)) {
                    continue;
                }

                $hasLabel = isset($field['label']) || isset($field['labelKey']);

                $labelHtml = $hasLabel
                    ? '<h2 class="text-secondary">' . $this->label($field) . '</h2>'
                    : '';

                $valueHtml = $this->value($field['type'] ?? null, $field[$section]);

                $body .= '<div class="mt-2">' . $labelHtml . $valueHtml . '</div>';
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
     * Get the label for a field.
     */
    protected function label(array $field): string
    {
        $label = '';

        if (isset($field['label'])) {
            $label = $field['label'];
        } elseif (isset($field['labelKey'])) {
            $label = __($field['labelKey']);
        }

        return htmlspecialchars($label);
    }

    /**
     * Format the data stored in a field.
     *
     * @param string|null $type The type of data. Can be 'text' or 'list'.
     * @param mixed $value The value of the field. If the value is an array and the array is not a sequential list, then the value is assumed to be multilingual text.
     * @param ?string $locale The locale to use for multilingual data.
     */
    protected function value(?string $type, mixed $value, ?string $locale = null): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '-';
        }

        $type ??= is_array($value) && array_is_list($value) ? 'list' : 'text';

        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            /**
             * Assoc arrays are treated as multilingual text. With more than one
             * language filled in, every language is shown under its name.
             */
            $filled = array_filter($value, fn ($v) => $v !== null && $v !== '');
            if (count($filled) > 1) {
                return implode('', array_map(
                    fn (string $locale, mixed $value) => '<div class="mt-1"><div class="text-secondary underline">' . htmlspecialchars(Locale::getMetadata($locale)?->getDisplayName() ?? $locale) . '</div>' . $this->value($type, $value) . '</div>',
                    array_keys($filled),
                    $filled
                ));
            }

            $value = $this->getBestLocalizedData($value, $locale);
        }

        return match ($type) {
            'list' => '<ul>' . implode('', array_map(fn ($item) => '<li>' . htmlspecialchars($this->scalar($item)) . '</li>', (array)$value)) . '</ul>',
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
