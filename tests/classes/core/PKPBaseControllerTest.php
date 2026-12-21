<?php

/**
 * @file tests/classes/core/PKPBaseControllerTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPBaseControllerTest
 *
 * @brief Tests for the helpers of the API controllers.
 */

namespace PKP\tests\classes\core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\core\PKPBaseController;
use PKP\tests\PKPTestCase;

#[CoversClass(PKPBaseController::class)]
class PKPBaseControllerTest extends PKPTestCase
{
    public static function dateRanges(): array
    {
        return [
            'no dates' => [[], true],
            'empty dates' => [['start' => '', 'end' => ''], true],
            'only a start' => [['start' => '2026-02-01'], true],
            'only an end' => [['end' => '2026-02-28'], true],
            'a range' => [['start' => '2026-02-01', 'end' => '2026-02-28'], true],
            'a single day' => [['start' => '2026-02-01', 'end' => '2026-02-01'], true],
            'a start after the end' => [['start' => '2026-03-01', 'end' => '2026-02-28'], false],
            'a date with a time' => [['start' => '2026-02-01 12:00:00'], false],
            'a date in another format' => [['end' => '28.02.2026'], false],
            'an invalid day' => [['start' => '2026-02-30'], false],
            'an array' => [['start' => ['2026-02-01']], false],
        ];
    }

    #[DataProvider('dateRanges')]
    public function testIsValidDateRange(array $params, bool $expected): void
    {
        $controller = new class () extends PKPBaseController {
            public function getHandlerPath(): string
            {
                return '';
            }

            public function getRouteGroupMiddleware(): array
            {
                return [];
            }

            public function getGroupRoutes(): void
            {
            }

            public function checkDateRange(array $params): bool
            {
                return $this->isValidDateRange($params, 'start', 'end');
            }
        };

        $this->assertSame($expected, $controller->checkDateRange($params));
    }
}
