<?php

/**
 * @file jobs/statistics/CompileMonthlyMetrics.php
 *
 * Copyright (c) 2022 Simon Fraser University
 * Copyright (c) 2022 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CompileMonthlyMetrics
 *
 * @ingroup jobs
 *
 * @brief Compile and store monthly usage stats from the daily records.
 */

namespace PKP\jobs\statistics;

use PKP\site\Site;

class CompileMonthlyMetrics extends UsageStatsJob
{
    /**
     * The month the usage metrics should be aggregated by, in format YYYYMM.
     */
    protected string $month;

    /** @deprecated 3.5 Not used any more, kept for the jobs queued before the update */
    protected ?Site $site = null;

    /**
     * Create a new job instance.
     *
     * @param string $month In format YYYYMM
     */
    public function __construct(string $month, ?Site $site = null)
    {
        parent::__construct();
        $this->month = $month;
        $this->site = $site;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // The daily metrics are deleted by DeleteCompiledDailyMetrics, only once they are compiled here
        app()->get('geoStats')->compileMonthlyMetrics($this->month);
        app()->get('sushiStats')->compileMonthlyMetrics($this->month);
    }
}
