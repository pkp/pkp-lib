<?php

/**
 * @file tests/classes/core/SettingsBuilderTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SettingsBuilderTest
 *
 * @see \PKP\core\SettingsBuilder
 * @see \PKP\core\traits\EntityUpdate
 *
 * @brief Unit tests for the public surface of \PKP\core\SettingsBuilder — the
 * Eloquent query builder used by every ModelWithSettings consumer.
 */

namespace PKP\tests\classes\core;

use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\core\SettingsBuilder;
use PKP\tests\classes\core\traits\InteractsWithSettingsModel;
use PKP\tests\classes\core\traits\TestSettingsPureModel;
use PKP\tests\classes\core\traits\TestSettingsSchemaModel;
use PKP\tests\PKPTestCase;

#[CoversClass(SettingsBuilder::class)]
class SettingsBuilderTest extends PKPTestCase
{
    use InteractsWithSettingsModel;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        static::createSettingsModelTables();
        static::registerSettingsModelSchema();
    }

    public static function tearDownAfterClass(): void
    {
        static::dropSettingsModelTables();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateSettingsModelTables();
    }

    //
    // Schema-based model tests
    //

    public function testSchemaBasedClearMultilingualWithEmptyArray(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 2);

        TestSettingsSchemaModel::find($modelId)->update(['title' => []]);

        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 0);
    }

    public function testSchemaBasedClearMultilingualWithNull(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsSchemaModel::find($modelId)->update(['title' => null]);

        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 0);
    }

    public function testSchemaBasedPartialMultilingualPreservesOtherLocales(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsSchemaModel::find($modelId)->update(['title' => ['en' => 'Updated']]);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title');
        $this->assertCount(2, $rows);
        $byLocale = collect($rows)->keyBy('locale');
        $this->assertSame('Updated', $byLocale['en']->setting_value);
        $this->assertSame('Français', $byLocale['fr_CA']->setting_value);
    }

    public function testSchemaBasedNullLocaleDeletesSingleLocale(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsSchemaModel::find($modelId)->update(['title' => ['fr_CA' => null]]);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title');
        $this->assertCount(1, $rows);
        $this->assertSame('en', $rows[0]->locale);
        $this->assertSame('English', $rows[0]->setting_value);
    }

    public function testSchemaBasedUnmentionedSettingPreserved(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        // Update only a non-settings column; settings rows must be untouched.
        TestSettingsSchemaModel::find($modelId)->update(['parentId' => 99]);

        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 2);
    }

    public function testSchemaBasedNonMultilingualEmptyArrayUpdatesNotDeletes(): void
    {
        $modelId = DB::table('test_settings_schema_entity')->insertGetId(['parent_id' => 1], 'test_id');
        DB::table('test_settings_schema_entity_settings')->insert([
            'test_id' => $modelId,
            'locale' => '',
            'setting_name' => 'jsonSetting',
            'setting_value' => json_encode(['existing' => 'data']),
        ]);

        TestSettingsSchemaModel::find($modelId)->update(['jsonSetting' => []]);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'jsonSetting');
        $this->assertCount(1, $rows, 'Non-multilingual array setting must be updated, not deleted, when given []');
        $this->assertSame('[]', $rows[0]->setting_value);
    }

    public function testSchemaBasedMixedLocaleUpdateAndDelete(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        // One call: update `en`, delete `fr_CA`. Both must take effect.
        TestSettingsSchemaModel::find($modelId)->update([
            'title' => [
                'en' => 'Updated',
                'fr_CA' => null,
            ],
        ]);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title');
        $this->assertCount(1, $rows, 'fr_CA row must be deleted while en remains');
        $this->assertSame('en', $rows[0]->locale);
        $this->assertSame('Updated', $rows[0]->setting_value);
    }

    public function testUpdateReturnsAffectedPrimaryRowCount(): void
    {
        $idA = $this->seedSchemaModel(['en' => 'A']);
        $idB = $this->seedSchemaModel(['en' => 'B']);

        // Query-builder update on a primary column returns the int count from
        // parent::update(). Use the query builder (not Model::update) to get
        // the int contract — Model::update() wraps the result as bool.
        $count = TestSettingsSchemaModel::query()
            ->whereKey([$idA, $idB])
            ->update(['parent_id' => 7]);
        $this->assertSame(2, $count);

        // Hydrated-model update returns bool (Eloquent's Model::update contract).
        // Document the bool path here so a regression to int from Model::update
        // would also trip — both contracts matter to callers.
        $bool = TestSettingsSchemaModel::find($idA)->update(['parentId' => 8]);
        $this->assertTrue($bool);
    }

    public function testUpdateMixedPrimaryAndSetting(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        TestSettingsSchemaModel::find($modelId)->update([
            'parentId' => 42,
            'title' => ['en' => 'Mixed Update'],
        ]);

        $primary = DB::table('test_settings_schema_entity')->where('test_id', $modelId)->first();
        $this->assertSame(42, (int) $primary->parent_id);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title');
        $this->assertCount(1, $rows);
        $this->assertSame('Mixed Update', $rows[0]->setting_value);
    }

    public function testUpdatePrimaryOnlyLeavesSettingsUntouched(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsSchemaModel::find($modelId)->update(['parentId' => 13]);

        $primary = DB::table('test_settings_schema_entity')->where('test_id', $modelId)->first();
        $this->assertSame(13, (int) $primary->parent_id);

        // Settings rows must be untouched (parent::update() path).
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 2);
    }

    public function testUpdateAcceptsSnakeCaseKeys(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        // snake_case key on the update should produce the same DB state as familyName.
        TestSettingsPureModel::find($modelId)->update(['family_name' => ['en' => 'Snake']]);

        $rows = $this->getSettingRows('test_settings_pure_entity_settings', $modelId, 'familyName');
        $this->assertCount(2, $rows);
        $byLocale = collect($rows)->keyBy('locale');
        $this->assertSame('Snake', $byLocale['en']->setting_value);
        $this->assertSame('Français', $byLocale['fr_CA']->setting_value);
    }

    public function testUpdateNonMultilingualSettingUpsertAndEmptyString(): void
    {
        $modelId = DB::table('test_settings_schema_entity')->insertGetId(['parent_id' => 1], 'test_id');

        // First, upsert a non-multilingual string setting.
        TestSettingsSchemaModel::find($modelId)->update(['nonlocSetting' => 'foo']);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'nonlocSetting');
        $this->assertCount(1, $rows);
        $this->assertSame('', $rows[0]->locale);
        $this->assertSame('foo', $rows[0]->setting_value);

        // Then update to empty string — must overwrite the value, NOT delete the row.
        TestSettingsSchemaModel::find($modelId)->update(['nonlocSetting' => '']);

        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'nonlocSetting');
        $this->assertCount(1, $rows, 'Empty string is a value, not a clear signal');
        $this->assertSame('', $rows[0]->setting_value);
    }

    //
    // Pure-Eloquent model tests
    //

    public function testNonSchemaClearMultilingualWithEmptyArray(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);
        $this->assertSettingRowCount('test_settings_pure_entity_settings', $modelId, 'familyName', 2);

        TestSettingsPureModel::find($modelId)->update(['familyName' => []]);

        $this->assertSettingRowCount('test_settings_pure_entity_settings', $modelId, 'familyName', 0);
    }

    public function testNonSchemaClearMultilingualWithNull(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsPureModel::find($modelId)->update(['familyName' => null]);

        $this->assertSettingRowCount('test_settings_pure_entity_settings', $modelId, 'familyName', 0);
    }

    public function testNonSchemaPartialMultilingualPreservesOtherLocales(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsPureModel::find($modelId)->update(['familyName' => ['en' => 'Updated']]);

        $rows = $this->getSettingRows('test_settings_pure_entity_settings', $modelId, 'familyName');
        $this->assertCount(2, $rows);
        $byLocale = collect($rows)->keyBy('locale');
        $this->assertSame('Updated', $byLocale['en']->setting_value);
        $this->assertSame('Français', $byLocale['fr_CA']->setting_value);
    }

    public function testNonSchemaSingleLocaleNullDeletesOnlyThatLocale(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsPureModel::find($modelId)->update(['familyName' => ['fr_CA' => null]]);

        $rows = $this->getSettingRows('test_settings_pure_entity_settings', $modelId, 'familyName');
        $this->assertCount(1, $rows, 'Only the fr_CA row should be deleted; en must be preserved');
        $this->assertSame('en', $rows[0]->locale);
        $this->assertSame('English', $rows[0]->setting_value);
    }

    public function testNonSchemaMixedLocaleUpdateAndDelete(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        // One call: update `en`, delete `fr_CA`. Both must take effect.
        TestSettingsPureModel::find($modelId)->update([
            'familyName' => [
                'en' => 'Updated',
                'fr_CA' => null,
            ],
        ]);

        $rows = $this->getSettingRows('test_settings_pure_entity_settings', $modelId, 'familyName');
        $this->assertCount(1, $rows, 'fr_CA row must be deleted while en remains');
        $this->assertSame('en', $rows[0]->locale);
        $this->assertSame('Updated', $rows[0]->setting_value);
    }

    public function testNonSchemaUnmentionedSettingPreserved(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        // Update only a non-settings column; settings rows must be untouched.
        TestSettingsPureModel::find($modelId)->update(['parent_id' => 99]);

        $this->assertSettingRowCount('test_settings_pure_entity_settings', $modelId, 'familyName', 2);
    }

    public function testNonSchemaNonMultilingualEmptyArrayUpdatesNotDeletes(): void
    {
        // Direct pure-path analogue of the Funder `grants` scenario (pkp/pkp-lib#12658):
        // passing [] for a non-multilingual setting must write the value, not wipe the row.
        $modelId = DB::table('test_settings_pure_entity')->insertGetId(['parent_id' => 1], 'test_id');
        DB::table('test_settings_pure_entity_settings')->insert([
            'test_id' => $modelId,
            'locale' => '',
            'setting_name' => 'metadata',
            'setting_value' => json_encode(['existing' => 'data']),
        ]);

        TestSettingsPureModel::find($modelId)->update(['metadata' => []]);

        $rows = $this->getSettingRows('test_settings_pure_entity_settings', $modelId, 'metadata');
        $this->assertCount(1, $rows, 'Non-multilingual array setting must be updated, not deleted, when given []');
        $this->assertSame('[]', $rows[0]->setting_value);
    }

    //
    // insertGetId() tests
    //

    public function testInsertGetIdWritesPrimaryAndSettingsCorrectly(): void
    {
        // 1. Primary-only insert: one main row, zero settings rows.
        $idA = TestSettingsSchemaModel::query()->insertGetId(['parent_id' => 5]);
        $this->assertGreaterThan(0, $idA);
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $idA)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $idA)->count());

        // 2. Primary + multilingual setting: one main row + N locale rows.
        $idB = TestSettingsSchemaModel::query()->insertGetId([
            'parent_id' => 5,
            'title' => ['en' => 'English', 'fr_CA' => 'Français'],
        ]);
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $idB)->count());
        $titleRows = $this->getSettingRows('test_settings_schema_entity_settings', $idB, 'title');
        $this->assertCount(2, $titleRows);
        $byLocale = collect($titleRows)->keyBy('locale');
        $this->assertSame('English', $byLocale['en']->setting_value);
        $this->assertSame('Français', $byLocale['fr_CA']->setting_value);

        // 3. Primary + non-multilingual setting: one main row + one settings row at locale=''.
        $idC = TestSettingsSchemaModel::query()->insertGetId([
            'parent_id' => 5,
            'nonlocSetting' => 'unilocale',
        ]);
        $rows = $this->getSettingRows('test_settings_schema_entity_settings', $idC, 'nonlocSetting');
        $this->assertCount(1, $rows);
        $this->assertSame('', $rows[0]->locale);
        $this->assertSame('unilocale', $rows[0]->setting_value);
    }

    public function testInsertGetIdConvertsSnakeCaseKeys(): void
    {
        // snake_case key in $values is converted to camelCase setting_name by getSettingRows().
        $id = TestSettingsPureModel::query()->insertGetId([
            'parent_id' => 5,
            'family_name' => ['en' => 'Snake'],
        ]);

        $rows = DB::table('test_settings_pure_entity_settings')->where('test_id', $id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('familyName', $rows[0]->setting_name, 'snake_case input should normalize to camelCase setting_name');
    }

    public function testInsertGetIdMultilingualEdgeCases(): void
    {
        // Two multilingual settings in one insert each get their own locale rows.
        $id = TestSettingsSchemaModel::query()->insertGetId([
            'parent_id' => 5,
            'title' => ['en' => 'T-en', 'fr_CA' => 'T-fr'],
            'subtitle' => ['en' => 'S-en'],
        ]);
        $this->assertCount(2, $this->getSettingRows('test_settings_schema_entity_settings', $id, 'title'));
        $this->assertCount(1, $this->getSettingRows('test_settings_schema_entity_settings', $id, 'subtitle'));

        // Empty multilingual array on insert produces zero rows for that prop.
        $id2 = TestSettingsSchemaModel::query()->insertGetId([
            'parent_id' => 5,
            'title' => [],
        ]);
        $this->assertCount(
            0,
            $this->getSettingRows('test_settings_schema_entity_settings', $id2, 'title'),
            'Empty multilingual array on insert should not produce settings rows'
        );
    }

    //
    // delete() tests
    //

    public function testDeleteHydratedModelRemovesPrimaryAndSettings(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        $deleted = TestSettingsSchemaModel::find($modelId)->delete();
        $this->assertTrue((bool) $deleted);

        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $modelId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $modelId)->count());
    }

    public function testDeleteHydratedModelDoesNotQueryItsId(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);
        $model = TestSettingsSchemaModel::find($modelId);

        $queries = $this->getQueries(fn () => $model->delete());

        $this->assertCount(2, $queries);
        $this->assertStringStartsWith('delete from', strtolower($queries[0]));
        $this->assertStringContainsString('test_settings_schema_entity_settings', $queries[0]);
        $this->assertStringStartsWith('delete from', strtolower($queries[1]));
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $modelId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $modelId)->count());
    }

    public function testSaveHydratedModelWhoseRowWasDeletedDoesNotWriteSettings(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);
        $model = TestSettingsSchemaModel::find($modelId);
        DB::table('test_settings_schema_entity_settings')->where('test_id', $modelId)->delete();
        DB::table('test_settings_schema_entity')->where('test_id', $modelId)->delete();

        $model->title = ['en' => 'Updated'];
        $model->save();

        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $modelId)->count());
    }

    public function testDeleteIsRolledBackWhenTheMainRowCannotBeDeleted(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);
        $fail = true;
        DB::beforeExecuting(function (string $query) use (&$fail) {
            if ($fail && preg_match('/^delete from ["`]test_settings_schema_entity["`]/i', $query)) {
                throw new \RuntimeException('Main row not deleted');
            }
        });

        try {
            TestSettingsSchemaModel::query()->whereKey($modelId)->delete();
            $this->fail('The exception was not rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Main row not deleted', $e->getMessage());
        } finally {
            $fail = false;
        }

        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $modelId)->count());
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 1);
    }

    public function testUpdateIsRolledBackWhenTheSettingsCannotBeUpdated(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);
        $fail = true;
        DB::beforeExecuting(function (string $query) use (&$fail) {
            if ($fail && preg_match('/^(insert into|update) ["`]test_settings_schema_entity_settings["`]/i', $query)) {
                throw new \RuntimeException('Settings not updated');
            }
        });

        try {
            TestSettingsSchemaModel::query()->whereKey($modelId)->update(['parent_id' => 5, 'title' => ['en' => 'Updated']]);
            $this->fail('The exception was not rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Settings not updated', $e->getMessage());
        } finally {
            $fail = false;
        }

        $this->assertSame(1, (int) DB::table('test_settings_schema_entity')->where('test_id', $modelId)->value('parent_id'));
        $this->assertSame('English', $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title')[0]->setting_value);
    }

    public function testDeleteRemovesAllLocaleRowsForOneId(): void
    {
        $modelId = $this->seedSchemaModel([
            'en' => 'English',
            'fr_CA' => 'Français',
            'de' => 'Deutsch',
        ]);
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $modelId, 'title', 3);

        TestSettingsSchemaModel::find($modelId)->delete();

        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $modelId)->count());
    }

    public function testDeleteNonExistentIdIsNoOp(): void
    {
        // Pre-existing row that must NOT be touched.
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);

        $unmatchedId = 999_999;
        $count = TestSettingsSchemaModel::query()->whereKey($unmatchedId)->delete();

        // Pure no-op on the primary table; survivor row + its settings still present.
        $this->assertSame(0, $count);
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $survivorId, 'title', 1);
    }

    //
    // where() / whereIn() / whereNotIn() tests
    //

    public function testWhereSettingColumnRoutesToSettingsTable(): void
    {
        $idEn = $this->seedSchemaModel(['en' => 'English']);
        $idFr = $this->seedSchemaModel(['fr_CA' => 'Français']);

        $matched = TestSettingsSchemaModel::where('title', 'English')->get();

        $this->assertCount(1, $matched);
        $this->assertSame($idEn, (int) $matched->first()->getKey());
        // Sanity: ensure we didn't accidentally match the second model.
        $this->assertNotSame($idFr, (int) $matched->first()->getKey());
    }

    public function testWhereChainsPrimaryAndSetting(): void
    {
        $idMatch = $this->seedSchemaModel(['en' => 'Target']);
        DB::table('test_settings_schema_entity')->where('test_id', $idMatch)->update(['parent_id' => 42]);

        // Same title, different parentId → must not match.
        $this->seedSchemaModel(['en' => 'Target']);

        // Same parentId, different title → must not match.
        $idParentOnly = $this->seedSchemaModel(['en' => 'Other']);
        DB::table('test_settings_schema_entity')->where('test_id', $idParentOnly)->update(['parent_id' => 42]);

        // Primary column name is the snake_case DB column. SettingsBuilder::where()
        // forwards non-setting columns straight to the underlying query (no
        // camel→snake conversion), so callers pass DB column names.
        $matched = TestSettingsSchemaModel::where('parent_id', 42)->where('title', 'Target')->get();

        $this->assertCount(1, $matched);
        $this->assertSame($idMatch, (int) $matched->first()->getKey());
    }

    public function testWhereInSettingColumn(): void
    {
        $idA = $this->seedSchemaModel(['en' => 'Apple']);
        $idB = $this->seedSchemaModel(['en' => 'Banana']);
        $idC = $this->seedSchemaModel(['en' => 'Cherry']);

        $matched = TestSettingsSchemaModel::whereIn('title', ['Apple', 'Banana'])
            ->orderBy('test_id')
            ->get();

        // On stable-3_5_0, SettingsBuilder::getModelWithSettings() keys the returned
        // rows by primary key, so the hydrated collection is PK-keyed. Normalise with
        // array_values() before asserting on order. see pkp/pkp-lib#12197 where diverse between
        // main and stable-3.5.0
        $matchedIds = array_values($matched->map(fn ($m) => (int) $m->getKey())->all());
        $this->assertSame([$idA, $idB], $matchedIds);
        $this->assertNotContains($idC, $matchedIds);
    }

    public function testWhereNotInDelegatesToWhereIn(): void
    {
        $idA = $this->seedSchemaModel(['en' => 'Apple']);
        $idB = $this->seedSchemaModel(['en' => 'Banana']);
        $idC = $this->seedSchemaModel(['en' => 'Cherry']);

        $matched = TestSettingsSchemaModel::whereNotIn('title', ['Apple'])
            ->orderBy('test_id')
            ->get();

        // assertContains/assertNotContains are key-insensitive, so the PK-keyed
        // collection (stable-3_5_0) needs no array_values() normalisation here.
        $matchedIds = $matched->map(fn ($m) => (int) $m->getKey())->all();
        $this->assertNotContains($idA, $matchedIds);
        $this->assertContains($idB, $matchedIds);
        $this->assertContains($idC, $matchedIds);
    }

    //
    // getModels() tests
    //

    public function testGetModelsHydratesMultilingualSettingsAsLocaleArray(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);
        DB::table('test_settings_schema_entity_settings')->insert([
            'test_id' => $modelId,
            'locale' => '',
            'setting_name' => 'nonlocSetting',
            'setting_value' => 'scalar',
        ]);

        $model = TestSettingsSchemaModel::find($modelId);

        // Multilingual setting hydrates as locale-keyed array.
        $title = $model->getAttribute('title');
        $this->assertIsArray($title);
        $this->assertSame('English', $title['en']);
        $this->assertSame('Français', $title['fr_CA']);

        // Non-multilingual setting hydrates as scalar string.
        $this->assertSame('scalar', $model->getAttribute('nonlocSetting'));
    }

    public function testGetModelsInitializesMissingMultilingualSettingToEmptyArray(): void
    {
        // Insert a primary row with NO settings rows at all.
        $modelId = DB::table('test_settings_schema_entity')->insertGetId(['parent_id' => 1], 'test_id');

        $model = TestSettingsSchemaModel::find($modelId);

        // Multilingual settings without rows should be initialized to [] by
        // SettingsBuilder::getModelWithSettings().
        $this->assertSame([], $model->getAttribute('title'));
        $this->assertSame([], $model->getAttribute('subtitle'));
    }

    //
    // update() / delete() through Model::query() tests
    //

    public function testQueryUpdateOfSettingsUpdatesMatchedModelsOnly(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'English']);
        $otherId = $this->seedSchemaModel(['en' => 'Other']);

        $count = TestSettingsSchemaModel::query()->whereKey($matchedId)->update(['title' => ['en' => 'Updated']]);

        $this->assertSame(1, $count);
        $this->assertSame('Updated', $this->getSettingRows('test_settings_schema_entity_settings', $matchedId, 'title')[0]->setting_value);
        $this->assertSame('Other', $this->getSettingRows('test_settings_schema_entity_settings', $otherId, 'title')[0]->setting_value);
    }

    public function testQueryUpdateOfSettingsAndPrimaryValuesUsesModelsMatchedBeforeTheUpdate(): void
    {
        $firstId = $this->seedSchemaModel(['en' => 'First']);
        $secondId = $this->seedSchemaModel(['en' => 'Second']);
        $unmatchedId = $this->seedSchemaModel(['en' => 'Unmatched']);
        DB::table('test_settings_schema_entity')->where('test_id', $unmatchedId)->update(['parent_id' => 5]);

        // The updated rows don't match the query after the primary values are updated
        $count = TestSettingsSchemaModel::query()->where('parent_id', 1)->update(['parent_id' => 2, 'title' => ['en' => 'Updated']]);

        $this->assertSame(2, $count);
        foreach ([$firstId, $secondId] as $modelId) {
            $this->assertSame('Updated', $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title')[0]->setting_value);
        }
        $this->assertSame('Unmatched', $this->getSettingRows('test_settings_schema_entity_settings', $unmatchedId, 'title')[0]->setting_value);
    }

    public function testQueryUpdateOfSettingsAndPrimaryValuesWithLimitAndOffsetUpdatesTheSameModels(): void
    {
        $this->seedSchemaModel(['en' => 'First']);
        $this->seedSchemaModel(['en' => 'Second']);
        $this->seedSchemaModel(['en' => 'Last']);

        // MySQL ignores the offset of an update statement
        $count = TestSettingsSchemaModel::query()
            ->orderBy('test_id')
            ->offset(1)
            ->limit(1)
            ->update(['parent_id' => 2, 'title' => ['en' => 'Updated']]);

        $this->assertSame(1, $count);
        $this->assertUpdatedModels([1, 2, 1], ['First', 'Updated', 'Last']);
    }

    public function testQueryUpdateOfSettingsAndPrimaryValuesWithOffsetUpdatesTheSameModels(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('MySQL does not support an offset without a limit.');
        }

        $this->seedSchemaModel(['en' => 'First']);
        $this->seedSchemaModel(['en' => 'Second']);
        $this->seedSchemaModel(['en' => 'Last']);

        // PostgreSQL ignores the offset of an update statement without a limit
        $count = TestSettingsSchemaModel::query()
            ->orderBy('test_id')
            ->offset(1)
            ->update(['parent_id' => 2, 'title' => ['en' => 'Updated']]);

        $this->assertSame(2, $count);
        $this->assertUpdatedModels([1, 2, 2], ['First', 'Updated', 'Updated']);
    }

    /**
     * Assert the parent IDs and the English titles of the models, ordered by ID
     */
    protected function assertUpdatedModels(array $parentIds, array $titles): void
    {
        $this->assertSame($parentIds, DB::table('test_settings_schema_entity')->orderBy('test_id')->pluck('parent_id')->map(intval(...))->all());
        $this->assertSame($titles, DB::table('test_settings_schema_entity_settings')->where('setting_name', 'title')->where('locale', 'en')->orderBy('test_id')->pluck('setting_value')->all());
    }

    public function testNonSchemaQueryUpdateOfSettings(): void
    {
        $matchedId = $this->seedPureModel(['en' => 'English']);
        $otherId = $this->seedPureModel(['en' => 'Other']);

        TestSettingsPureModel::query()->whereKey($matchedId)->update(['familyName' => ['en' => 'Updated']]);

        $this->assertSame('Updated', $this->getSettingRows('test_settings_pure_entity_settings', $matchedId, 'familyName')[0]->setting_value);
        $this->assertSame('Other', $this->getSettingRows('test_settings_pure_entity_settings', $otherId, 'familyName')[0]->setting_value);
    }

    public function testQueryDeleteRemovesSettingsOfMatchedModelsOnly(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);
        $otherMatchedId = $this->seedSchemaModel(['en' => 'Other']);
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);
        DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->update(['parent_id' => 5]);

        // The settings tables of the test models have no ON DELETE CASCADE
        $count = TestSettingsSchemaModel::query()->where('parent_id', 1)->delete();

        $this->assertSame(2, $count);
        foreach ([$matchedId, $otherMatchedId] as $modelId) {
            $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $modelId)->count());
            $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $modelId)->count());
        }
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $survivorId, 'title', 1);
    }

    public function testQueryDeleteBySettingColumnRemovesMainRowAndSettings(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'Target', 'fr_CA' => 'Target']);
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);

        $count = TestSettingsSchemaModel::query()->where('title', 'Target')->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $survivorId, 'title', 1);
    }

    public function testNonSchemaQueryDeleteBySettingColumnRemovesMainRowAndSettings(): void
    {
        $matchedId = $this->seedPureModel(['en' => 'Target']);
        $survivorId = $this->seedPureModel(['en' => 'Survivor']);

        $count = TestSettingsPureModel::where('familyName', 'Target')->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_pure_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(0, DB::table('test_settings_pure_entity_settings')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_pure_entity')->where('test_id', $survivorId)->count());
    }

    public function testQueryDeleteWithJoinRemovesMainRowAndSettings(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'Target']);
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);

        $count = TestSettingsSchemaModel::query()
            ->join('test_settings_schema_entity_settings as s', 's.test_id', '=', 'test_settings_schema_entity.test_id')
            ->where('s.setting_value', 'Target')
            ->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
    }

    public function testQueryOfHydratedModelDeletesTheMatchedModel(): void
    {
        $hydratedId = $this->seedSchemaModel(['en' => 'Hydrated']);
        $matchedId = $this->seedSchemaModel(['en' => 'Matched']);

        $count = TestSettingsSchemaModel::find($hydratedId)->newQuery()->whereKey($matchedId)->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $hydratedId)->count());
        $this->assertSettingRowCount('test_settings_schema_entity_settings', $hydratedId, 'title', 1);
    }

    public function testQueryOfHydratedModelUpdatesTheMatchedModel(): void
    {
        $hydratedId = $this->seedSchemaModel(['en' => 'Hydrated']);
        $matchedId = $this->seedSchemaModel(['en' => 'Matched']);

        TestSettingsSchemaModel::find($hydratedId)->newQuery()->whereKey($matchedId)->update(['title' => ['en' => 'Updated']]);

        $this->assertSame('Updated', $this->getSettingRows('test_settings_schema_entity_settings', $matchedId, 'title')[0]->setting_value);
        $this->assertSame('Hydrated', $this->getSettingRows('test_settings_schema_entity_settings', $hydratedId, 'title')[0]->setting_value);
    }

    public function testQueryDeleteIgnoresSelectedColumns(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'Target']);
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);

        $count = TestSettingsSchemaModel::query()->select('parent_id')->whereKey($matchedId)->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
    }

    public function testQueryDeleteIgnoresOrderBySelectedAlias(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'Target']);
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);

        $count = TestSettingsSchemaModel::query()
            ->selectRaw('parent_id AS parent')
            ->orderBy('parent')
            ->whereKey($matchedId)
            ->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
    }

    public function testQueryDeleteIgnoresGroupBy(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'Target']);
        $survivorId = $this->seedSchemaModel(['en' => 'Survivor']);

        $count = TestSettingsSchemaModel::query()
            ->select('parent_id')
            ->groupBy('parent_id')
            ->groupByRaw('parent_id + ?', [1])
            ->whereKey($matchedId)
            ->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity_settings')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $survivorId)->count());
    }

    public function testQueryDeleteWithHavingDoesNotDelete(): void
    {
        $this->seedSchemaModel(['en' => 'One']);
        $this->seedSchemaModel(['en' => 'Two']);

        try {
            TestSettingsSchemaModel::query()->groupBy('parent_id')->havingRaw('COUNT(*) > 1')->delete();
            $this->fail('A delete with a having clause must not run');
        } catch (LogicException) {
            $this->assertSame(2, DB::table('test_settings_schema_entity')->count());
        }

        $this->assertSame(2, DB::table('test_settings_schema_entity_settings')->count());
    }

    public function testQueryUpdateWithHavingDoesNotUpdate(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'One']);

        try {
            TestSettingsSchemaModel::query()
                ->groupBy('parent_id')
                ->havingRaw('COUNT(*) > 0')
                ->update(['parent_id' => 2, 'title' => ['en' => 'Updated']]);
            $this->fail('An update with a having clause must not run');
        } catch (LogicException) {
            $this->assertSame('One', $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title')[0]->setting_value);
        }

        $this->assertSame(1, (int) DB::table('test_settings_schema_entity')->where('test_id', $modelId)->value('parent_id'));
    }

    public function testQueryDeleteWithLimitIgnoresGroupBy(): void
    {
        $firstId = $this->seedSchemaModel(['en' => 'First']);
        $this->seedSchemaModel(['en' => 'Second']);
        $this->seedSchemaModel(['en' => 'Last']);

        $count = TestSettingsSchemaModel::query()->groupBy('parent_id')->orderByDesc('test_id')->limit(2)->delete();

        $this->assertSame(2, $count);
        $this->assertSame([$firstId], DB::table('test_settings_schema_entity')->pluck('test_id')->map(intval(...))->all());
    }

    public function testQueryDeleteWithLimitKeepsTheOrder(): void
    {
        $firstId = $this->seedSchemaModel(['en' => 'First']);
        $lastId = $this->seedSchemaModel(['en' => 'Last']);

        $count = TestSettingsSchemaModel::query()->orderByDesc('test_id')->limit(1)->delete();

        $this->assertSame(1, $count);
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $firstId)->count());
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $lastId)->count());
    }

    public function testQueryUpdateIgnoresSelectedColumns(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'English']);

        $count = TestSettingsSchemaModel::query()->select('parent_id')->whereKey($matchedId)->update(['title' => ['en' => 'Updated']]);

        $this->assertSame(1, $count);
        $this->assertSame('Updated', $this->getSettingRows('test_settings_schema_entity_settings', $matchedId, 'title')[0]->setting_value);
    }

    public function testQueryDeleteWithJoinIgnoresTheSelectedKeyOfTheJoinedTable(): void
    {
        $matchedId = $this->seedSchemaModel(['en' => 'Target']);
        $joinedId = $this->seedSchemaModel(['en' => 'Joined']);

        $count = TestSettingsSchemaModel::query()
            ->join('test_settings_schema_entity as other', 'other.parent_id', '=', 'test_settings_schema_entity.parent_id')
            ->where('test_settings_schema_entity.test_id', $matchedId)
            ->where('other.test_id', $joinedId)
            ->select('other.test_id')
            ->delete();

        $this->assertSame(1, $count);
        $this->assertSame(0, DB::table('test_settings_schema_entity')->where('test_id', $matchedId)->count());
        $this->assertSame(1, DB::table('test_settings_schema_entity')->where('test_id', $joinedId)->count());
    }

    public function testQueryUpdateWithJoinCountsEachModelOnce(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        // The join matches one row per locale
        $count = TestSettingsSchemaModel::query()
            ->join('test_settings_schema_entity_settings as s', 's.test_id', '=', 'test_settings_schema_entity.test_id')
            ->where('test_settings_schema_entity.test_id', $modelId)
            ->update(['title' => ['en' => 'Updated']]);

        $this->assertSame(1, $count);
        $rows = collect($this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title'))->keyBy('locale');
        $this->assertSame('Updated', $rows['en']->setting_value);
        $this->assertSame('Français', $rows['fr_CA']->setting_value);
    }

    public function testNonSchemaQueryDeleteRemovesSettings(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English', 'fr_CA' => 'Français']);

        TestSettingsPureModel::query()->whereKey($modelId)->delete();

        $this->assertSame(0, DB::table('test_settings_pure_entity')->where('test_id', $modelId)->count());
        $this->assertSame(0, DB::table('test_settings_pure_entity_settings')->where('test_id', $modelId)->count());
    }

    //
    // select() tests
    //

    public function testSelectSettingColumn(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English', 'fr_CA' => 'Français']);

        $model = TestSettingsSchemaModel::query()->select(['title'])->find($modelId);

        $this->assertSame(['en' => 'English', 'fr_CA' => 'Français'], $model->getAttribute('title'));
        // Only the selected columns and the primary key are kept
        $this->assertSame(['title', 'test_id'], array_keys($model->getAttributes()));
        $this->assertSame($modelId, (int) $model->getKey());
    }

    public function testSelectSettingColumnKeepsTheKeyToSaveTheModel(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        $model = TestSettingsSchemaModel::query()->select(['title'])->find($modelId);
        $model->title = ['en' => 'Updated'];
        $model->save();

        $this->assertSame('Updated', $this->getSettingRows('test_settings_schema_entity_settings', $modelId, 'title')[0]->setting_value);
    }

    public function testSelectPrimaryKeyAndSettingColumn(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        $model = TestSettingsSchemaModel::query()->select(['test_id', 'title'])->find($modelId);

        $this->assertSame($modelId, (int) $model->getKey());
        $this->assertSame(['en' => 'English'], $model->getAttribute('title'));
        $this->assertArrayNotHasKey('parent_id', $model->getAttributes());
    }

    public function testSelectNonSchemaSettingColumn(): void
    {
        $modelId = $this->seedPureModel(['en' => 'English']);

        $model = TestSettingsPureModel::query()->select(['familyName'])->find($modelId);

        $this->assertSame(['en' => 'English'], $model->getAttribute('familyName'));
    }

    public function testSelectPrimaryColumnWithoutPrimaryKeyDoesNotLoadSettings(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);
        $warnings = [];
        set_error_handler(function (int $errno, string $errstr) use (&$warnings) {
            $warnings[] = $errstr;
            return true;
        });

        try {
            $model = TestSettingsSchemaModel::query()->select(['parent_id'])->whereKey($modelId)->first();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame(['parent_id'], array_keys($model->getAttributes()));
        $this->assertSame(1, (int) $model->getAttribute('parent_id'));
    }

    public function testSelectPrimaryColumnDistinct(): void
    {
        $this->seedSchemaModel(['en' => 'One']);
        $this->seedSchemaModel(['en' => 'Two']);
        $otherParentId = $this->seedSchemaModel(['en' => 'Three']);
        DB::table('test_settings_schema_entity')->where('test_id', $otherParentId)->update(['parent_id' => 5]);

        $models = TestSettingsSchemaModel::query()->select('parent_id')->distinct()->get();

        $this->assertCount(2, $models);
    }

    public function testSelectPrimaryColumnGroupBy(): void
    {
        $this->seedSchemaModel(['en' => 'One']);
        $this->seedSchemaModel(['en' => 'Two']);
        $otherParentId = $this->seedSchemaModel(['en' => 'Three']);
        DB::table('test_settings_schema_entity')->where('test_id', $otherParentId)->update(['parent_id' => 5]);

        $models = TestSettingsSchemaModel::query()->select('parent_id')->groupBy('parent_id')->get();

        $this->assertCount(2, $models);
    }

    public function testSelectQualifiedPrimaryColumnsWithJoin(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'Target']);
        $this->seedSchemaModel(['en' => 'Survivor']);

        $models = TestSettingsSchemaModel::query()
            ->join('test_settings_schema_entity_settings as s', 's.test_id', '=', 'test_settings_schema_entity.test_id')
            ->where('s.setting_value', 'Target')
            ->select(['test_settings_schema_entity.test_id', 'test_settings_schema_entity.parent_id'])
            ->get();

        $this->assertCount(1, $models);
        $this->assertSame($modelId, (int) $models->first()->getKey());
        $this->assertSame(1, (int) $models->first()->getAttribute('parent_id'));
    }

    public function testSelectSettingWithTheKeyOfAJoinedTableThrows(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'Base']);
        $joinedId = $this->seedSchemaModel(['en' => 'Joined']);

        // The model would get the key of the joined row, and saving it would write the settings to that row
        $this->expectException(LogicException::class);
        TestSettingsSchemaModel::query()
            ->join('test_settings_schema_entity as other', 'other.parent_id', '=', 'test_settings_schema_entity.parent_id')
            ->where('test_settings_schema_entity.test_id', $modelId)
            ->where('other.test_id', $joinedId)
            ->select(['other.test_id', 'title'])
            ->first();
    }

    public function testSelectSettingWithTheQualifiedKeyOfTheModelAndAJoin(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'Base']);
        $joinedId = $this->seedSchemaModel(['en' => 'Joined']);

        $model = TestSettingsSchemaModel::query()
            ->join('test_settings_schema_entity as other', 'other.parent_id', '=', 'test_settings_schema_entity.parent_id')
            ->where('test_settings_schema_entity.test_id', $modelId)
            ->where('other.test_id', $joinedId)
            ->select(['test_settings_schema_entity.test_id', 'title'])
            ->first();

        $this->assertSame($modelId, (int) $model->getKey());
        $this->assertSame(['en' => 'Base'], $model->getAttribute('title'));
    }

    public function testSelectWithTheColumnsOfTheGetCallStillFiltersAttributes(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        $model = TestSettingsSchemaModel::query()->whereKey($modelId)->first(['title']);

        $this->assertEqualsCanonicalizing(['title', 'test_id'], array_keys($model->getAttributes()));
    }

    public function testSelectColumnOfAJoinedTableWithTheNameOfASetting(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'Base']);

        $model = TestSettingsSchemaModel::query()
            ->joinSub(
                DB::table('test_settings_schema_entity')->selectRaw("test_id AS joined_id, 'Joined' AS title"),
                's',
                's.joined_id',
                '=',
                'test_settings_schema_entity.test_id'
            )
            ->select(['test_settings_schema_entity.test_id', 's.title'])
            ->first();

        $this->assertSame($modelId, (int) $model->getKey());
        $this->assertSame('Joined', $model->getRawOriginal('title'));
    }

    public function testSelectSettingQualifiedWithTheTableOfTheModel(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'Base']);

        $model = TestSettingsSchemaModel::query()
            ->select(['test_settings_schema_entity.test_id', 'test_settings_schema_entity.title'])
            ->find($modelId);

        $this->assertSame($modelId, (int) $model->getKey());
        $this->assertSame(['en' => 'Base'], $model->getAttribute('title'));
    }

    public function testGetWithCamelCaseColumnsFiltersAttributes(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        $model = TestSettingsSchemaModel::query()->whereKey($modelId)->get(['parentId', 'title'])->first();

        $this->assertSame(1, (int) $model->getAttribute('parent_id'));
        $this->assertSame(['en' => 'English'], $model->getAttribute('title'));
        $this->assertEqualsCanonicalizing(['parent_id', 'title', 'test_id'], array_keys($model->getAttributes()));
    }

    public function testFindWithCamelCaseColumnFiltersAttributes(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        $model = TestSettingsSchemaModel::find($modelId, ['testId']);

        $this->assertSame(['test_id'], array_keys($model->getAttributes()));
    }

    public function testSelectAllColumnsOfTheTableKeepsPrimaryColumnsAndSettings(): void
    {
        $modelId = $this->seedSchemaModel(['en' => 'English']);

        $model = TestSettingsSchemaModel::query()->select('test_settings_schema_entity.*')->find($modelId);

        $this->assertSame(1, (int) $model->getAttribute('parent_id'));
        $this->assertSame(['en' => 'English'], $model->getAttribute('title'));
    }

    /**
     * Get the SQL of the queries the callback runs
     *
     * @return string[]
     */
    protected function getQueries(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $callback();
        } finally {
            DB::disableQueryLog();
        }
        return array_column(DB::getQueryLog(), 'query');
    }

    //
    // Simple delegators
    //

    public function testDelegators(): void
    {
        $schemaQuery = TestSettingsSchemaModel::query();
        $this->assertSame('test_settings_schema', $schemaQuery->getSchemaName());
        $this->assertSame('test_settings_schema_entity_settings', $schemaQuery->getSettingsTable());
        $this->assertSame('test_id', $schemaQuery->getPrimaryKeyName());
        $this->assertTrue($schemaQuery->isSetting('title'));
        $this->assertFalse($schemaQuery->isSetting('parentId'));

        $pureQuery = TestSettingsPureModel::query();
        $this->assertNull($pureQuery->getSchemaName());
        $this->assertSame('test_settings_pure_entity_settings', $pureQuery->getSettingsTable());
        $this->assertSame('test_id', $pureQuery->getPrimaryKeyName());
        $this->assertTrue($pureQuery->isSetting('familyName'));
        $this->assertFalse($pureQuery->isSetting('parent_id'));
    }
}
