<?php

/**
 * @file tests/classes/core/StripAssocArrayTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class StripAssocArrayTest
 *
 * @ingroup tests_classes_core
 *
 * @brief Tests for the stripAssocArray() function.
 */

namespace PKP\tests\classes\core;

use PHPUnit\Framework\Attributes\CoversFunction;
use PKP\tests\PKPTestCase;

#[CoversFunction('stripAssocArray')]
class StripAssocArrayTest extends PKPTestCase
{
    public function testStripsTagsFromNestedValues(): void
    {
        $values = ['en' => '<b>Title</b>', 'fr' => ['<i>One</i>', 'Two']];

        self::assertSame(['en' => 'Title', 'fr' => ['One', 'Two']], stripAssocArray($values));
    }

    public function testKeepsNullValuesWithoutWarning(): void
    {
        $values = ['en' => 'Keyword', 'fr' => null, 'de' => ['<b>One</b>', null]];

        set_error_handler(fn (int $errno, string $errstr) => throw new \ErrorException($errstr, 0, $errno));
        try {
            $stripped = stripAssocArray($values);
        } finally {
            restore_error_handler();
        }

        self::assertSame(['en' => 'Keyword', 'fr' => null, 'de' => ['One', null]], $stripped);
    }
}
