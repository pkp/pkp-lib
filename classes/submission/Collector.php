<?php

/**
 * @file classes/submission/Collector.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Collector
 *
 * @brief A helper class to configure a Query Builder to get a collection of submissions
 */

namespace PKP\submission;

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Collector as AppCollector;
use APP\submission\Submission;
use Exception;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use PKP\controlledVocab\ControlledVocab;
use PKP\core\Core;
use PKP\core\interfaces\CollectorInterface;
use PKP\doi\Doi;
use PKP\facades\Locale;
use PKP\identity\Identity;
use PKP\plugins\Hook;
use PKP\publication\PublicationCategory;
use PKP\security\Role;
use PKP\submission\reviewAssignment\DAO as ReviewAssignmentsDAO;
use PKP\submission\reviewRound\ReviewRound;

/**
 * @template T of Submission
 */
abstract class Collector implements CollectorInterface, ViewsCount
{
    public const ORDERBY_DATE_PUBLISHED = 'datePublished';
    public const ORDERBY_DATE_SUBMITTED = 'dateSubmitted';
    public const ORDERBY_ID = 'id';
    public const ORDERBY_LAST_ACTIVITY = 'lastActivity';
    public const ORDERBY_LAST_MODIFIED = 'lastModified';
    public const ORDERBY_SEQUENCE = 'sequence';
    public const ORDERBY_TITLE = 'title';
    public const ORDER_DIR_ASC = 'ASC';
    public const ORDER_DIR_DESC = 'DESC';

    public DAO $dao;
    public ?array $categoryIds = null;
    public ?string $funderValue = null;
    public ?array $contextIds = null;
    public ?array $submissionIds = null;
    public ?int $count = null;
    public ?int $daysInactive = null;
    public ?string $dateSubmittedStart = null;
    public ?string $dateSubmittedEnd = null;
    public bool $isIncomplete = false;
    public bool $isOverdue = false;
    public ?int $offset = null;
    public string $orderBy = self::ORDERBY_DATE_SUBMITTED;
    public string $orderDirection = 'DESC';
    public ?string $searchPhrase = null;
    public ?int $maxSearchKeywords = null;
    public ?array $statuses = null;
    public ?array $currentPublicationStatuses = null;
    public ?array $stageIds = null;
    public ?array $doiStatuses = null;
    public ?bool $hasDois = null;
    public ?bool $onDoiPage = null;
    public ?bool $inEditingOrPublished = null;
    public ?array $excludeIds = null;
    public bool $isUnassigned = false;

    /** @var array Which DOI types should be considered when checking if a submission has DOIs set */
    public array $enabledDoiTypes = [];

    /**  */
    public ?array $assignedTo = null;
    public ?array $assignedWithRoles = null;

    public array|int|null $isReviewedBy = null;
    public ?int $numReviewsConfirmedLimit = null;
    public ?bool $awaitingReviews = null;
    public ?bool $reviewsSubmitted = null;
    public ?bool $reviewsOverdue = null;
    public ?bool $revisionsRequested = null;
    public ?bool $revisionsSubmitted = null;
    public ?array $reviewIds = null;

    public function __construct(DAO $dao)
    {
        $this->dao = $dao;
    }

    public function getCount(): int
    {
        return $this->dao->getCount($this);
    }

    /**
     * @return Collection<int,int>
     */
    public function getIds(): Collection
    {
        return $this->dao->getIds($this);
    }

    /** @copydoc DAO::getBestIds() */
    public function getBestIds(): Collection
    {
        return $this->dao->getBestIds($this);
    }

    /**
     * @copydoc DAO::getMany()
     *
     * @return LazyCollection<int,T>
     */
    public function getMany(): LazyCollection
    {
        return $this->dao->getMany($this);
    }

    /**
     * Limit results to submissions in these contexts
     */
    public function filterByContextIds(?array $contextIds): AppCollector
    {
        $this->contextIds = $contextIds;
        return $this;
    }

    /**
     * Limit results by submissions assigned to these categories
     */
    public function filterByCategoryIds(?array $categoryIds): AppCollector
    {
        $this->categoryIds = $categoryIds;
        return $this;
    }

    /**
     * Limit results to submissions with a funder matching this facet value.
     *
     * $funderValue must be either a funder's `ror`, or a funder name (any case), matching a
     * `value` from \PKP\funder\Repository::getUniqueFunderNames().
     */
    public function filterByFunder(?string $funderValue): AppCollector
    {
        $this->funderValue = $funderValue;
        return $this;
    }

    /**
     * Limit results to submissions that contain any pub objects (e.g. publication and galley) with these statuses
     *
     * @param array|null $statuses One or more of DOI::STATUS_* constants
     *
     */
    public function filterByDoiStatuses(?array $statuses): AppCollector
    {
        $this->doiStatuses = $statuses;

        return $this;
    }

    /**
     * Limit results to submissions that do/don't have any DOIs assign to their sub objects
     *
     * @param array|null $enabledDoiTypes TYPE_* constants to consider when checking submission has DOIs
     */
    public function filterByHasDois(?bool $hasDois, ?array $enabledDoiTypes = null): AppCollector
    {
        $this->hasDois = $hasDois;
        $this->enabledDoiTypes = $enabledDoiTypes === null ? [Repo::doi()::TYPE_PUBLICATION] : $enabledDoiTypes;
        return $this;
    }

    /**
     * Limit results to submissions that should be listed on the DOI management page
     *
     * @param array|null $enabledDoiTypes TYPE_* constants to consider when checking submission is on the DOI management page
     */
    public function filterByOnDoiPage(?bool $onDoiPage, ?array $enabledDoiTypes): AppCollector
    {
        $this->onDoiPage = $onDoiPage;
        $this->enabledDoiTypes = $enabledDoiTypes;
        return $this;
    }

    /**
     * Limit DOI management page results to submissions in the copyediting or production stage, or with a published publication
     */
    public function filterByInEditingOrPublished(?bool $inEditingOrPublished): AppCollector
    {
        $this->inEditingOrPublished = $inEditingOrPublished;
        return $this;
    }

    /**
     * Limit results by submissions with these statuses
     *
     * @see \PKP\submissions\PKPSubmission::STATUS_
     */
    public function filterByStatus(?array $statuses): AppCollector
    {
        $this->statuses = $statuses;
        return $this;
    }

    /**
     * Limit results by submissions having a current publication with these statuses
     *
     * @see \PKP\publication\PKPPublication::STATUS_
     */
    public function filterByCurrentPublicationStatus(?array $statuses): AppCollector
    {
        $this->currentPublicationStatuses = $statuses;
        return $this;
    }

    /**
     * Limit results by submissions in these workflow stage ids
     */
    public function filterByStageIds(?array $stageIds): AppCollector
    {
        $this->stageIds = $stageIds;
        return $this;
    }

    /**
     * Limit results to incomplete submissions
     *
     * Submissions are incomplete when the author has begun to enter
     * details about their submission but not yet submitted it.
     */
    public function filterByIncomplete(bool $isIncomplete): AppCollector
    {
        $this->isIncomplete = $isIncomplete;
        return $this;
    }
    /**
     * Limit results to unassigned submissions
     *
     */
    public function filterByisUnassigned(bool $isUnassigned): AppCollector
    {
        $this->isUnassigned = $isUnassigned;
        return $this;
    }

    /**
     * Limit results to submissions with overdue tasks
     */
    public function filterByOverdue(bool $isOverdue): AppCollector
    {
        $this->isOverdue = $isOverdue;
        return $this;
    }

    /**
     * Limit results to submissions submitted within a date range
     *
     * @param ?string $start The first day of the range, YYYY-MM-DD, or null for no start
     * @param ?string $end The last day of the range, YYYY-MM-DD, or null for no end
     */
    public function filterByDateSubmitted(?string $start, ?string $end): AppCollector
    {
        $this->dateSubmittedStart = $start;
        $this->dateSubmittedEnd = $end;
        return $this;
    }

    /**
     *  Limit results to submission with no activity for X days
     */
    public function filterByDaysInactive(?int $daysInactive): AppCollector
    {
        $this->daysInactive = $daysInactive;
        return $this;
    }

    /**
     * Limit results by the number of confirmed review assignments
     * Returns submissions with the number of confirmed reviews less than this number in the active round
     */
    public function filterByNumReviewsConfirmedLimit(?int $numReviewsConfirmedLimit): AppCollector
    {
        $this->numReviewsConfirmedLimit = $numReviewsConfirmedLimit;
        return $this;
    }

    /**
     * Limit results by submission in the review stage having completed review assignments
     */
    public function filterByReviewsSubmitted(?bool $hasSubmittedReviews): AppCollector
    {
        $this->reviewsSubmitted = $hasSubmittedReviews;
        return $this;
    }

    /**
     * Limit results by submissions in the review stage with overdue review assignments
     */
    public function filterByReviewsOverdue(?bool $reviewsOverdue): AppCollector
    {
        $this->reviewsOverdue = $reviewsOverdue;
        return $this;
    }

    /**
     * Limit results by submissions in the review stage with review requests which hasn't been yet considered and pending review assignments
     */
    public function filterByAwaitingReviews(?bool $hasAwaitingReviews): AppCollector
    {
        $this->awaitingReviews = $hasAwaitingReviews;
        return $this;
    }

    /**
     * Filter results by submissions in the review stage where revisions are requested from the author
     */
    public function filterByRevisionsRequested(?bool $revisionsRequested): AppCollector
    {
        $this->revisionsRequested = $revisionsRequested;
        return $this;
    }

    /**
     * Limit results by submissions in the review stage where revisions are submitted by the author
     * and editor response is required
     */
    public function filterByRevisionsSubmitted(?bool $revisionsSubmitted): AppCollector
    {
        $this->revisionsSubmitted = $revisionsSubmitted;
        return $this;
    }

    /**
     * Limit results to only submissions with the specified IDs
     *
     * @param ?int[] $submissionIds Submission IDs
     */
    public function filterBySubmissionIds(?array $submissionIds): static
    {
        $this->submissionIds = $submissionIds;
        return $this;
    }

    /**
     * Limit results to submissions assigned to these users
     *
     * @param int[] $assignedTo An array of user IDs
     * @param ?int[] $withRoles An array of user IDs
     */
    public function assignedTo(array $assignedTo, ?array $withRoles = null): AppCollector
    {
        $this->assignedTo = $assignedTo;

        if (is_array($withRoles) && !empty($withRoles)) {
            $this->assignedWithRoles = $withRoles;
        }

        return $this;
    }

    /**
     * Limit results to submissions currently being reviewed by this users
     *
     * @param int|array|null $isReviewedBy An array of user IDs
     */
    public function isReviewedBy(int|array|null $isReviewedBy): AppCollector
    {
        $this->isReviewedBy = $isReviewedBy;
        return $this;
    }

    /**
     * Limit results by submissions with specific review assignment IDs
     *
     * @param array|null $reviewIds An array of review assignment IDs
     */
    public function filterByReviewIds(?array $reviewIds): AppCollector
    {
        $this->reviewIds = $reviewIds;
        return $this;
    }

    /**
     * Limit results to submissions matching this search query
     */
    public function searchPhrase(?string $phrase, ?int $maxSearchKeywords = null): AppCollector
    {
        $this->searchPhrase = $phrase;
        $this->maxSearchKeywords = $maxSearchKeywords;
        return $this;
    }

    /**
     * Ensure the given submission IDs are not included
     */
    public function excludeIds(?array $ids): AppCollector
    {
        $this->excludeIds = $ids;
        return $this;
    }

    /**
     * Limit the number of objects retrieved
     */
    public function limit(?int $count): AppCollector
    {
        $this->count = $count;
        return $this;
    }

    /**
     * Offset the number of objects retrieved, for example to
     * retrieve the second page of contents
     */
    public function offset(?int $offset): AppCollector
    {
        $this->offset = $offset;
        return $this;
    }

    /**
     * Order the results
     * Results are ordered by the date submitted by default.
     *
     * @param string $sorter One of the self::ORDERBY_ constants
     * @param string $direction One of the self::ORDER_DIR_ constants
     */
    public function orderBy(string $sorter, string $direction = self::ORDER_DIR_DESC): AppCollector
    {
        $this->orderBy = $sorter;
        $this->orderDirection = $direction;
        return $this;
    }

    /**
     * Add APP-specific filtering methods for submission sub objects DOI statuses
     *
     * @hook Submission::Collector [[&$q, $this]]
     */
    abstract protected function addDoiStatusFilterToQuery(Builder $q);

    /**
     * Add APP-specific filtering methods for checking if submission sub objects have DOIs assigned
     *
     * @hook Submission::Collector [[&$q, $this]]
     */
    abstract protected function addHasDoisFilterToQuery(Builder $q);

    /**
     * Add APP-specific filtering methods for checking if submission should be listed on the DOI management page
     *
     * @hook Submission::Collector [[&$q, $this]]
     */
    abstract protected function addOnDoiPageFilterToQuery(Builder $q);

    /**
     * Get APP-specific allowed DOI types for submission sub objects
     *
     * @hook Submission::Collector [[&$q, $this]]
     */
    abstract protected function getAllowedDoiTypes(): array;

    /**
     * Add APP-specific filtering for checking if a submission has sub objects with DOI ID matching that given via the searchPhrase property.
     *
     * @hook Submission::Collector [[&$q, $this]]
     */
    abstract protected function addFilterByAssociatedDoiIdsToQuery(Builder $q);

    /**
     * @copydoc CollectorInterface::getQueryBuilder()
     *
     * @hook Submission::Collector [[&$q, $this]]
     */
    public function getQueryBuilder(): Builder
    {
        $q = DB::table('submissions AS s')
            ->leftJoin('publications AS po', 's.current_publication_id', '=', 'po.publication_id')
            ->select(['s.*']);

        if ($this->onDoiPage !== null && (!isset($this->enabledDoiTypes) || empty(array_intersect($this->enabledDoiTypes, $this->getAllowedDoiTypes())))) {
            $q->whereNull('s.submission_id'); // No submissions when filtering by wrong enabled DOI types
            return $q;
        }

        // Never permit a query without a context_id unless the Application::SITE_CONTEXT_ID_ALL wildcard has been set explicitly.
        if (!isset($this->contextIds)) {
            throw new Exception('Submissions can not be retrieved without a context id. Pass the Application::SITE_CONTEXT_ID_ALL wildcard to get submissions from any context.');
        }

        if (!in_array(Application::SITE_CONTEXT_ID_ALL, $this->contextIds)) {
            $q->whereIn('s.context_id', $this->contextIds);
        }

        if (isset($this->submissionIds)) {
            $q->whereIn('s.submission_id', array_map(intval(...), $this->submissionIds));
        }

        // Add support to search using DOI identifiers
        // search phrases starting with number followed by a '.'  will be interpreted as a DOI identifier. E.g: 10.1
        $isSearchPhraseDoi = Doi::beginsWithDoiPrefixPattern($this->searchPhrase ?: '');
        // Prepare keywords (allows short and numeric words)
        $keywords = (!$isSearchPhraseDoi && !empty($this->searchPhrase)) ?
            collect(explode(' ', $this->searchPhrase))
                ->unique()
                ->take($this->maxSearchKeywords ?? PHP_INT_MAX)
            : collect();

        // Setup the order by
        switch ($this->orderBy) {
            case self::ORDERBY_DATE_PUBLISHED:
                $q->addSelect(['po.date_published']);
                $q->orderBy('po.date_published', $this->orderDirection);
                break;
            case self::ORDERBY_ID:
                $q->orderBy('s.submission_id', $this->orderDirection);
                break;
            case self::ORDERBY_LAST_ACTIVITY:
                $q->orderBy('s.date_last_activity', $this->orderDirection);
                break;
            case self::ORDERBY_LAST_MODIFIED:
                $q->orderBy('s.last_modified', $this->orderDirection);
                break;
            case self::ORDERBY_SEQUENCE:
                $q->addSelect(['po.seq']);
                $q->orderBy('po.seq', $this->orderDirection);
                break;
            case self::ORDERBY_TITLE:
                $locale = Locale::getLocale();
                $q->leftJoin('publications as publication_tlp', 's.current_publication_id', '=', 'publication_tlp.publication_id')
                    ->leftJoin(
                        'publication_settings as publication_tlps',
                        fn (JoinClause $join) =>
                        $join->on('publication_tlp.publication_id', '=', 'publication_tlps.publication_id')
                            ->where('publication_tlps.setting_name', '=', 'title')
                            ->where('publication_tlps.setting_value', '!=', '')
                            ->where('publication_tlps.locale', '=', $locale)
                    );
                $q->leftJoin('publications as publication_tlpl', 's.current_publication_id', '=', 'publication_tlpl.publication_id')
                    ->leftJoin(
                        'publication_settings as publication_tlpsl',
                        fn (JoinClause $join) =>
                        $join->on('publication_tlp.publication_id', '=', 'publication_tlpsl.publication_id')
                            ->on('publication_tlpsl.locale', '=', 's.locale')
                            ->where('publication_tlpsl.setting_name', '=', 'title')
                    );
                $coalesceTitles = 'COALESCE(publication_tlps.setting_value, publication_tlpsl.setting_value)';
                $q->addSelect([DB::raw($coalesceTitles)]);
                $q->orderBy(DB::raw($coalesceTitles), $this->orderDirection);
                break;
            case self::ORDERBY_DATE_SUBMITTED:
            default:
                $q->orderBy('s.date_submitted', $this->orderDirection);
                break;
        }

        if (isset($this->statuses)) {
            $q->whereIn('s.status', $this->statuses);
        }

        if (isset($this->currentPublicationStatuses)) {
            $q->whereIn('po.status', $this->currentPublicationStatuses);
        }

        if (isset($this->stageIds)) {
            $q->whereIn('s.stage_id', $this->stageIds);
        }

        if ($this->isIncomplete) {
            $q->where('s.submission_progress', '<>', '');
        }

        // Both days are included, and the end is compared with the start of the next day to include its times
        if (isset($this->dateSubmittedStart)) {
            $q->where('s.date_submitted', '>=', $this->dateSubmittedStart);
        }
        if (isset($this->dateSubmittedEnd)) {
            $q->where('s.date_submitted', '<', date('Y-m-d', strtotime($this->dateSubmittedEnd . ' +1 day')));
        }

        if (isset($this->daysInactive)) {
            $q->where('s.date_last_activity', '<', Core::getCurrentDate(strtotime('-' . $this->daysInactive . ' days')));
        }

        if ($this->isOverdue) {
            $q->whereIn(
                's.submission_id',
                fn (Builder $q) =>
                $q->select('s.submission_id')
                    ->from('submissions AS s')
                    ->leftJoin('review_assignments as raod', 'raod.submission_id', '=', 's.submission_id')
                    ->leftJoin(
                        'review_rounds as rr',
                        fn (Builder $table) =>
                        $table->on('rr.submission_id', '=', 's.submission_id')
                            ->on('raod.review_round_id', '=', 'rr.review_round_id')
                    )

                     // Only get overdue assignments on active review rounds
                    ->whereNotIn('rr.status', [
                        ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW,
                        ReviewRound::REVIEW_ROUND_STATUS_SENT_TO_EXTERNAL,
                        ReviewRound::REVIEW_ROUND_STATUS_ACCEPTED,
                        ReviewRound::REVIEW_ROUND_STATUS_DECLINED,
                    ])
                    ->where(
                        fn (Builder $q) =>
                                    $q->where('raod.declined', '<>', 1)
                                        ->where('raod.cancelled', '<>', 1)
                                        ->where(
                                            fn (Builder $q) =>
                                            $q->where('raod.date_due', '<', Core::getCurrentDate(strtotime('tomorrow')))
                                                ->whereNull('raod.date_completed')
                                        )
                                        ->orWhere(
                                            fn (Builder $q) =>
                                            $q->where('raod.date_response_due', '<', Core::getCurrentDate(strtotime('tomorrow')))
                                                ->whereNull('raod.date_confirmed')
                                        )
                    )
            );
        }
        if (is_array($this->assignedTo)) {
            $q->whereIn(
                's.submission_id',
                function (Builder $q) {
                    // by default are included for backward compatibility
                    // its only excluded when explicitly assignedWithRoles defines roles, but exclude ROLE_ID_REVIEWER
                    $includeReviewerAssignment = (!$this->assignedWithRoles) || ($this->assignedWithRoles && in_array(Role::ROLE_ID_REVIEWER, $this->assignedWithRoles));
                    $q->select('s.submission_id')
                        ->from('submissions AS s')
                        ->leftJoin(
                            'stage_assignments as sa',
                            fn (Builder $q) =>
                            $q->on('s.submission_id', '=', 'sa.submission_id')
                                ->whereIn('sa.user_id', $this->assignedTo)
                        );

                    if ($this->assignedWithRoles) {
                        $q->leftJoin(
                            'user_groups as ug',
                            fn (Builder $table) =>
                            $table->on('sa.user_group_id', '=', 'ug.user_group_id')
                                ->whereIn('ug.role_id', $this->assignedWithRoles)
                        );
                    }

                    // nested where to group these conditions together
                    $q->where(function (Builder $q) {
                        $q->whereNotNull('sa.stage_assignment_id');
                        if ($this->assignedWithRoles) {
                            $q->whereNotNull('ug.role_id');
                        }
                    });

                    if ($includeReviewerAssignment) {
                        $q->leftJoin(
                            'review_assignments as ra',
                            fn (Builder $table) =>
                            $table->on('s.submission_id', '=', 'ra.submission_id')
                                ->where('ra.declined', '=', (int) 0)
                                ->where('ra.cancelled', '=', (int) 0)
                                ->whereIn('ra.reviewer_id', $this->assignedTo)
                        )->orWhereNotNull('ra.review_id');
                    }

                    return $q;
                }
            );
        } elseif ($this->isUnassigned) {
            $sub = DB::table('stage_assignments')
                ->select(DB::raw('count(stage_assignments.stage_assignment_id)'))
                ->leftJoin('user_groups', 'stage_assignments.user_group_id', '=', 'user_groups.user_group_id')
                ->where('stage_assignments.submission_id', '=', DB::raw('s.submission_id'))
                ->whereIn('user_groups.role_id', [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR]);

            $q->whereNotNull('s.date_submitted')
                ->mergeBindings($sub)
                ->where(DB::raw('(' . $sub->toSql() . ')'), '=', '0');
        }

        // Search phrase
        if ($keywords->count()) {
            $likePattern = DB::raw("CONCAT('%', LOWER(?), '%')");
            if (!empty($this->assignedTo)) {
                // Holds a single random row to check whether we have any assignment
                $q->leftJoinSub(
                    fn (Builder $q) => $q
                        ->from('review_assignments', 'ra')
                        ->whereIn('ra.reviewer_id', $this->isUnassigned ? [] : (array) $this->assignedTo)
                        ->select(DB::raw('1 AS value'))
                        ->limit(1),
                    'any_assignment',
                    'any_assignment.value',
                    '=',
                    DB::raw('1')
                );
            }
            // Builds the filters
            $keywords->map(
                fn ($keyword) => $q->where(
                    fn ($q) => $q
                        // Search on the publication title or abstract
                        ->orWhereIn(
                            's.submission_id',
                            fn (Builder $query) => $query
                                ->select('p.submission_id')->from('publications AS p')
                                ->join('publication_settings AS ps', 'p.publication_id', '=', 'ps.publication_id')
                                ->whereIn('ps.setting_name', ['title', 'abstract'])
                                ->where(DB::raw('LOWER(ps.setting_value)'), 'LIKE', $likePattern)
                                ->addBinding($keyword)
                        )
                        // Search on the publication keywords, subjects, or discipline
                        ->orWhereIn(
                            's.submission_id',
                            fn (Builder $query) => $query
                                ->select('p.submission_id')->from('publications AS p')
                                ->join('controlled_vocabs AS cv', function (Builder $q) {
                                    $q->on('p.publication_id', '=', 'cv.assoc_id')
                                        ->where('cv.assoc_type', ASSOC_TYPE_PUBLICATION)
                                        ->whereIn('cv.symbolic', [ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_DISCIPLINE, ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_KEYWORD, ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_SUBJECT]);
                                })
                                ->join('controlled_vocab_entries AS cve', 'cve.controlled_vocab_id', 'cv.controlled_vocab_id')
                                ->join('controlled_vocab_entry_settings AS cves', 'cves.controlled_vocab_entry_id', 'cve.controlled_vocab_entry_id')
                                ->where('cves.setting_name', 'name')
                                ->where(DB::raw('LOWER(cves.setting_value)'), 'LIKE', $likePattern)
                                ->addBinding($keyword)
                        )
                        // Search on the author name and ORCID
                        ->orWhereIn(
                            's.submission_id',
                            fn (Builder $query) => $query
                                ->select('p.submission_id')
                                ->from('publications AS p')
                                ->join('authors AS au', 'au.publication_id', '=', 'p.publication_id')
                                ->join('author_settings AS aus', 'aus.author_id', '=', 'au.author_id')
                                ->whereIn('aus.setting_name', [
                                    Identity::IDENTITY_SETTING_GIVENNAME,
                                    Identity::IDENTITY_SETTING_FAMILYNAME,
                                    'orcid'
                                ])
                            // Don't permit reviewers to search on author names
                                ->when(
                                    !empty($this->assignedTo),
                                    fn (Builder $q) => $q
                                        ->where(
                                            fn (Builder $q) => $q
                                                ->whereNull('any_assignment.value')
                                                ->orWhereNotIn('aus.setting_name', [
                                                    Identity::IDENTITY_SETTING_GIVENNAME,
                                                    Identity::IDENTITY_SETTING_FAMILYNAME
                                                ])
                                        )
                                )
                                ->where(DB::raw('LOWER(aus.setting_value)'), 'LIKE', $likePattern)
                                ->addBinding($keyword)
                        )
                        // Search for the exact submission ID
                        ->when(
                            ($numericWords = $keywords->filter(fn (string $keyword) => ctype_digit($keyword)))->count(),
                            fn (Builder $query) => $query->orWhereIn('s.submission_id', $numericWords)
                        )
                )
            );
        } elseif (strlen($this->searchPhrase ?? '') && !$isSearchPhraseDoi) {
            // If there's search text, but no keywords could be extracted from it, force the query to return nothing
            $q->whereRaw('1 = 0');
        }

        if (isset($this->categoryIds)) {
            $publicationIds = PublicationCategory::withCategoryIds($this->categoryIds)
                ->select('publication_id')
                ->toBase();

            $q->whereIn('s.current_publication_id', $publicationIds);
        }

        if (isset($this->funderValue)) {
            $funderSubmissionIds = DB::table('funders as f')
                ->leftJoin('funder_settings as fs', function (JoinClause $join) {
                    $join->on('fs.funder_id', '=', 'f.funder_id')->where('fs.setting_name', '=', 'name');
                })
                ->where(function (Builder $w) {
                    // Lowercase/trim both sides in SQL to match getUniqueFunderNames()'s `value`.
                    $w->where('f.ror', $this->funderValue)
                        ->orWhereRaw('LOWER(TRIM(fs.setting_value)) = LOWER(TRIM(?))', [$this->funderValue]);
                })
                ->select('f.submission_id')
                ->distinct();

            $q->whereIn('s.submission_id', $funderSubmissionIds);
        }

        $q = $this->buildReviewStageQueries($q);

        // By any child pub object's DOI status
        // Filter by any child pub object's DOI status
        $q->when($this->doiStatuses !== null, fn (Builder $q) => $this->addDoiStatusFilterToQuery($q));

        // Filter by whether any child pub objects have DOIs assigned
        $q->when($this->hasDois !== null, fn (Builder $q) => $this->addHasDoisFilterToQuery($q));

        // Filter by whether submission should be listed on DOI management page
        $q->when($this->onDoiPage !== null, fn (Builder $q) => $this->addOnDoiPageFilterToQuery($q));

        // Filter out excluded submission IDs
        $q->when($this->excludeIds !== null, fn (Builder $q) => $q->whereNotIn('s.submission_id', $this->excludeIds));

        $q->when(
            $this->reviewIds !== null,
            fn (Builder $q) => $q
                ->whereExists(
                    fn (Builder $q) => $q
                        ->from('review_assignments AS ra')
                        ->whereColumn('s.submission_id', 'ra.submission_id')
                        ->whereIn('ra.review_id', $this->reviewIds)
                )
        );

        $q->when($isSearchPhraseDoi, fn (Builder $q) => $this->addFilterByAssociatedDoiIdsToQuery($q));

        // Limit and offset results for pagination
        if (isset($this->count)) {
            $q->limit($this->count);
        }
        if (isset($this->offset)) {
            $q->offset($this->offset);
        }

        // Add app-specific query statements
        Hook::call('Submission::Collector', [&$q, $this]);

        return $q;
    }

    /**
     * Build queries to retrieve review stage related
     */
    protected function buildReviewStageQueries(Builder $q): Builder
    {
        $reviewFilters = collect([
            $this->isReviewedBy,
            $this->numReviewsConfirmedLimit,
            $this->awaitingReviews,
            $this->reviewsSubmitted,
            $this->revisionsRequested,
            $this->revisionsSubmitted,
            $this->reviewsOverdue
        ])->filter();
        if ($reviewFilters->isEmpty()) {
            return $q;
        }

        $reviewStages = Application::get()->getReviewStages();
        $reviewStageFilters = array_intersect($reviewStages, $this->stageIds ?? []);
        $stagesToFilter = array_diff($reviewStages, $reviewStageFilters);

        if (!empty($stagesToFilter)) {
            $q->whereIn('s.stage_id', $stagesToFilter);
        }

        // Aggregate current review round number, don't include review assignments in non-relevant rounds
        $currentReviewRound = DB::table('review_rounds', 'rr')
            ->join('submissions AS s', 's.submission_id', '=', 'rr.submission_id')
            ->select('rr.submission_id', 's.stage_id')
            ->selectRaw('MAX(rr.round) as current_round')
            ->groupBy('rr.submission_id', 's.submission_id')
            // narrow results to the active workflow stage, needed for OMP
            ->whereColumn('s.stage_id', 'rr.stage_id');


        $q->when(
            $this->isReviewedBy !== null,
            fn (Builder $q) =>
            $q->whereIn(
                's.submission_id',
                fn (Builder $q) => $q
                    ->select('ra.submission_id')
                    ->from('review_assignments AS ra')
                    ->joinSub(
                        $currentReviewRound,
                        'agrr',
                        fn (JoinClause $join) =>
                        $join->on('ra.submission_id', '=', 'agrr.submission_id')
                    )
                    ->whereIn('ra.reviewer_id', (array) $this->isReviewedBy)
                    ->where('ra.declined', 0)
                    ->where('ra.cancelled', 0)
                    ->whereColumn('ra.round', '=', 'agrr.current_round')
                    ->whereColumn('ra.stage_id', '=', 'agrr.stage_id')
            )
        );

        $q->when(
            $this->numReviewsConfirmedLimit !== null,
            fn (Builder $q) => $q
                ->whereIn(
                    's.submission_id',
                    fn (Builder $q) => $q
                        ->select('s.submission_id')
                        ->from('submissions AS s')
                        // To retrieve submissions, which require review, we first must calculate the number of confirmed reviews per submission
                        ->leftJoinSub(
                            DB::table('review_assignments AS ra')
                                ->select('ra.submission_id')
                                ->selectRaw('COUNT(ra.submission_id) as reviews_number')
                                ->groupBy('ra.submission_id')
                                // Retrieve only reviews with the current review round
                                ->joinSub(
                                    $currentReviewRound,
                                    'agrr',
                                    fn (JoinClause $join) =>
                                    $join->on('ra.submission_id', '=', 'agrr.submission_id')
                                )
                                ->whereColumn('ra.round', '=', 'agrr.current_round')
                                ->whereColumn('ra.stage_id', '=', 'agrr.stage_id')
                                ->where(fn (Builder $q) => ReviewAssignmentsDAO::whereConfirmedByEditor($q)),
                            'rw',
                            fn (JoinClause $join) => $join->on('s.submission_id', '=', 'rw.submission_id')
                        )
                        // Identify submissions with less than the required number of reviews and without assignments
                        ->where(
                            fn (Builder $q) => $q
                                ->where('rw.reviews_number', '<', $this->numReviewsConfirmedLimit)
                                ->orWhereNull('rw.reviews_number')
                        )
                )
        );

        $q->when(
            $this->awaitingReviews !== null,
            fn (Builder $q) => $q
                ->whereIn(
                    's.submission_id',
                    fn (Builder $q) => $q
                        ->select('ra.submission_id')
                        ->from('review_assignments AS ra')
                        ->joinSub(
                            $currentReviewRound,
                            'agrr',
                            fn (JoinClause $join) =>
                            $join->on('ra.submission_id', '=', 'agrr.submission_id')
                        )
                        ->whereNull('ra.date_completed')
                        ->where('ra.cancelled', 0)
                        ->where('ra.declined', 0)
                        ->whereColumn('ra.round', '=', 'agrr.current_round')
                        ->whereColumn('ra.stage_id', '=', 'agrr.stage_id')
                )
        );

        $q->when(
            $this->reviewsSubmitted !== null,
            fn (Builder $q) => $q
                ->whereIn(
                    's.submission_id',
                    fn (Builder $q) => $q
                        ->select('agrr.submission_id')
                        ->from('review_assignments AS ra')
                        ->joinSub(
                            $currentReviewRound,
                            'agrr',
                            fn (JoinClause $join) =>
                            $join->on('ra.submission_id', '=', 'agrr.submission_id')
                        )
                        ->whereNotNull('ra.date_completed')
                        ->whereColumn('ra.round', '=', 'agrr.current_round')
                        ->whereColumn('ra.stage_id', '=', 'agrr.stage_id')
                )
        );

        $q->when(
            $this->reviewsOverdue !== null,
            fn (Builder $q) =>
            $q->whereIn(
                's.submission_id',
                fn (Builder $q) => $q
                    ->select('ra.submission_id')
                    ->from('review_assignments AS ra')
                    ->joinSub(
                        $currentReviewRound,
                        'agrr',
                        fn (JoinClause $join) =>
                        $join->on('ra.submission_id', '=', 'agrr.submission_id')
                    )
                    ->whereColumn('ra.round', '=', 'agrr.current_round')
                    ->whereColumn('ra.stage_id', '=', 'agrr.stage_id')
                    ->where('ra.declined', 0)
                    ->where('ra.cancelled', 0)
                    ->where(
                        fn (Builder $q) =>
                        $q->where(
                            fn (Builder $q) =>
                            $q->where('ra.date_due', '<', Core::getCurrentDate(strtotime('tomorrow')))
                                ->whereNull('ra.date_completed')
                        )
                            ->orWhere(
                                fn (Builder $q) =>
                                $q->where('ra.date_response_due', '<', Core::getCurrentDate(strtotime('tomorrow')))
                                    ->whereNull('ra.date_confirmed')
                            )
                    )
            )
        );

        $q->when(
            $this->revisionsRequested !== null,
            fn (Builder $q) => $q
                ->whereIn(
                    's.submission_id',
                    fn (Builder $q) => $q
                        ->select('rr.submission_id')
                        ->from('review_rounds AS rr')
                        ->joinSub(
                            $currentReviewRound,
                            'agrr',
                            fn (JoinClause $join) =>
                            $join->on('rr.submission_id', '=', 'agrr.submission_id')
                        )
                        ->whereColumn('rr.round', '=', 'agrr.current_round')
                        ->whereColumn('rr.stage_id', '=', 'agrr.stage_id')
                        ->whereIn('rr.status', [ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_REQUESTED, ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW])
                )
        );

        $q->when(
            $this->revisionsSubmitted !== null,
            fn (Builder $q) => $q
                ->whereIn(
                    's.submission_id',
                    fn (Builder $q) => $q
                        ->select('rr.submission_id')
                        ->from('review_rounds AS rr')
                        ->joinSub(
                            $currentReviewRound,
                            'agrr',
                            fn (JoinClause $join) =>
                            $join->on('rr.submission_id', '=', 'agrr.submission_id')
                        )
                        ->whereColumn('rr.round', '=', 'agrr.current_round')
                        ->whereColumn('rr.stage_id', '=', 'agrr.stage_id')
                        ->whereIn('rr.status', [
                            ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_SUBMITTED,
                            ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW_SUBMITTED,
                        ])
                )
        );

        return $q;
    }

    public static function getViewsCountBuilder(Collection $keyCollectorPair): Builder
    {
        $q = DB::query();
        $keyCollectorPair->each(function (AppCollector $collector, string $key) use ($q) {
            // Get query builder from a collector instance, override a select statement to retrieve submissions count instead of submissions data
            $subQuery = $collector->getQueryBuilder()->select([])->selectRaw(
                'COUNT(s.submission_id)'
            )->reorder();
            $q->selectSub($subQuery, $key);
        });
        return $q;
    }
}
