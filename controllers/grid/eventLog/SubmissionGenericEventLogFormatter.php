<?php

/**
 * @file controllers/grid/eventLog/SubmissionGenericEventLogFormatter.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionGenericEventLogFormatter
 *
 * @brief Base class to render the event log data for generic submission changes.
 */

namespace PKP\controllers\grid\eventLog;

use Exception;
use PKP\log\event\EventLogEntry;
use PKP\validation\ValidatorFactory;

abstract class SubmissionGenericEventLogFormatter
{
    protected array $data = [];

    /** The event-log property that stores this scenario's JSON, for example, 'data'. */
    public function property(): string
    {
        return 'data';
    }

    /** Validation rules for the decoded data. $data is passed so rules can depend on it, such as a field's type. */
    abstract protected function rules(array $data): array;

    /**
     * Map the validated data to the objects that define the structure of this scenario's data.
     *
     * The data of an event log entry is stored as JSON, which `preRenderActions()` decodes into plain arrays. Once those
     * arrays have passed `rules()`, `fromEntry()` calls this method to convert each array item into the
     * classes that define the structure of its data, and the formatter then reads those objects instead of array keys.
     * The returned value becomes the formatter's data.
     *
     * A scenario whose data has no such class can return the data as it is.
     *
     * @param array $data The decoded data of the entry, after it has been validated against `rules()`
     */
    abstract protected function mapToObjects(array $data): array;

    /** HTML for the "View changes" modal. */
    abstract public function toHtml(): string;

    /**
     * Builds the data for an entry: runs preRenderActions(), validates what it returns against rules(),
     * then maps the validated data with mapToObjects().
     */
    public static function fromEntry(EventLogEntry $entry): static
    {
        $self = new static();
        $data = $self->preRenderActions($entry) ?? [];

        $validator = ValidatorFactory::make($data, $self->rules($data));

        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->toArray() as $field => $messages) {
                $errors[] = $field . ': ' . implode(', ', $messages);
            }

            throw new Exception(static::class . ': ' . implode('; ', $errors));
        }

        $self->data = $self->mapToObjects($data);

        return $self;
    }

    /**
     * Run additional actions required to prepare the data of an entry before it is rendered
     *
     * This callback method is fired whenever an entry is loaded for display. By default,
     * it decodes the JSON stored in the scenario's property.
     *
     * Override this method in child classes to perform additional steps first, such as fetching
     * records from the IDs stored on the entry, or turning stored values into display text.
     * Call parent::preRenderActions() to get the stored data, then return the data to render.
     *
     * The returned array is validated against rules() in the same way as stored data.
     *
     * @see SubmissionGenericEventLogFormatter::fromEntry()
     */
    public function preRenderActions(EventLogEntry $entry): ?array
    {
        $json = $entry->getData($this->property());

        return $json ? json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR) : null;
    }
}
