<?php

/**
 * @file classes/log/event/SubmissionGenericFieldChange.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionGenericFieldChange
 *
 * @brief One changed field in the generic data stored on an event log entry. It serializes to the array shape that SubmissionGenericFieldChangedEventLogFormatter reads.
 */

namespace PKP\log\event;

use JsonSerializable;

class SubmissionGenericFieldChange implements JsonSerializable
{
    /** Everything that is not a list, including multilingual text */
    public const TYPE_TEXT = 'text';

    /** A plain list of strings, integers or booleans */
    public const TYPE_LIST = 'list';

    /** The key under which the list of changes is stored in the log's data JSON */
    public const CHANGES_KEY = 'changes';

    /** All the possible types */
    public const TYPES = [self::TYPE_TEXT, self::TYPE_LIST];

    /**
     * @param ?string $label Text shown as the field's name, as given. Required when $labelKey is null.
     * @param ?string $labelKey Locale key for the field's name. Required when $label is null.
     * @param string $type One of the TYPE_* constants. Defaults to TYPE_TEXT.
     * @param mixed $old Value before the change: string|int|bool|array|null. A multilingual text is an array keyed by locale.
     * @param mixed $new Value after the change, same format as $old. At least one of $old and $new must be set.
     */
    public function __construct(
        public readonly ?string $label = null,
        public readonly ?string $labelKey = null,
        public readonly string  $type = self::TYPE_TEXT,
        public readonly mixed   $old = null,
        public readonly mixed   $new = null,
    ) {
    }

    /**
     * Build a change from the array form that `toArray()` produces and that is stored in the log. Missing keys are treated as `null`.
     */
    public static function fromArray(array $data): static
    {
        $value = $data['new'] ?? $data['old'] ?? null;

        // A type is not required in stored data. A plain list without a type is presented as a SubmissionGenericFieldChange::TYPE_LIST.
        $type = $data['type'] ?? (is_array($value) && array_is_list($value) ? self::TYPE_LIST : self::TYPE_TEXT);

        return new static(
            label: $data['label'] ?? null,
            labelKey: $data['labelKey'] ?? null,
            type: $type,
            old: $data['old'] ?? null,
            new: $data['new'] ?? null,
        );
    }

    /**
     * Get a plain array representation of the data.
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'labelKey' => $this->labelKey,
            'type' => $this->type,
            'old' => $this->old,
            'new' => $this->new,
        ];
    }

    /**
     * @copydoc JsonSerializable::jsonSerialize()
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
