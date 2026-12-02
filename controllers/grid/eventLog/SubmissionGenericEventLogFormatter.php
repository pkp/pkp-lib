<?php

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

    /** HTML for the "View changes" modal. */
    abstract public function toHtml(): string;

    /**
     * Builds the data for an entry: runs preRenderActions(), then validates what it returns.
     * Null when the entry has nothing to show for this scenario; throws when the data has the wrong shape.
     */
    public static function fromEntry(EventLogEntry $entry): ?static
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

        $self->data = $data;

        return $self;
    }

    /**
     * Run additional actions required to prepare the data of an entry before it is rendered
     *
     * This callback method is fired whenever an entry is loaded for display. By default,
     * it decodes the JSON stored in the scenario's property.
     *
     * Add this method to child classes to perform additional steps first, such as fetching
     * records from the IDs stored on the entry, or turning stored values into display text.
     * Call parent::preRenderActions() to get the stored data, then return the data to render.
     *
     * The returned array is validated against rules() in the same way as stored data.
     *
     *@see SubmissionGenericEventLogFormatter::fromEntry()
     *
     */
    public function preRenderActions(EventLogEntry $entry): ?array
    {
        $json = $entry->getData($this->property());

        return $json ? json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR) : null;
    }
}
