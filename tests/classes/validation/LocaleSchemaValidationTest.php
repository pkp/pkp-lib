<?php

/**
 * @file tests/classes/validation/LocaleSchemaValidationTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class LocaleSchemaValidationTest
 *
 * @brief Tests that the locale properties in the entity schemas accept locale codes with a script.
 */

namespace PKP\tests\classes\validation;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\services\PKPSchemaService;
use PKP\tests\PKPTestCase;
use PKP\validation\ValidatorFactory;

#[CoversNothing]
class LocaleSchemaValidationTest extends PKPTestCase
{
    public static function localeProperties(): array
    {
        return [
            'context primaryLocale' => [PKPSchemaService::SCHEMA_CONTEXT, 'primaryLocale'],
            'context supportedLocales' => [PKPSchemaService::SCHEMA_CONTEXT, 'supportedLocales'],
            'site installedLocales' => [PKPSchemaService::SCHEMA_SITE, 'installedLocales'],
            'site primaryLocale' => [PKPSchemaService::SCHEMA_SITE, 'primaryLocale'],
            'site supportedLocales' => [PKPSchemaService::SCHEMA_SITE, 'supportedLocales'],
            'user locales' => [PKPSchemaService::SCHEMA_USER, 'locales'],
        ];
    }

    #[DataProvider('localeProperties')]
    public function testAcceptsLocaleCodes(string $schemaName, string $property): void
    {
        foreach (['en', 'fr_CA', 'sr_Latn', 'sr_Cyrl', 'zh_Hant'] as $locale) {
            $this->assertTrue($this->passes($schemaName, $property, $locale), "{$locale} should be valid");
        }
    }

    #[DataProvider('localeProperties')]
    public function testRejectsInvalidLocaleCodes(string $schemaName, string $property): void
    {
        foreach (['e', 'english', 'en_', 'sr Latn'] as $locale) {
            $this->assertFalse($this->passes($schemaName, $property, $locale), "{$locale} should be invalid");
        }
    }

    private function passes(string $schemaName, string $property, string $locale): bool
    {
        $schemaService = new PKPSchemaService();
        $isArray = $schemaService->get($schemaName)->properties->{$property}->type === 'array';
        $rules = array_filter(
            $schemaService->getValidationRules($schemaName, ['en']),
            fn (string $key) => $key === $property || $key === "{$property}.*",
            ARRAY_FILTER_USE_KEY
        );

        return ValidatorFactory::make([$property => $isArray ? [$locale] : $locale], $rules)->passes();
    }
}
