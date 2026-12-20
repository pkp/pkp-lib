<?php

/**
 * @file classes/core/SettingsBuilder.php
 *
 * Copyright (c) 2014-2024 Simon Fraser University
 * Copyright (c) 2000-2024 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SettingsBuilder
 *
 * @brief The class that extends Eloquent's builder to support settings tables for Models
 */

namespace PKP\core;

use Closure;
use Illuminate\Contracts\Database\Query\ConditionExpression;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PKP\core\traits\EntityUpdate;
use stdClass;

class SettingsBuilder extends Builder
{
    use EntityUpdate;

    /**
     * The maximum number of IDs to use in a single query
     */
    protected const ID_CHUNK_SIZE = 1000;

    /**
     * The ID of the loaded model that is saved or deleted
     */
    protected ?int $savedModelId = null;

    /**
     * Get the hydrated models without eager loading.
     *
     * @param  array|string  $columns
     *
     * @return \Illuminate\Database\Eloquent\Model[]|static[]
     */
    public function getModels($columns = ['*'])
    {
        $rows = $this->getModelWithSettings($columns);

        $returner = $this->model->hydrate(
            $rows
        )->all();

        return $returner;
    }

    /**
     * Update records in the database, including settings
     *
     * @return int
     */
    public function update(array $values)
    {
        // Separate Model's primary values from settings
        [$settingValues, $primaryValues] = collect($values)->partition(
            fn (mixed $value, string $key) => in_array(Str::camel($key), $this->model->getSettings())
        );

        // Don't update settings if they aren't set
        if ($settingValues->isEmpty()) {
            return parent::update($primaryValues->toArray());
        }

        return DB::transaction(function () use ($settingValues, $primaryValues) {
            // Resolve the models to update before the primary values are updated,
            // as that can change which rows the query matches
            $modelIds = $this->getTargetModelIds();

            // Update the primary values of the resolved models only, as the update statement
            // of some databases ignores the limit, the offset or the order of the query
            if ($primaryValues->isNotEmpty()) {
                $count = 0;
                $primaryAttributes = $primaryValues->all();
                foreach (array_chunk($modelIds, static::ID_CHUNK_SIZE) as $ids) {
                    $count += $this->model->newModelQuery()->whereKey($ids)->update($primaryAttributes);
                }
            }

            $this->updateModelSettings($settingValues, $modelIds);

            return $count ?? count($modelIds);
        });
    }

    /**
     * Update the settings of the given models
     *
     * @param int[] $modelIds
     */
    protected function updateModelSettings(Collection $settingValues, array $modelIds): void
    {
        // FIXME pkp/pkp-lib#10485 Eloquent transforms attributes to snake case, find and override instead of transforming here
        $settingValues = $settingValues->mapWithKeys(
            fn (mixed $value, string $key) => [Str::camel($key) => $value]
        );

        $schema = null;
        if (!$this->getSchemaName()) {

            // Casts are always defined in snake key based column name to cast type
            // Need to convert the snake key based column names to camel case
            $casts = collect($this->model->getCasts())->mapWithKeys(
                fn (string $cast, string $columnName): array => [
                    Str::camel($columnName) => $cast
                ]
            )->toArray();

            foreach ($this->model->getSettings() as $settingName) {

                // If this settings column is not intened to update,
                // no need to set any type for it
                if (!$settingValues->has($settingName)) {
                    continue;
                }

                $schema['properties'][$settingName]['multilingual'] = in_array(
                    $settingName,
                    $this->model->getMultilingualProps()
                );

                if (array_key_exists($settingName, $casts)) {
                    $type = $casts[$settingName];
                } else {
                    $type = 'string';
                    trigger_error(
                        "The setting {$settingName} doesn\'t have a defined type, using {$type} instead",
                        E_USER_WARNING
                    );
                }

                $schema['properties'][$settingName]['type'] = $type;
            }
        }

        $schema = !is_null($schema) ? json_decode(json_encode($schema)) : null;
        foreach ($modelIds as $modelId) {
            $this->updateSettings($settingValues->toArray(), $modelId, $schema);
        }
    }

    /**
     * Insert the given attributes and set the ID on the model.
     * Overrides Builder's method to insert setting values for a models with settings
     *
     * @param  string|null  $sequence
     *
     * @return int
     */
    public function insertGetId(array $values, $sequence = null)
    {
        // Separate Model's primary values from settings
        [$settingValues, $primaryValues] = collect($values)->partition(
            fn (mixed $value, string $key) => in_array(Str::camel($key), $this->model->getSettings())
        );

        // Default to the model's PK column when no sequence is given. Without
        // this, parent falls back to 'id' which breaks on PostgreSQL for any
        // model whose primary key is not literally 'id' (RETURNING "id" →
        // undefined column). Most of the ModelWithSettings consumers use <entity>_id as PK.
        $id = parent::insertGetId(
            $primaryValues->toArray(),
            $sequence ?? $this->model->getKeyName()
        );

        if ($settingValues->isEmpty()) {
            return $id;
        }

        $rows = $this->getSettingRows($settingValues, $id);
        DB::table($this->getSettingsTable())->insert($rows);

        return $id;
    }

    /**
     * Delete model with settings
     */
    public function delete(): int
    {
        // Delete the child settings rows first, then the main row. Child-before-parent
        // is the correct relational-integrity discipline: it works on any schema,
        // cascade or not, and doesn't depend on the FK constraint as a safety net.
        return DB::transaction(function () {
            $targetModelIds = is_null($this->savedModelId) ? $this->getTargetModelIds() : [$this->savedModelId];
            foreach (array_chunk($targetModelIds, static::ID_CHUNK_SIZE) as $modelIds) {
                DB::table($this->getSettingsTable())
                    ->whereIn($this->getPrimaryKeyName(), $modelIds)
                    ->delete();
            }

            $count = 0;
            foreach (array_chunk($targetModelIds, static::ID_CHUNK_SIZE) as $modelIds) {
                $count += DB::table($this->model->getTable())
                    ->whereIn($this->getPrimaryKeyName(), $modelIds)
                    ->delete();
            }

            return $count;
        });
    }

    /**
     * Limit the query to the loaded model that is saved or deleted
     *
     * @see \PKP\core\traits\ModelWithSettings::setKeysForSaveQuery()
     */
    public function whereSavedModel(int $modelId): static
    {
        $this->savedModelId = $modelId;
        return $this->where($this->model->getKeyName(), '=', $modelId);
    }

    /**
     * Add a basic where clause to the query.
     * Overrides Eloquent Builder method to support settings table
     *
     * @param  \Closure|string|array|\Illuminate\Contracts\Database\Query\Expression  $column
     * @param  string  $boolean
     * @param null|mixed $operator
     * @param null|mixed $value
     *
     * @return $this
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        if ($column instanceof ConditionExpression || $column instanceof Closure) {
            return parent::where($column, $operator, $value, $boolean);
        }

        $settings = [];
        $primaryColumn = false;

        // See Illuminate\Database\Query\Builder::where()
        [$value, $operator] = $this->query->prepareValueAndOperator(
            $value,
            $operator,
            func_num_args() === 2
        );

        $modelSettingsList = $this->model->getSettings();

        if (is_string($column)) {
            if (in_array($column, $modelSettingsList)) {
                $settings[$column] = $value;
            } else {
                $primaryColumn = $column;
            }
        }

        if (is_array($column)) {
            $settings = array_intersect($column, $modelSettingsList);
            $primaryColumn = array_diff($column, $modelSettingsList);
        }

        if (empty($settings)) {
            return parent::where($column, $operator, $value, $boolean);
        }

        $where = [];
        foreach ($settings as $settingName => $settingValue) {
            $where = array_merge($where, [
                'setting_name' => $settingName,
                'setting_value' => $settingValue,
            ]);
        }

        $this->query->whereIn(
            $this->model->getKeyName(),
            fn (QueryBuilder $query) =>
            $query->select($this->getPrimaryKeyName())->from($this->getSettingsTable())->where($where, null, null, $boolean)
        );

        if (!empty($primaryColumn)) {
            parent::where($primaryColumn, $operator, $value, $boolean);
        }

        return $this;
    }

    /**
     * Add a "where in" clause to the query.
     * Overrides Illuminate\Database\Query\Builder to support settings in select queries
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string  $column
     * @param  string  $boolean
     * @param  bool  $not
     *
     * @return $this
     */
    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if ($column instanceof Expression || !in_array($column, $this->model->getSettings())) {
            return parent::whereIn($column, $values, $boolean, $not);
        }

        $this->query->whereIn(
            $this->model->getKeyName(),
            fn (QueryBuilder $query) =>
            $query
                ->select($this->getPrimaryKeyName())
                ->from($this->getSettingsTable())
                ->where('setting_name', $column)
                ->whereIn('setting_value', $values, $boolean, $not)
        );

        return $this;
    }

    /**
     * Add a "where not in" clause to the query.
     * Overrides Illuminate\Database\Query\Builder to support settings in select queries
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string  $column
     * @param  mixed  $values
     * @param  string  $boolean
     *
     * @return $this
     */
    public function whereNotIn($column, $values, $boolean = 'and')
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /**
     * Get the IDs of the models the query matches
     *
     * The selected columns are replaced by the primary key of the main table, as they don't have to include it
     * and a joined table can have a column with the same name. A join can also match a model more than once.
     *
     * @throws LogicException if the query has a having clause
     *
     * @return int[]
     */
    protected function getTargetModelIds(): array
    {
        $key = $this->model->getQualifiedKeyName();
        $query = clone $this;

        // The groups can't be resolved to IDs, some databases would return any ID of a group
        if (!empty($this->query->havings)) {
            throw new LogicException('Models with settings cannot be updated or deleted with a having clause');
        }

        // Without a having clause the groups don't change which rows match
        $query->getQuery()->groups = null;
        $query->getQuery()->bindings['groupBy'] = [];

        // The order only matters with a limit or an offset, and it can use an alias of the replaced columns
        if (is_null($this->query->limit) && is_null($this->query->offset)) {
            $query->reorder();
        }

        return $query
            ->select($key)
            ->pluck($key)
            ->map(fn (mixed $id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Whether the columns are a plain list of column names, i.e. not "*", an expression or an alias
     */
    protected function isColumnProjection(array $columns): bool
    {
        return !empty($columns) && collect($columns)->every(
            fn (mixed $column) => is_string($column) && preg_match('/^\w+(\.\w+)?$/', $column)
        );
    }

    /**
     * Whether the selected column is a setting of the model, i.e. not a column of a joined table with the same name
     */
    protected function isSettingColumn(string $column): bool
    {
        $table = Str::contains($column, '.') ? Str::before($column, '.') : $this->model->getTable();

        return $table === $this->model->getTable() && $this->isSetting(Str::afterLast($column, '.'));
    }

    /**
     * @see \PKP\core\traits\EntityUpdate::getSettingsTable()
     */
    public function getSettingsTable(): ?string
    {
        return $this->model->getSettingsTable();
    }

    /**
     * @see \PKP\core\traits\EntityUpdate::getPrimaryKeyName()
     */
    public function getPrimaryKeyName(): string
    {
        return $this->model->getKeyName();
    }

    /**
     * @return bool whether the property is a setting
     */
    public function isSetting(string $settingName): bool
    {
        return in_array($settingName, $this->model->getSettings());
    }

    /**
     * @see \PKP\core\traits\EntityUpdate::getSchemaName()
     */
    public function getSchemaName(): ?string
    {
        return $this->model->getSchemaName();
    }

    /**
     * Checks if setting is multilingual
     */
    public function isMultilingual(string $settingName): bool
    {
        return in_array($settingName, $this->model->getMultilingualProps());
    }

    /*
     * Augment model with data from the settings table
     */
    protected function getModelWithSettings(array|string $columns = ['*']): array
    {
        // First, get all Model columns from the main table
        $primaryKey = $this->model->getKeyName();

        // The columns set with select() take precedence, the same as in the query builder.
        // The columns of get() only filter the attributes, so they don't have to be columns of the main table.
        $selectedColumns = $this->query->columns ?? [];
        $settingColumns = null;
        $rowKey = $primaryKey;

        $query = clone $this->query;
        if ($this->isColumnProjection($selectedColumns)) {
            // Only the columns of the main table can be selected from it,
            // the primary key is needed to attach the settings to the rows
            $columns = array_map(fn (string $column) => Arr::last(explode('.', $column)), $selectedColumns);
            [$settingColumns, $primaryColumns] = collect($selectedColumns)
                ->partition(fn (string $column) => $this->isSettingColumn($column))
                ->map(fn (Collection $columns) => $columns->values());
            $settingColumns = $settingColumns->map(fn (string $column) => Str::afterLast($column, '.'));
            if ($settingColumns->isNotEmpty()) {
                // A selected column of a joined table with the name of the primary key would become the key of the model,
                // and saving the model would write its settings to another model
                $modelKey = $this->model->getQualifiedKeyName();
                foreach ($primaryColumns as $column) {
                    if (Str::afterLast($column, '.') === $primaryKey && $column !== $primaryKey && $column !== $modelKey) {
                        throw new LogicException("Cannot select {$column} with model settings: it would replace the model key {$modelKey}.");
                    }
                }

                $rowKey = 'settings_model_id';
                $primaryColumns->push($modelKey . ' as ' . $rowKey);
            }
            $query->columns = $primaryColumns->all();
        }

        $collection = $query->get();
        if ($collection->isEmpty()) {
            return $collection->all();
        }

        $rows = $collection->all();

        if ($settingColumns?->isEmpty()) {
            foreach ($rows as $row) {
                $this->filterRow($row, $columns);
            }
            return $rows;
        }

        // the main query may return multiple rows per primary key. map settings to all rows sharing the same primary key.
        $ids = array_map(
            fn ($row) => $row->{$rowKey},
            $rows
        );
        $uniqueIds = array_values(array_unique($ids));

        $rowIndexesById = [];
        foreach ($rows as $index => $row) {
            $rowIndexesById[$row->{$rowKey}][] = $index;
        }

        // Don't get the settings that weren't selected
        $settingsQuery = DB::table($this->model->getSettingsTable())->whereIn($primaryKey, $uniqueIds);
        if ($settingColumns) {
            $settingsQuery->whereIn('setting_name', $settingColumns->values()->all());
        }
        $settings = $settingsQuery->get();

        $settings->each(function (stdClass $setting) use (&$rows, $rowIndexesById, $primaryKey) {
            $settingModelId = $setting->{$primaryKey};

            foreach ($rowIndexesById[$settingModelId] as $index) {
                if (isset($setting->locale) && $this->isMultilingual($setting->setting_name)) {
                    $rows[$index]->{$setting->setting_name}[$setting->locale] = $setting->setting_value;
                } else {
                    $rows[$index]->{$setting->setting_name} = $setting->setting_value;
                }
            }
        });

        // Initialize missing multilingual settings props to empty array.
        // Use array_intersect to only target props that are BOTH multilingual AND settings
        // (excludes computed attributes like fullName, displayInitials which are not in the settings table)
        $multilingualSettingsProps = array_intersect(
            $this->model->getMultilingualProps(),
            $this->model->getSettings()
        );
        if (!empty($multilingualSettingsProps)) {
            foreach ($rows as $row) {
                foreach ($multilingualSettingsProps as $prop) {
                    if (!isset($row->{$prop})) {
                        $row->{$prop} = [];
                    }
                }
            }
        }

        // Keep the primary key of the models with selected settings, so they can be saved
        $columns = Arr::wrap($columns);
        if (!in_array('*', $columns) && !in_array($primaryKey, $columns) && collect($columns)->contains(fn (mixed $column) => is_string($column) && $this->isSetting($column))) {
            foreach ($rows as $row) {
                $row->{$primaryKey} = $row->{$rowKey};
            }
            $columns[] = $primaryKey;
        }

        foreach ($rows as $row) {
            $this->filterRow($row, $columns);
        }

        return $rows;
    }

    /**
     * If specific columns are selected to fill the Model with, iterate and filter all, which aren't specified
     */
    protected function filterRow(stdClass $row, string|array $columns = ['*']): void
    {
        if ($columns == ['*']) {
            return;
        }

        $columns = Arr::wrap($columns);

        // TODO : Investigate how to handle the camel to snake case issue. related to pkp/pkp-lib#10485
        $settingColumns = $this->model->getSettings();
        $columns = collect($columns)
            ->map(
                fn (string $column): string => in_array($column, $settingColumns)
                    ? $column
                    : Str::snake($column)
            )
            ->toArray();

        foreach ($row as $property => $value) {
            if (!in_array($property, $columns) && isset($row->{$property})) {
                unset($row->{$property});
            }
        }
    }

    /**
     * Get correspondent rows from a settings table
     */
    protected function getSettingRows(mixed $settingValues, int $id): array
    {
        $rows = [];

        $settingValues->each(function (mixed $settingValue, string $settingName) use ($id, &$rows) {
            $settingName = Str::camel($settingName);
            if ($this->isMultilingual($settingName)) {
                foreach ($settingValue as $locale => $localizedValue) {
                    $rows[] = [
                        $this->getPrimaryKeyName() => $id,
                        'locale' => $locale,
                        'setting_name' => $settingName,
                        'setting_value' => $localizedValue,
                    ];
                }
            } else {
                $rows[] = [
                    $this->getPrimaryKeyName() => $id,
                    'locale' => '',
                    'setting_name' => $settingName,
                    'setting_value' => $settingValue,
                ];
            }
        });

        return $rows;
    }
}
