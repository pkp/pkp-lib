<?php

declare(strict_types=1);

/**
 * @file classes/job/repositories/Job.php
 *
 * Copyright (c) 2014-2022 Simon Fraser University
 * Copyright (c) 2000-2022 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Job
 *
 * @brief Job Repository
 */

namespace PKP\job\repositories;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use PKP\job\models\Job as PKPJobModel;
use PKP\job\resources\CLIJobResource;
use PKP\job\resources\HttpJobResource;
use PKP\jobs\statistics\UsageStatsJob;

class Job extends BaseRepository
{
    public function __construct(PKPJobModel $model)
    {
        $this->model = $model;
    }

    public function total(): int
    {
        return $this->model
            ->nonEmptyQueue()
            ->nonReserved()
            ->count();
    }

    /**
     * Is a usage stats job in the queue, waiting or running.
     * A job chain is in the queue as its current job, the remaining jobs are stored in its payload.
     * Only the jobs of a jobs\statistics namespace are read from the database, the queue can hold many other jobs.
     */
    public function hasUsageStatsJobs(): bool
    {
        // As in the JSON payload, with escaped backslashes. An explicit escape character makes the backslash an ordinary one in LIKE:
        // its default escape character, the backslash, is none in MySQL with NO_BACKSLASH_ESCAPES.
        $namespace = trim(json_encode('\\jobs\\statistics\\'), '"');
        return $this->model
            ->newQuery()
            ->whereRaw("payload LIKE ? ESCAPE '!'", ['%' . $namespace . '%'])
            ->lazyById()
            ->contains(fn (PKPJobModel $job) => is_a($job->payload['displayName'] ?? '', UsageStatsJob::class, true));
    }

    public function showJobs(): LengthAwarePaginator
    {
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $sanitizedPage = $currentPage - 1;
        $offsetRows = $this->perPage * $sanitizedPage;

        $query = $this->model
            ->nonEmptyQueue()
            ->nonReserved();

        $total = $query->count();

        $data = $query
            ->skip($offsetRows)
            ->take($this->perPage)
            ->get();

        return new LengthAwarePaginator(
            $this->getOutput($data),
            $total,
            $this->perPage
        );
    }

    protected function getOutput(Collection $data)
    {
        if ($this->outputFormat == self::OUTPUT_CLI) {
            return CLIJobResource::collection($data);
        }

        return HttpJobResource::collection($data);
    }
}
