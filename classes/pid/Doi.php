<?php

/**
 * @file classes/pid/Doi.php
 *
 * Copyright (c) 2025-2026 Simon Fraser University
 * Copyright (c) 2025-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Doi
 *
 * @ingroup pid
 *
 * @brief Doi class
 *
 * @see https://www.crossref.org/blog/dois-and-matching-regular-expressions/
 * @see https://stackoverflow.com/questions/27910/finding-a-doi-in-a-document-or-page
 */

namespace PKP\pid;

class Doi extends BasePid
{
    /** @copydoc BasePid::regexes */
    public const regexes = [
        // doi:10.1002/tox.20155 https://doi.org/10.1002/tox.20155
        // A link can have the "/" after the prefix encoded: https://doi.org/10.1002%2Ftox.20155
        // Old DOIs can contain a part like <0130:DNF> or <::AID-CNCR1>, other "<" and ">" are HTML
        '/(?:(?:doi:\s*|https?:\/\/(?:dx\.|www\.)?doi\.org\/)10[.][0-9]{4,}\/|https?:\/\/(?:dx\.|www\.)?doi\.org\/10[.][0-9]{4,}%2F)(?:[^\s"<>]|<(?:[a-z]?[0-9][\w-]*)?:[\w:-]*>)+/i'
    ];

    /** @copydoc BasePid::validationRegexes */
    public const validationRegexes = [
        '/^10[.][0-9]{4,}\/[^\s"<>]+$/iu',
        // Old DOIs that contain "<" and ">": Wiley, and SICI-like ones of other publishers
        '/^10[.]1002\/[^\s"]+$/iu',
        '/^10[.][0-9]{4}\/[0-9]+-[0-9]+X?\([0-9]+\)[0-9]+<\w+:\w*>[0-9]+[.][0-9]+[.]\w+;[0-9]$/iu',
    ];

    /** @copydoc BasePid::prefix */
    public const prefix = 'doi:';

    /** @copydoc BasePid::urlPrefix */
    public const urlPrefix = 'https://doi.org/';

    /** @copydoc BasePid::alternatePrefixes */
    public const alternatePrefixes = [
        'doi',
        'doi.org',
        'doi.org:',
        'dx.doi.org',
        'dx.doi.org:',
        'https://dx.doi.org/',
        'http://dx.doi.org/',
        'https://www.doi.org/'
    ];

    /**
     * @copydoc BasePid::decodeMatch
     *
     * DOI links can be percent-encoded, e.g. https://doi.org/10.1002/%28SICI%291097-0258
     */
    protected static function decodeMatch(string $match): string
    {
        if (stripos($match, 'http') !== 0) {
            return $match;
        }
        // The first valid one, decoded or as written
        foreach ([rawurldecode($match), $match] as $link) {
            if (static::isValid(static::removePrefix(static::trimTrailingPunctuation($link)))) {
                return $link;
            }
        }
        return '';
    }

    /**
     * @copydoc BasePid::removePrefixesWithPid
     */
    public static function removePrefixesWithPid(?string $pid, ?string $string): string
    {
        $string = parent::removePrefixesWithPid($pid, $string);
        // The links that contain the DOI percent-encoded
        return trim(preg_replace_callback(
            self::regexes,
            fn ($matches) => static::extractFromString($matches[0]) === $pid ? '' : $matches[0],
            $string
        ));
    }
}
