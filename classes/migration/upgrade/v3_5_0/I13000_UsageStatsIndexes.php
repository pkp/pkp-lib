<?php

/**
 * @file classes/migration/upgrade/v3_5_0/I13000_UsageStatsIndexes.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class I13000_UsageStatsIndexes
 *
 * @brief Add the indexes the usage stats jobs need on large installations:
 *  - Extend the indexes used to find the unique clicks in the usage stats temporary tables
 *    by the submission and the date. Without them, every row of a visitor (IP + user agent)
 *    is compared with all other rows of that visitor in the context, which takes hours for crawlers.
 *  - Extend the index used to find the double clicks by the date, for the same reason.
 *  - Index the date of the metrics tables and the month of the monthly metrics tables.
 *    Without them, deleting a day or compiling a month reads the whole table.
 *    Creating them can take several minutes on installations with many usage stats.
 */

namespace PKP\migration\upgrade\v3_5_0;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PKP\install\DowngradeNotSupportedException;
use PKP\migration\Migration;

class I13000_UsageStatsIndexes extends Migration
{
    /** Temporary table name => index prefix */
    protected array $uniqueClicksTables = [
        'usage_stats_unique_item_investigations_temporary_records' => 'usii',
        'usage_stats_unique_item_requests_temporary_records' => 'usir',
    ];

    /** Metrics table name => [column, index name] */
    protected array $metricsTables = [
        'metrics_context' => ['date', 'metrics_context_date'],
        'metrics_submission' => ['date', 'ms_date'],
        'metrics_counter_submission_daily' => ['date', 'msd_date'],
        'metrics_counter_submission_institution_daily' => ['date', 'msid_date'],
        'metrics_submission_geo_daily' => ['date', 'msgd_date'],
        'metrics_counter_submission_monthly' => ['month', 'msm_month'],
        'metrics_counter_submission_institution_monthly' => ['month', 'msim_month'],
        'metrics_submission_geo_monthly' => ['month', 'msgm_month'],
        // Application specific tables
        'metrics_issue' => ['date', 'metrics_issue_date'],
        'metrics_series' => ['date', 'metrics_series_date'],
    ];

    public function up(): void
    {
        foreach ($this->uniqueClicksTables as $tableName => $prefix) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $prefix) {
                if (Schema::hasIndex($tableName, "{$prefix}_load_id_context_id_ip_ua")) {
                    $table->dropIndex("{$prefix}_load_id_context_id_ip_ua");
                }
                if (!Schema::hasIndex($tableName, "{$prefix}_load_id_context_id_ip_ua_submission_id_date")) {
                    $table->index(['load_id', 'context_id', 'ip', 'user_agent', 'submission_id', 'date'], "{$prefix}_load_id_context_id_ip_ua_submission_id_date");
                }
            });
        }

        Schema::table('usage_stats_total_temporary_records', function (Blueprint $table) {
            if (Schema::hasIndex('usage_stats_total_temporary_records', 'ust_load_id_context_id_ip_ua_url')) {
                $table->dropIndex('ust_load_id_context_id_ip_ua_url');
            }
            if (!Schema::hasIndex('usage_stats_total_temporary_records', 'ust_load_id_context_id_ip_ua_url_date')) {
                $table->index(['load_id', 'context_id', 'ip', 'user_agent', 'canonical_url', 'date'], 'ust_load_id_context_id_ip_ua_url_date');
            }
        });

        foreach ($this->metricsTables as $tableName => [$column, $indexName]) {
            if (!Schema::hasTable($tableName) || Schema::hasIndex($tableName, $indexName)) {
                continue;
            }
            Schema::table($tableName, fn (Blueprint $table) => $table->index([$column], $indexName));
        }
    }

    public function down(): void
    {
        throw new DowngradeNotSupportedException();
    }
}
