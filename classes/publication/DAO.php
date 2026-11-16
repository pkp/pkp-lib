<?php

/**
 * @file classes/publication/DAO.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DAO
 *
 * @brief Read and write publications to the database.
 */

namespace PKP\publication;

use APP\core\Application;
use APP\facades\Repo;
use APP\publication\Publication;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use PKP\controlledVocab\ControlledVocab;
use PKP\controlledVocab\ControlledVocabEntry;
use PKP\core\EntityDAO;
use PKP\core\interfaces\CollectorInterface;
use PKP\core\traits\EntityWithParent;
use PKP\dataCitation\DataCitation;
use PKP\notification\Notification;
use PKP\services\PKPSchemaService;
use PKP\userComment\relationships\UserCommentReport;
use PKP\userComment\UserComment;

/**
 * @template T of Publication
 *
 * @extends EntityDAO<T>
 */
class DAO extends EntityDAO
{
    use EntityWithParent;

    /** @copydoc EntityDAO::$schema */
    public $schema = PKPSchemaService::SCHEMA_PUBLICATION;

    /** @copydoc EntityDAO::$table */
    public $table = 'publications';

    /** @copydoc EntityDAO::$settingsTable */
    public $settingsTable = 'publication_settings';

    /** @copydoc EntityDAO::$primaryKeyColumn */
    public $primaryKeyColumn = 'publication_id';

    /**
     * Get the parent object ID column name
     */
    public function getParentColumn(): string
    {
        return 'submission_id';
    }

    /**
     * Instantiate a new DataObject
     */
    public function newDataObject(): Publication
    {
        return app(Publication::class);
    }

    /**
     * Get the total count of rows matching the configured query
     */
    public function getCount(Collector $query): int
    {
        return $query
            ->getQueryBuilder()
            ->getCountForPagination();
    }

    /**
     * Get a list of ids matching the configured query
     *
     * @return Collection<int,int>
     */
    public function getIds(Collector $query): Collection
    {
        return $query
            ->getQueryBuilder()
            ->select('p.' . $this->primaryKeyColumn)
            ->pluck('p.' . $this->primaryKeyColumn);
    }

    /**
     * Get a publication.
     *
     * Optionally, pass the submission ID to only get a publication
     * if it exists and is assigned to that submission.
     */
    public function get(int $id, ?int $submissionId = null): ?Publication
    {
        // This is overridden due to the need to include submission_locale
        // to the fromRow function
        $row = DB::table('publications as p')
            ->join('submissions as s', 'p.submission_id', '=', 's.submission_id')
            ->where('p.publication_id', '=', $id)
            ->when($submissionId !== null, fn (Builder $query) => $query->where('s.submission_id', '=', $submissionId))
            ->select(['p.*', 's.locale AS submission_locale'])
            ->first();
        return $row ? $this->fromRow($row, [$id], (object) []) : null;
    }

    /**
     * Get the publication dates of the first and last publications
     * matching the passed query
     *
     * @return object self::$min_date_published, self::$max_date_published
     */
    public function getDateBoundaries(Collector $query): object
    {
        return $query
            ->getQueryBuilder()
            ->reorder()
            ->select([
                DB::raw('MIN(p.date_published) AS min_date_published, MAX(p.date_published) AS max_date_published')
            ])
            ->first();
    }

    /**
     * Is the urlPath a duplicate?
     *
     * Checks if the urlPath is used in any other submission than the one
     * passed
     *
     * A urlPath may be duplicated across more than one publication of the
     * same submission. But two publications in two different submissions
     * can not share the same urlPath.
     *
     * This is only applied within a single context.
     */
    public function isDuplicateUrlPath(string $urlPath, int $submissionId, int $contextId): bool
    {
        if (!strlen($urlPath)) {
            return false;
        }
        return (bool) DB::table('publications as p')
            ->leftJoin('submissions as s', 's.submission_id', '=', 'p.submission_id')
            ->where('url_path', '=', $urlPath)
            ->where('p.submission_id', '!=', $submissionId)
            ->where('s.context_id', '=', $contextId)
            ->count();
    }

    /**
     * @copydoc EntityDAO::fromRow()
     */
    public function fromRow(object $row, array $ids, object $cache, ?CollectorInterface $query = null): Publication
    {
        /** @var Publication $publication */
        $publication = parent::fromRow($row, $ids, $cache, $query);

        $this->setDoiObject($publication);

        // Set the primary locale from the submission
        $publication->setData('locale', $row->submission_locale);

        $publicationVersionString = Repo::publication()->getVersionString($publication);
        $publication->setData('versionString', $publicationVersionString);

        $publication->setData('citationsRaw', new class ($publication->getId()) implements \Stringable {
            public function __construct(public int $publicationId)
            {
            }
            public function __toString()
            {
                return Repo::citation()->getRawCitationsByPublicationId($this->publicationId)->implode(PHP_EOL);
            }
        });

        $publication->setData('authors', LazyCollection::make(function () use ($row, $ids, $cache) {
            $cache->authors ??= Repo::author()->getCollector()->filterByPublicationIds($ids)
                ->getMany()
                ->collect()
                ->groupBy(fn ($author) => $author->getData('publicationId'), true);
            yield from $cache->authors->get($row->publication_id) ?? [];
        })->remember());

        $publication->setData('categoryIds', LazyCollection::make(function () use ($row, $ids, $cache) {
            $cache->categoryIds ??= PublicationCategory::withPublicationIds($ids)
                ->get()
                ->collect()
                ->mapToGroups(fn ($publicationCategory, $key) => [$publicationCategory->publicationId => $publicationCategory->categoryId]);
            yield from $cache->categoryIds->get($row->publication_id) ?? [];
        })->remember());

        $cache->controlledVocabs ??= ControlledVocabEntry::query()
            ->withWhereHas('controlledVocab', fn ($query) => $query->withSymbolics([ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_KEYWORD, ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_SUBJECT, ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_DISCIPLINE, ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_AGENCY])->withAssoc(Application::ASSOC_TYPE_PUBLICATION, $ids))
            ->get()
            ->collect()
            ->groupBy(fn ($cve) => $cve->controlledVocab->assocId, true);
        $publicationControlledVocabs = $cache->controlledVocabs->get($row->publication_id) ?? collect();
        $symbolicControlledVocabs = $publicationControlledVocabs->groupBy(fn ($cve) => $cve->controlledVocab->symbolic, true);
        foreach ([
            'keywords' => ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_KEYWORD,
            'subjects' => ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_SUBJECT,
            'disciplines' => ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_DISCIPLINE,
            'supportingAgencies' => ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_AGENCY,
        ] as $dataName => $symbolicName) {
            $entries = [];
            foreach ($symbolicControlledVocabs->get($symbolicName) ?? [] as $entry) {
                foreach ($entry->name as $locale => $value) {
                    $entries[$locale][] = $entry->getEntryData($locale);
                }
            }
            $publication->setData($dataName, $entries);
        }

        $publication->setData('dataCitations', LazyCollection::make(function () use ($row, $ids, $cache) {
            $cache->dataCitations ??= DataCitation::withPublicationIds($ids)
                ->orderBySeq()
                ->get()
                ->collect()
                ->groupBy(fn ($dataCitation) => $dataCitation->publicationId, true);
            yield from $cache->dataCitations->get($row->publication_id) ?? [];
        }));

        $publication->setData('citations', LazyCollection::make(function () use ($row, $ids, $cache) {
            $cache->citations ??= Repo::citation()->getByPublicationIds($ids)
                ->collect()
                ->groupBy(fn ($citation) => $citation->getData('publicationId'), true);
            yield from $cache->citations->get($row->publication_id) ?? [];
        }));

        return $publication;
    }

    /**
     * @copydoc EntityDAO::insert()
     */
    public function insert(Publication $publication): int
    {
        $vocabs = $this->extractControlledVocab($publication);

        $id = parent::_insert($publication);

        $this->saveControlledVocab($vocabs, $id);
        $this->saveCategories($publication);

        Repo::citation()->importCitations(
            $publication,
            $publication->getData('citationsRaw')
        );

        return $id;
    }

    /**
     * @copydoc EntityDAO::update()
     */
    public function update(Publication $publication, ?Publication $oldPublication = null)
    {
        $vocabs = $this->extractControlledVocab($publication);

        parent::_update($publication);

        $this->saveControlledVocab($vocabs, $publication->getId());
        $this->saveCategories($publication);

        if ($oldPublication) {
            Repo::citation()->importCitations(
                $publication,
                $publication->getData('citationsRaw')
            );
        }
    }

    /**
     * @copydoc EntityDAO::delete()
     */
    public function delete(Publication $publication)
    {
        parent::_delete($publication);
    }

    /**
     * @copydoc EntityDAO::deleteById()
     */
    public function deleteById(int $publicationId): int
    {
        $associatedCommentsId = UserComment::withPublicationIds([$publicationId])->pluck('user_comment_id')->all();
        $reportIds = !empty($associatedCommentsId)
            ? UserCommentReport::withCommentIds($associatedCommentsId)->pluck('user_comment_report_id')->all()
            : [];

        $affectedRows = parent::deleteById($publicationId);

        $this->deleteAuthors($publicationId);
        $this->deleteCategories($publicationId);
        $this->deleteControlledVocab($publicationId);
        $this->deleteDataCitations($publicationId);
        Repo::citation()->deleteByPublicationId($publicationId);
        Notification::withAssoc(Application::ASSOC_TYPE_PUBLICATION, $publicationId)->delete();

        // Deleting a publication will cascade delete associated comments and reports, so we need to delete any orphaned notifications for those as well.
        // This process is reachable via CLI, so don't use `Repo::userComment()->deleteNotifications()` as the repository requires a Context and Request instance
        Notification::where('assoc_type', Application::ASSOC_TYPE_COMMENT_REPORT)
            ->whereIn('assoc_id', $reportIds)
            ->delete();

        Notification::where('assoc_type', Application::ASSOC_TYPE_COMMENT)
            ->whereIn('assoc_id', $associatedCommentsId)
            ->delete();

        return $affectedRows;
    }

    /**
     * Get publication ids that have a matching setting
     */
    public function getIdsBySetting(string $settingName, $settingValue, int $contextId): Enumerable
    {
        $q = DB::table($this->table . ' as p')
            ->join($this->settingsTable . ' as ps', 'p.publication_id', '=', 'ps.publication_id')
            ->join('submissions as s', 'p.submission_id', '=', 's.submission_id')
            ->where('ps.setting_name', '=', $settingName)
            ->where('ps.setting_value', '=', $settingValue)
            ->where('s.context_id', '=', (int) $contextId);

        return $q->select('p.publication_id')
            ->pluck('p.publication_id');
    }

    /**
     * @copydoc PKPPubIdPluginDAO::pubIdExists()
     */
    public function pubIdExists(string $pubIdType, string $pubId, int $excludePubObjectId, int $contextId): bool
    {
        return DB::table('publication_settings AS ps')
            ->join('publications AS p', 'p.publication_id', '=', 'ps.publication_id')
            ->join('submissions AS s', 'p.submission_id', '=', 's.submission_id')
            ->where('ps.setting_name', '=', "pub-id::{$pubIdType}")
            ->where('ps.setting_value', '=', $pubId)
            ->where('s.submission_id', '<>', $excludePubObjectId)
            ->where('s.context_id', '=', $contextId)
            ->count() > 0;
    }

    /**
     * @copydoc PKPPubIdPluginDAO::changePubId()
     */
    public function changePubId($pubObjectId, $pubIdType, $pubId)
    {
        DB::table($this->settingsTable)
            ->updateOrInsert(
                [
                    'publication_id' => (int) $pubObjectId,
                    'locale' => '',
                    'setting_name' => 'pub-id::' . (string) $pubIdType,
                ],
                ['setting_value' => (string) $pubId]
            );
    }

    /**
     * @copydoc PKPPubIdPluginDAO::deletePubId()
     */
    public function deletePubId(int $pubObjectId, string $pubIdType): int
    {
        return DB::table($this->settingsTable)
            ->where('publication_id', (int) $pubObjectId)
            ->where('setting_name', '=', 'pub-id::' . $pubIdType)
            ->delete();
    }

    /**
     * @copydoc PKPPubIdPluginDAO::deleteAllPubIds()
     */
    public function deleteAllPubIds(int $contextId, string $pubIdType): int
    {
        return DB::table('publication_settings AS ps')
            ->join('publications AS p', 'p.publication_id', '=', 'ps.publication_id')
            ->join('submissions AS s', 's.submission_id', '=', 'p.submission_id')
            ->where('ps.setting_name', '=', "pub-id::{$pubIdType}")
            ->where('s.context_id', '=', $contextId)
            ->delete();
    }

    /**
     * Delete a publication's authors
     */
    protected function deleteAuthors(int $publicationId)
    {
        $authors = Repo::author()
            ->getCollector()
            ->filterByPublicationIds([$publicationId])
            ->getMany();

        foreach ($authors as $author) {
            Repo::author()->delete($author);
        }
    }

    /**
     * Set a publication's controlled vocabulary properties
     */
    protected function setControlledVocab(Publication $publication)
    {
    }

    /**
     * Remove controlled vocabulary from a publication's data
     *
     * Controlled vocabulary includes keywords, subjects, and similar
     * metadata that shouldn't be saved in the publications table.
     *
     * @see self::saveControlledVocab()
     *
     * @return array Key/value of controlled vocabulary properties
     */
    protected function extractControlledVocab(Publication $publication): array
    {
        $controlledVocabKeyedArray = array_flip([
            'disciplines',
            'keywords',
            'subjects',
            'supportingAgencies',
        ]);

        $values = array_intersect_key($publication->_data, $controlledVocabKeyedArray);
        $publication->setAllData(array_diff_key($publication->_data, $controlledVocabKeyedArray));

        return $values;
    }

    /**
     * Save controlled vocabulary properties
     *
     * @see self::extractControlledVocab()
     */
    protected function saveControlledVocab(array $values, int $publicationId)
    {
        // Update controlled vocabularly for which we have props
        foreach ($values as $prop => $value) {
            match ($prop) {
                'keywords' => Repo::controlledVocab()->insertBySymbolic(ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_KEYWORD, $value, Application::ASSOC_TYPE_PUBLICATION, $publicationId),
                'subjects' => Repo::controlledVocab()->insertBySymbolic(ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_SUBJECT, $value, Application::ASSOC_TYPE_PUBLICATION, $publicationId),
                'disciplines' => Repo::controlledVocab()->insertBySymbolic(ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_DISCIPLINE, $value, Application::ASSOC_TYPE_PUBLICATION, $publicationId),
                'supportingAgencies' => Repo::controlledVocab()->insertBySymbolic(ControlledVocab::CONTROLLED_VOCAB_SUBMISSION_AGENCY, $value, Application::ASSOC_TYPE_PUBLICATION, $publicationId),
            };
        }
    }

    /**
     * Delete controlled vocab entries for a publication
     */
    protected function deleteControlledVocab(int $publicationId)
    {
        ControlledVocab::query()
            ->withAssoc(Application::ASSOC_TYPE_PUBLICATION, $publicationId)
            ->delete();
    }

    /**
     * Save the assigned categories
     */
    protected function saveCategories(Publication $publication): void
    {
        $categoryIds = iterator_to_array($publication->getData('categoryIds') ?? []);
        Repo::publication()->assignCategoriesToPublication($publication->getId(), $categoryIds);
    }

    /**
     * Delete the category assignments
     */
    protected function deleteCategories(int $publicationId): void
    {
        PublicationCategory::where('publication_id', $publicationId)->delete();
    }

    /**
     * Delete a publication's Data Citations
     */
    protected function deleteDataCitations(int $publicationId): void
    {
        DataCitation::where('publication_id', $publicationId)->delete();
    }

    /**
     * Set the DOI object
     *
     */
    protected function setDoiObject(Publication $publication)
    {
        if (!empty($publication->getData('doiId'))) {
            $publication->setData('doiObject', Repo::doi()->get($publication->getData('doiId')));
        }
    }

    /**
     * Get setting values for the given setting name of all submission's minor versions in the given stage and a given version major
     */
    public function getMinorVersionsSettingValues(int $submissionId, string $versionStage, int $versionMajor, string $settingName): Collection
    {
        return DB::table('publication_settings AS ps')
            ->join('publications AS p', 'p.publication_id', '=', 'ps.publication_id')
            ->where('p.submission_id', '=', $submissionId)
            ->where('p.version_stage', '=', $versionStage)
            ->where('p.version_major', '=', $versionMajor)
            ->where('ps.setting_name', '=', $settingName)
            ->select('ps.setting_value')
            ->pluck('setting_value');
    }

    /**
     * Get all submission IDs for which DOIs can be exported.
     * If the same DOI is used for all versions: the current publication needs to have a DOI and is published.
     * If different DOIs are used for different versions: a publication that have a DOI and is published needs to exist.
     */
    public function getExportableDOIsSubmissionIds(int $contextId, bool $doiVersioning): array
    {
        return DB::table('publications as p')
            ->select(['p.submission_id'])
            ->join(
                'submissions as s',
                function (JoinClause $join) use ($doiVersioning) {
                    $join
                        ->on('p.submission_id', '=', 's.submission_id')
                        ->when((!$doiVersioning), function (Builder $qb) {
                            $qb->on('s.current_publication_id', '=', 'p.publication_id');
                        });
                }
            )
            ->where('s.context_id', '=', $contextId)
            ->where('p.status', '=', Publication::STATUS_PUBLISHED)
            ->where(fn (Builder $q) => $this->whereHasDoi($q))
            ->distinct()
            ->pluck('p.submission_id')
            ->all();
    }

    /**
     * Restrict a query on publications (aliased `p`) to those that have a DOI to export,
     * on the publication itself or on one of its app-specific child objects.
     */
    protected function whereHasDoi(Builder $q): Builder
    {
        return $q->whereNotNull('p.doi_id');
    }
}
