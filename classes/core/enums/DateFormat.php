<?php

/**
 * @file classes/core/enums/DateFormat.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @enum DateFormat
 *
 * @brief The date and time formats that a context can set. Each value is the name of the context setting.
 */

namespace PKP\core\enums;

use APP\core\Application;
use PKP\config\Config;
use PKP\context\Context;
use PKP\core\PKPString;
use PKP\facades\Locale;

enum DateFormat: string
{
    case DATE_SHORT = 'dateFormatShort';
    case DATE_LONG = 'dateFormatLong';
    case DATETIME_SHORT = 'datetimeFormatShort';
    case DATETIME_LONG = 'datetimeFormatLong';
    case TIME = 'timeFormat';

    /**
     * Get the pattern that the context sets for this format or, without one, the pattern of the config.
     *
     * @param ?Context $context Defaults to the context of the request
     * @param ?string $locale Defaults to the current locale
     */
    public function getPattern(?Context $context = null, ?string $locale = null): string
    {
        $request = Application::get()->getRequest();
        $context ??= $request->getRouter()?->getContext($request);
        $configVar = strtolower(preg_replace('/([A-Z])/', '_$1', $this->value));
        $pattern = $context?->getData($this->value, $locale ?? Locale::getLocale()) ?: Config::getVar('general', $configVar);

        return PKPString::convertStrftimeFormat($pattern);
    }
}
