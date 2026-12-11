<?php

/**
 * @file jobs/statistics/CompileMetricsFromTemporaryRecordsJob.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CompileMetricsFromTemporaryRecordsJob
 *
 * @ingroup jobs
 *
 * @brief Base class for the jobs that delete the metrics of a log file from a metrics table
 *  and compile them again from the log file's temporary records.
 */

namespace PKP\jobs\statistics;

abstract class CompileMetricsFromTemporaryRecordsJob extends UsageStatsJob
{
    /** The log file name */
    protected string $loadId;

}
