<?php

/**
 * @file classes/log/event/SubmissionFieldChangeFormatter.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionReviewGenericEventLogDataFormatter
 *
 * @brief Renders the log data for generic submission field changes.
 */

namespace PKP\controllers\grid\eventLog;

use PKP\core\PKPString;
use PKP\facades\Locale;

class SubmissionReviewGenericEventLogFormatter extends SubmissionGenericEventLogFormatter
{
    /**
     * The log entry data. Each item in `changes` is one changed field (e.g. `authorResponse`, `associatedAuthors`):
     *
     * - `label`: text displayed above the changed field data, shown as-is.
     * - `labelKey`: locale key for the label. Used when `label` is not set.
     * - `type`: how the data is presented. `list` for lists; `text` for everything else, including multilingual text.
     * - `new`: new value, scalar or multilingual text ready for display.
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

    protected function rules(array $data): array
    {
        return [];
    }


    /**
     * Takes a generic log data array and renders it as HTML.
     */
    public function toHtml(): string
    {
        $locale = Locale::getLocale();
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

                $valueHtml = $this->value($field['type'] ?? null, $field[$section], $locale);

                $body .= '<div class="mt-2">' . $labelHtml . $valueHtml . '</div>';
            }

            if ($body === '') {
                continue;
            }

            // An event might not be recording changes from one value to a new one, example: a new author response submission.
            // In such cases, don't display any top-level header text (Updated Value/Previous Value), only display the value that was submitted
            $sectionTitle = $requiresSectionHeader ? '<h1 class="text-4xl-bold">' . __($sectionLabel) . '</h1>' : '';

            $html .= '<div class="mt-4">' . ($sectionTitle ?: '') . '<div>' . $body . '</div></div>';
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
     * @param string $locale The locale to use for multilingual data.
     */
    protected function value(?string $type, mixed $value, string $locale): string
    {
        /**
         * For localized data, we get the value for the current locale. Else, default to the first value in the data.
         */
        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            $value = $value[$locale] ?? reset($value);
        }

        if ($value === null || $value === '' || $value === []) {
            return '-';
        }

        $type ??= is_array($value) && array_is_list($value) ? 'list' : 'text';

        return match ($type) {
            'list' => '<ul>' . implode('', array_map(fn ($item) => '<li>' . htmlspecialchars((string)$item) . '</li>', (array)$value)) . '</ul>',
            // Default will handle any value that doesn't have an explicit type.
            // It will also handle the `text` type. The `text` type can be used for any none-list value, including multilingual text
            default => '<div>' . PKPString::stripUnsafeHtml((string)$value) . '</div>',
        };
    }
}
