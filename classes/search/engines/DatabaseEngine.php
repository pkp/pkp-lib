<?php

/**
 * @file classes/search/engines/DatabaseEngine.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief Laravel Scout driver for database fulltext search
 */

namespace PKP\search\engines;

use APP\core\Application;
use APP\facades\Repo;
use APP\publication\enums\VersionStage;
use Illuminate\Database\Query\Builder as DatabaseBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\Builder as SearchBuilder;
use Laravel\Scout\Engines\Engine as ScoutEngine;
use PKP\config\Config;
use PKP\context\Context;
use PKP\controlledVocab\ControlledVocab;
use PKP\facades\Locale;
use PKP\identity\Identity;
use PKP\peerReview\enums\OpenReviewStatus;
use PKP\publication\PKPPublication;
use PKP\submission\PKPSubmission;
use PKP\submission\reviewAssignment\DAO as ReviewAssignmentDAO;
use PKP\submission\reviewAssignment\ReviewAssignment;

class DatabaseEngine extends ScoutEngine
{
    public const MINIMUM_DATA_LENGTH = 4096;

    protected function getIndexName(): string
    {
        return Config::getVar('search', 'search_index_name', 'submissions');
    }

    public function update($models)
    {
        // Clear out any related entries before updating the index.
        $this->delete($models);

        $models->each(function ($submission) {
            dispatch(new \PKP\jobs\submissions\UpdateSubmissionSearchJob($submission->getId()));
        });
    }

    public function delete($models)
    {
        DB::table('submissions_fulltext')
            ->whereIn('submission_id', $models->map(fn (PKPSubmission $s) => $s->getId()))
            ->delete();
    }

    protected function buildQuery(SearchBuilder $builder): DatabaseBuilder
    {
        // Handle "where" conditions
        $contextId = $publishedFrom = $publishedTo = null;
        foreach ($builder->wheres as $field => $value) {
            $$field = match($field) {
                'contextId' => (int) $value,
                'publishedFrom', 'publishedTo' => $value ? new \Carbon\Carbon($value) : null,
                'author', 'title', 'abstract', 'body' => (string) $value,
            };
        };

        // Handle "whereIn" conditions
        $sectionIds = $categoryIds = $keywords = $subjects = $funders = $peerReviewStatuses = $versionStages = null;
        foreach ($builder->whereIns as $field => $list) {
            $$field = match($field) {
                'sectionIds', 'categoryIds', 'keywords', 'subjects', 'funders', 'reviewers', 'peerReviewStatuses', 'versionStages' => is_null($list) ? null : (array) $list,
            };
        };

        // Only the first reviewer keyword is applied (OpenSearch supports several).
        $reviewer = is_array($reviewers)
            ? (array_values(array_filter($reviewers, fn ($v) => is_string($v) && $v !== ''))[0] ?? null)
            : null;

        // Only the first funder is applied (OpenSearch supports several).
        $funder = is_array($funders)
            ? (array_values(array_filter($funders, fn ($v) => is_string($v) && $v !== ''))[0] ?? null)
            : null;

        // Handle options
        foreach ($builder->options as $option => &$value) {
            switch ($option) {
                default: throw new \Exception("Unsupported options {$option}!");
            }
        };

        // Handle ordering
        switch (count((array) $builder->orders)) {
            case 0: $orderBy = $orderDirection = null;
                break;
            case 1:
                $order = $builder->orders[0];
                switch ($order['column']) {
                    case 'datePublished':
                    case 'title':
                        $orderBy = $order['column'];
                        $orderDirection = $order['direction'];
                        break;
                    case 'featured': // OMP only
                        if ($applicationName = Application::get()->getName() != 'omp') {
                            throw new \Exception("Features not supported in {$applicationName}!");
                        }
                        $orderBy = 'feature';
                        $orderDirection = $order['direction'];
                        break;
                    default: throw new \Exception('Order-by "' . $order['column'] . '" not supported by DatabaseEngine!');
                }
                break;
            default: throw new \Exception('Only a single order condition is accepted by DatabaseEngine!');
        }

        return DB::table('submissions_fulltext AS ft')
            ->join('submissions AS s', 'ft.submission_id', 's.submission_id')
            ->when($contextId, fn (DatabaseBuilder $q) => $q->where('context_id', $contextId))
            ->whereIn('s.submission_id', DB::table('publications')->where('status', PKPPublication::STATUS_PUBLISHED)->select('submission_id'))
            // Reuse Collector::filterByFunder as a subquery (no PHP ID materialization).
            ->when(
                $funder,
                function (DatabaseBuilder $q) use ($funder, $contextId) {
                    $collector = Repo::submission()->getCollector()
                        ->filterByFunder($funder)
                        ->filterByContextIds(
                            $contextId
                                ? [$contextId]
                                : [Application::SITE_CONTEXT_ID_ALL]
                        );
                    $q->whereIn(
                        's.submission_id',
                        $collector->getQueryBuilder()
                            ->select('s.submission_id')
                    );
                }
            )
            ->when(!empty($reviewer), fn ($q) => $q->whereIn(
                's.submission_id',
                DB::table('review_assignments AS ra')
                    ->select('ra.submission_id')
                    ->join('submissions AS ras', 'ras.submission_id', 'ra.submission_id')
                    ->where('ras.context_id', $contextId)
                    ->whereNotNull('ra.date_considered')
                    ->where('ra.review_method', ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN)
                    ->where('ra.is_review_publicly_visible', 1)
                    ->join('users AS u', 'u.user_id', 'ra.reviewer_id')
                    ->join('user_settings AS us', 'u.user_id', 'us.user_id')
                    ->whereIn('us.setting_name', [Identity::IDENTITY_SETTING_GIVENNAME, Identity::IDENTITY_SETTING_FAMILYNAME, 'affiliation'])
                    ->where('us.setting_value', 'like', '%' . addcslashes($reviewer, '%_') . '%')
            ))
            // Version stage of the current (latest published) version
            ->when(is_array($versionStages), fn ($q) => $q->whereIn(
                's.current_publication_id',
                DB::table('publications')->whereIn('version_stage', $versionStages)->select('publication_id')
            ))
            ->when(is_array($peerReviewStatuses), fn ($q) => $q->where(
                fn ($q) => $this->filterByPeerReviewStatuses($q, $peerReviewStatuses)
            ))
            ->when($publishedFrom || $publishedTo || is_array($sectionIds) || is_array($categoryIds) || is_array($keywords) || is_array($subjects), fn ($q) => $q->whereExists(
                fn ($q) => $q->selectRaw(1)
                    ->from('publications AS p')
                    ->whereColumn('p.submission_id', 's.submission_id')
                    ->where('p.status', PKPPublication::STATUS_PUBLISHED)
                    ->when($publishedFrom, fn ($q) => $q->whereDate('p.date_published', '>=', $publishedFrom))
                    ->when($publishedTo, fn ($q) => $q->whereDate('p.date_published', '<', $publishedTo))
                    ->when(is_array($sectionIds), fn ($q) => $q->whereIn('p.section_id', $sectionIds))
                    ->when(is_array($categoryIds), fn ($q) => $q->whereIn(
                        'p.publication_id',
                        DB::table('publication_categories')->whereIn('category_id', $categoryIds)->select('publication_id')
                    ))
                    ->when(is_array($keywords), function ($q) use ($keywords) {
                        foreach ($keywords as $keyword) {
                            $q->whereExists(function (DatabaseBuilder $query) use ($keyword) {
                                $query->select(DB::raw(1))
                                    ->from('controlled_vocabs AS cv')
                                    ->join('controlled_vocab_entries AS cve', 'cv.controlled_vocab_id', 'cve.controlled_vocab_id')
                                    ->join('controlled_vocab_entry_settings AS cves', 'cve.controlled_vocab_entry_id', 'cves.controlled_vocab_entry_id')
                                    ->where('cv.assoc_type', Application::ASSOC_TYPE_PUBLICATION)
                                    ->whereColumn('cv.assoc_id', 'p.publication_id')
                                    ->where('cv.symbolic', ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_KEYWORD)
                                    ->where('cves.setting_value', $keyword)
                                    ->whereIn('cves.setting_name', ['name', 'identifier']);
                            });
                        }
                    })
                    ->when(is_array($subjects), function ($q) use ($subjects) {
                        foreach ($subjects as $subject) {
                            $q->whereExists(function (DatabaseBuilder $query) use ($subject) {
                                $query->select(DB::raw(1))
                                    ->from('controlled_vocabs AS cv')
                                    ->join('controlled_vocab_entries AS cve', 'cv.controlled_vocab_id', 'cve.controlled_vocab_id')
                                    ->join('controlled_vocab_entry_settings AS cves', 'cve.controlled_vocab_entry_id', 'cves.controlled_vocab_entry_id')
                                    ->where('cv.assoc_type', Application::ASSOC_TYPE_PUBLICATION)
                                    ->whereColumn('cv.assoc_id', 'p.publication_id')
                                    ->where('cv.symbolic', ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_SUBJECT)
                                    ->where('cves.setting_value', $subject)
                                    ->whereIn('cves.setting_name', ['name', 'identifier']);
                            });
                        }
                    })
            ))
            ->when($orderBy == 'datePublished', function ($q) use ($orderBy, $orderDirection) {
                $q->leftJoin('publications AS cp', 's.current_publication_id', 'cp.publication_id')
                    ->orderBy('cp.date_published', $orderDirection);
            })
            ->when($orderBy == 'feature', function ($q) {
                $q->leftJoin('features as f', 's.submission_id', 'f.submission_id')
                    ->orderByRaw('COALESCE(MAX(f.seq), 999999)'); // MySQL and PostgreSQL don't agree on ORDER BY with NULLs
            })
            ->when($orderBy == 'title', function ($q) use ($orderBy, $orderDirection) {
                $q->leftJoin(
                    'publication_settings AS title_current',
                    fn (JoinClause $j) =>
                    $j->on('s.current_publication_id', '=', 'title_current.publication_id')
                        ->where('title_current.setting_name', '=', 'title')
                        ->where('title_current.locale', '=', Locale::getLocale())
                )
                    ->orderBy($q->raw('MIN(title_current.setting_value)'), $orderDirection);
            })
            ->when($builder->query, fn ($q) => $q->whereFullText(['title', 'abstract', 'body', 'authors'], $builder->query))
            ->when(!empty($title), fn ($q) => $q->whereFullText(['title'], $title))
            ->when(!empty($abstract), fn ($q) => $q->whereFullText(['abstract'], $abstract))
            ->when(!empty($author), fn ($q) => $q->whereFullText(['authors'], $author))
            ->when(!empty($body), fn ($q) => $q->whereFullText(['body'], $body))
            ->groupBy('s.submission_id');
    }

    /**
     * Restrict the query to submissions with one of the given public review statuses.
     *
     * SQL equivalent of OpenReviewSubmissionData::reviewStatus() (keep them in step), based on
     * the review rounds of the submission's versions and the publicly visible reviews that a reviewer accepted:
     * - rounds that count: rounds of published versions with such a review, and (when the submission has a
     *   published PMUR) rounds of PMUR versions even without one; VoR rounds do not count then
     * - not started: no counted round has such a review yet
     * - complete: every counted round is complete, i.e. all its reviews are completed and confirmed by an editor
     *   or the context's minimum number of such reviews is met; or a VoR is published and review has started
     * - in progress: review has started, but is not complete
     *
     * @param string[] $statuses OpenReviewStatus values; unknown values match nothing
     */
    protected function filterByPeerReviewStatuses(DatabaseBuilder $q, array $statuses): void
    {
        $statuses = array_filter(array_map(fn ($status) => OpenReviewStatus::tryFrom((string) $status), $statuses));
        if (empty($statuses)) {
            $q->whereRaw('1 = 0'); // Only unknown statuses were requested
            return;
        }

        $pmurStage = VersionStage::tryFrom('PMUR'); // OPS has no PMUR
        $finalStage = VersionStage::finalVersionStage();

        // Publicly visible, accepted reviews in the review round with the alias $round
        $reviewsOf = fn (string $round, string $alias = 'pra') => fn (DatabaseBuilder $q) => $q->from("review_assignments AS {$alias}")
            ->whereColumn("{$alias}.review_round_id", "{$round}.review_round_id")
            ->where("{$alias}.is_review_publicly_visible", 1)
            ->whereNotNull("{$alias}.date_confirmed")
            ->where("{$alias}.declined", '<>', 1)
            ->where("{$alias}.cancelled", '<>', 1);
        // ... which are not completed and confirmed by an editor yet
        $unfinishedReviewsOf = fn (string $round) => fn (DatabaseBuilder $q) => $reviewsOf($round)($q)->where(
            fn ($q) => $q->whereNull('pra.date_completed')->orWhere(fn ($q) => ReviewAssignmentDAO::whereConfirmedByEditor($q, 'pra', false))
        );
        // ... which are completed and confirmed by an editor
        $finishedReviewsOf = fn (string $round) => fn (DatabaseBuilder $q) => ReviewAssignmentDAO::whereConfirmedByEditor(
            $reviewsOf($round)($q)->whereNotNull('pra.date_completed'),
            'pra'
        );

        // The submission has a published version at the given stage
        $hasPublished = fn (VersionStage $stage) => fn (DatabaseBuilder $q) => $q->from('publications AS hp')
            ->whereColumn('hp.submission_id', 's.submission_id')
            ->where('hp.status', PKPPublication::STATUS_PUBLISHED)
            ->where('hp.version_stage', $stage->value);

        // Review rounds that count towards the status of the submission, with the alias 'cr'
        $countedRounds = fn (DatabaseBuilder $q) => $q->from('review_rounds AS cr')
            ->join('publications AS cp', 'cp.publication_id', 'cr.publication_id')
            ->whereColumn('cr.submission_id', 's.submission_id')
            ->where(fn ($q) => $q->where('cp.version_stage', '<>', $finalStage->value)->orWhereNull('cp.version_stage')
                ->orWhere(fn ($q) => $pmurStage ? $q->whereNotExists($hasPublished($pmurStage)) : $q))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('cp.status', PKPPublication::STATUS_PUBLISHED)->whereExists($reviewsOf('cr')))
                ->when($pmurStage, fn ($q) => $q->orWhere(
                    fn ($q) => $q->where('cp.version_stage', $pmurStage->value)->whereExists($hasPublished($pmurStage))
                )));
        $startedRounds = fn (DatabaseBuilder $q) => $countedRounds($q)->whereExists($reviewsOf('cr'));

        // The minimum number of reviews that completes a round is configured per context (0: none)
        $minimumReviews = collect(Application::get()->getContextDAO()->getAll()->toIterator())
            ->mapWithKeys(fn ($context) => [$context->getId() => $context->getNumReviewsPerSubmission()])
            ->filter(fn (int $minimum) => $minimum > Context::REVIEWS_DEFAULT_COUNT);
        $meetsMinimum = fn (DatabaseBuilder $q) => $minimumReviews->isEmpty()
            ? $q->whereRaw('1 = 0')
            : $q->where(function ($q) use ($minimumReviews, $finishedReviewsOf) {
                foreach ($minimumReviews as $contextId => $minimum) {
                    $q->orWhere(fn ($q) => $q->where('s.context_id', $contextId)->where(
                        fn ($q) => $finishedReviewsOf('cr')($q->selectRaw('COUNT(*)')),
                        '>=',
                        $minimum
                    ));
                }
            });

        // A counted round is incomplete when it has no review, or unfinished ones and the minimum is not met
        $incompleteRounds = fn (DatabaseBuilder $q) => $countedRounds($q)->where(
            fn ($q) => $q->whereNotExists($reviewsOf('cr'))->orWhere(
                fn ($q) => $q->whereExists($unfinishedReviewsOf('cr'))->whereNot($meetsMinimum)
            )
        );

        $isStarted = fn (DatabaseBuilder $q) => $q->whereExists($startedRounds);
        $isComplete = fn (DatabaseBuilder $q) => $q->whereExists($startedRounds)->where(
            fn ($q) => $q->whereExists($hasPublished($finalStage))->orWhereNotExists($incompleteRounds)
        );

        foreach ($statuses as $status) {
            match ($status) {
                OpenReviewStatus::NotStarted => $q->orWhereNot($isStarted),
                OpenReviewStatus::InProgress => $q->orWhere(fn ($q) => $isStarted($q)->whereNot($isComplete)),
                OpenReviewStatus::Complete => $q->orWhere($isComplete),
            };
        }
    }

    public function search(SearchBuilder $builder): array
    {
        $query = $this->buildQuery($builder);
        $results = $query->pluck('s.submission_id');
        return [
            'results' => $results,
            'total' => $results->count()
        ];
    }

    public function paginate(SearchBuilder $builder, $perPage, $page): LengthAwarePaginator
    {
        return $this->buildQuery($builder)
            ->select(['s.submission_id AS submissionId'])
            ->paginate($perPage, ['submissionId'], 'submissions', $page);
    }

    public function mapIds($results)
    {
        throw new \BadMethodCallException('Unimplemented function.');
    }

    public function lazyMap(SearchBuilder $builder, $results, $model)
    {
        throw new \BadMethodCallException('Unimplemented function.');
    }

    public function map(SearchBuilder $builder, $results, $model)
    {
        return $results;
    }

    public function getTotalCount($results)
    {
        if ($results instanceof LengthAwarePaginator) {
            return $results->total();
        }
        return $results['total'];
    }

    public function createIndex($name, array $options = [])
    {
    }

    public function deleteIndex($name)
    {
    }

    public function flush($model)
    {
        DB::table('submissions_fulltext')->truncate();
    }
}
