<?php

/**
 * @file classes/components/form/FieldSelect.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class FieldSelect
 *
 * @ingroup classes_controllers_form
 *
 * @brief A select field in a form.
 */

namespace PKP\components\forms;

class FieldSelect extends Field
{
    /** @copydoc Field::$component */
    public $component = 'field-select';

    /** @var array The options which can be selected */
    public $options = [];

    /** @var string Accepts: `normal` or `large` */
    public $size = 'normal';

    /**
     * @copydoc Field::getConfig()
     */
    public function getConfig()
    {
        $config = parent::getConfig();
        $config['options'] = $this->options;
        $config['size'] = $this->size;

        return $config;
    }

    /**
     * @copydoc Field::getEmptyValue()
     *
     * A field that holds one choice is `null` while nothing is chosen. One of
     * its options can itself have the value `null` (e.g. "None"): that choice
     * is saved as no value at all and must still show as selected.
     */
    public function getEmptyValue()
    {
        return null;
    }
}
