<?php

/**
 * @file classes/citation/Repository.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Repository
 *
 * @ingroup citation
 *
 * @brief A repository to find and manage citations.
 */

namespace PKP\citation;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\publication\Publication;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use PKP\citation\enum\CitationProcessingStatus;
use PKP\citation\filter\CitationListTokenizerFilter;
use PKP\citation\pid\ExtractPidsHelper;
use PKP\context\Context;
use PKP\jobs\citation\CrossrefJob;
use PKP\jobs\citation\ExtractPidsJob;
use PKP\jobs\citation\IsProcessedJob;
use PKP\jobs\citation\OpenAlexJob;
use PKP\jobs\citation\OrcidJob;
use PKP\plugins\Hook;
use PKP\services\PKPSchemaService;
use PKP\validation\ValidatorFactory;
use Throwable;

class Repository
{
    public DAO $dao;

    /** The name of the class to map this entity to its schema */
    public string $schemaMap = maps\Schema::class;

    protected Request $request;

    /** @var PKPSchemaService<Citation> */
    protected PKPSchemaService $schemaService;

    public function __construct(DAO $dao, Request $request, PKPSchemaService $schemaService)
    {
        $this->dao = $dao;
        $this->request = $request;
        $this->schemaService = $schemaService;
    }

    /** @copydoc DAO::newDataObject() */
    public function newDataObject(array $params = []): Citation
    {
        $object = $this->dao->newDataObject();
        if (!empty($params)) {
            $object->setAllData($params);
        }
        return $object;
    }

    /** @copydoc DAO::exists() */
    public function exists(int $id, ?int $publicationId = null): bool
    {
        return $this->dao->exists($id, $publicationId);
    }

    /** @copydoc DAO::get() */
    public function get(int $id, ?int $publicationId = null): ?Citation
    {
        return $this->dao->get($id, $publicationId);
    }

    /** @copydoc DAO::getCollector() */
    public function getCollector(): Collector
    {
        return App::make(Collector::class);
    }

    /**
     * Get an instance of the map class for mapping citations to their schema.
     */
    public function getSchemaMap(): maps\Schema
    {
        return app('maps')->withExtensions($this->schemaMap);
    }

    /**
     * Validate properties for a citation
     *
     * Perform validation checks on data used to add or edit a citation.
     *
     * @param Citation|null $citation Citation being edited. Pass `null` if creating a new citation
     * @param array $props A key/value array with the new data to validate
     *
     * @return array A key/value array with validation errors. Empty if no errors
     *
     * @hook Citation::validate [[&$errors, $citation, $props]]
     */
    public function validate(?Citation $citation, array $props): array
    {
        $validator = ValidatorFactory::make(
            $props,
            $this->schemaService->getValidationRules($this->dao->schema, [])
        );

        // Check required fields
        ValidatorFactory::required(
            $validator,
            $citation,
            $this->schemaService->getRequiredProps($this->dao->schema),
            $this->schemaService->getMultilingualProps($this->dao->schema),
            [],
            ''
        );

        $errors = [];

        if ($validator->fails()) {
            $errors = $this->schemaService->formatValidationErrors($validator->errors());
        }

        Hook::call('Citation::validate', [&$errors, $citation, $props]);

        return $errors;
    }

    /** @copydoc DAO::insert() */
    public function add(Citation $citation): int
    {
        $id = $this->dao->insert($citation);
        Hook::call('Citation::add', [$citation]);
        return $id;
    }

    /** @copydoc DAO::update() */
    public function edit(Citation $citation, array $params): void
    {
        $this->dao->update($this->prepareEdit($citation, $params));
    }

    /**
     * Save a job's results without changing the reference order.
     *
     * An editor may have reordered the references while the job was running.
     * Keep the sequence available to plugins, then omit it from the update so
     * the job cannot restore an old position or take another reference's place.
     */
    public function editMetadata(Citation $citation): void
    {
        $newCitation = $this->prepareEdit($citation, []);
        $newCitation->unsetData('seq');
        $this->dao->update($newCitation);
    }

    /**
     * Prepare a copy of the citation with the requested changes.
     *
     * Both edit() and editMetadata() use this method so that plugins
     * can access and modify the complete citation before it is saved.
     *
     * @param Citation $citation The original citation
     * @param array $params A key/value array of properties to update
     *
     * @return Citation The updated copy of the citation, ready to be saved
     *
     * @hook Citation::edit [[$newCitation, $citation, $params]]
     */
    protected function prepareEdit(Citation $citation, array $params): Citation
    {
        $newCitation = clone $citation;
        $newCitation->setAllData(array_merge($newCitation->_data, $params));
        Hook::call('Citation::edit', [$newCitation, $citation, $params]);
        return $newCitation;
    }

    /** @copydoc DAO::delete() */
    public function delete(Citation $citation): void
    {
        Hook::call('Citation::delete::before', [$citation]);
        $this->dao->delete($citation);
        Hook::call('Citation::delete', [$citation]);
    }

    /**
     * Delete a collection of citations
     */
    public function deleteMany(Collector $collector): void
    {
        foreach ($collector->getMany() as $citation) {
            $this->delete($citation);
        }
    }

    /**
     * Insert on duplicate update.
     */
    public function updateOrInsert(Citation $citation): int
    {
        return $this->dao->updateOrInsert($citation);
    }

    /**
     * Get all citations for the given publication IDs.
     *
     * @return array<Citation>
     */
    public function getByPublicationIds(array $publicationIds): LazyCollection
    {
        return $this->getCollector()
            ->filterByPublicationIds($publicationIds)
            ->getMany()
            ->remember();
    }

    /**
     * Get all raw citations for a given publication.
     */
    public function getRawCitationsByPublicationId(int $publicationId): Collection
    {
        return $this->dao->getRawCitationsByPublicationId($publicationId);
    }

    /**
     * Delete a publication's citations.
     */
    public function deleteByPublicationId(int $publicationId): void
    {
        $this->dao->deleteByPublicationId($publicationId);
    }

    /**
     * Save references in the order they are first cited in the text.
     * Keep uncited references at the end, in their original relative order.
     * Call this within the same transaction that saves the body text.
     *
     * @param array<int, int|string> $citedIds Citation IDs in order of first appearance.
     */
    public function syncBibliographyOrder(int $publicationId, array $citedIds): void
    {
        $citations = DB::table($this->dao->table)
            ->where('publication_id', $publicationId);

        $currentPositions = (clone $citations)
            ->orderBy('seq')
            ->lockForUpdate()
            ->pluck('seq', 'citation_id');

        $remaining = $currentPositions->all();
        $orderedIds = [];
        foreach ($citedIds as $id) {
            if (isset($remaining[$id])) {
                $orderedIds[] = $id;
                unset($remaining[$id]);
            }
        }

        // Uncited references are still in their original order.
        $orderedIds = array_merge($orderedIds, array_keys($remaining));

        $changedPositions = [];
        foreach ($orderedIds as $index => $id) {
            $newPosition = $index + 1;
            if ((int) $currentPositions[$id] !== $newPosition) {
                $changedPositions[$id] = $newPosition;
            }
        }

        /**
         * Each (publication_id, seq) pair must be unique. For example, moving
         * Zhang from 1 to 2 would fail while Adams still occupies position 2.
         * To swap the two references, move both to temporary positions first:
         *
         *              Original   Temporary   Final
         * Zhang           1           4         2
         * Adams           2           3         1
         */
        $temporaryOffset = max((int) $currentPositions->max(), count($orderedIds));
        foreach ($changedPositions as $id => $position) {
            (clone $citations)->where('citation_id', $id)->update(['seq' => $temporaryOffset + $position]);
        }

        foreach ($changedPositions as $id => $position) {
            (clone $citations)->where('citation_id', $id)->update(['seq' => $position]);
        }
    }

    /**
     * Import and replace citations from a raw citation list of the particular publication.
     *
     * @param bool $reprocess Whether to queue the metadata lookup, if the context has it enabled
     *
     * @hook Citation::importCitations::before [[$publicationId, $existingCitations, $rawCitations]]
     * @hook Citation::importCitations::after [[$publicationId, $existingCitations, $importedCitations]]
     */
    public function importCitations(Publication $publication, ?string $rawCitationList, bool $reprocess = true): void
    {
        $context = $this->request->getContext();
        if (!$context) {
            $submission = Repo::submission()->get($publication->getData('submissionId'));
            $context = Application::getContextDAO()->getById($submission->getData('contextId'));
        }
        $citationsMetadataLookup = $context->getData('citationsMetadataLookup');
        $publicationId = $publication->getId();

        $existingCitations = $this->getByPublicationIds([$publicationId]);
        Hook::call('Citation::importCitations::before', [$publicationId, $existingCitations, $rawCitationList]);

        $citationTokenizer = new CitationListTokenizerFilter();
        $citationStrings = $rawCitationList ? $citationTokenizer->execute($rawCitationList) : [];

        $existingRawCitations = $existingCitations->map(fn (Citation $citation) => $citation->getRawCitation())->toArray();

        // Compare by value only: $existingRawCitations is keyed by citation ID, $citationStrings
        // is sequential, so a raw !== comparison would false-mismatch even when nothing changed.
        if (array_values($existingRawCitations) !== array_values($citationStrings)) {
            $importedCitations = [];
            $this->deleteByPublicationId($publicationId);
            if (is_array($citationStrings) && !empty($citationStrings)) {
                foreach ($citationStrings as $seq => $rawCitationString) {
                    if (!empty($rawCitationString)) {
                        $citation = new Citation();
                        $citation->setRawCitation($rawCitationString);
                        $citation->setData('publicationId', $publicationId);
                        $citation->setSequence($seq + 1);
                        $citation->setProcessingStatus(CitationProcessingStatus::NOT_PROCESSED->value);
                        // No lookup is queued, so at least extract the PIDs
                        if (!$citationsMetadataLookup || !$reprocess) {
                            (new ExtractPidsHelper())->execute($citation);
                        }
                        $newCitationId = $this->dao->insert($citation);
                        $citation->setId($newCitationId);
                        if ($citationsMetadataLookup && $reprocess) {
                            $this->reprocessCitation($citation, $context);
                        }
                        $importedCitations[] = $citation;
                    }
                }
            }

            Hook::call('Citation::importCitations::after', [$publicationId, $existingCitations, $importedCitations]);
        }
    }

    /**
     * Insert/copy citations as they are for a publication. Used at publication versioning.
     */
    public function copyCitations(array $citations, int $publicationId): void
    {
        $lookupInProgress = [
            CitationProcessingStatus::QUEUED->value,
            CitationProcessingStatus::PID_EXTRACTED->value,
            CitationProcessingStatus::CROSSREF->value,
            CitationProcessingStatus::OPEN_ALEX->value,
            CitationProcessingStatus::ORCID->value,
        ];

        foreach ($citations as $citation) {
            /** @var Citation $citation */
            $citation->setData('publicationId', $publicationId);
            $this->dao->insert($citation);
            // The queued jobs carry the original citation's ID, so the copy needs a lookup of its own.
            // getData(), as citations from before 3.6 have no status and getProcessingStatus() requires one.
            if (in_array($citation->getData('processingStatus'), $lookupInProgress, true)) {
                $this->reprocessCitation($citation);
            }
        }
    }

    /**
     * Import citations from a raw citation list of the particular publication to existing citations.
     */
    public function importAdditionalCitations(int $publicationId, ?string $rawCitationList): string
    {
        $citationTokenizer = new CitationListTokenizerFilter();
        $citationStrings = $rawCitationList ? $citationTokenizer->execute($rawCitationList) : [];

        $lastSeq = $this->getLastSeq($publicationId);

        $rejectedCitations = [];
        if (is_array($citationStrings) && !empty($citationStrings)) {
            foreach ($citationStrings as $rawCitationString) {
                if (!empty($rawCitationString)) {
                    if (!$this->existsRawCitation($publicationId, $rawCitationString)) {
                        $lastSeq++;
                        $citation = new Citation();
                        $citation->setRawCitation($rawCitationString);
                        $citation->setData('publicationId', $publicationId);
                        $citation->setSequence($lastSeq);
                        $citation->setProcessingStatus(CitationProcessingStatus::NOT_PROCESSED->value);
                        $citationsMetadataLookup = $this->request->getContext()->getData('citationsMetadataLookup');
                        if (!$citationsMetadataLookup) {
                            (new ExtractPidsHelper())->execute($citation);
                        }
                        $newCitationId = $this->dao->insert($citation);
                        $citation->setId($newCitationId);
                        if ($citationsMetadataLookup) {
                            $this->reprocessCitation($citation, $this->request->getContext());
                        }
                    } else {
                        $rejectedCitations[] = $rawCitationString;
                    }
                }
            }
        }

        return implode(PHP_EOL, $rejectedCitations);
    }

    /** @copydoc DAO::existsRawCitation() */
    public function existsRawCitation(int $publicationId, string $rawCitation): bool
    {
        return $this->dao->existsRawCitation($publicationId, $rawCitation);
    }

    /**
     * Get the last (max) sequence.
     */
    public function getLastSeq(int $publicationId): int
    {
        return $this->dao->getLastSeq($publicationId);
    }

    /**
     * Add a new job chain for a citation.
     *
     * @param ?Context $context The citation's context, if already known: saves loading it in bulk runs
     */
    public function reprocessCitation(Citation $citation, ?Context $context = null): void
    {
        if (!$context) {
            $publication = Repo::publication()->get($citation->getData('publicationId'));
            $submission = Repo::submission()->get($publication->getData('submissionId'));
            $context = Application::getContextDAO()->getById($submission->getData('contextId'));
        }

        $contactEmail = $context->getContactEmail();

        $citation->setProcessingStatus(CitationProcessingStatus::QUEUED->value);
        $this->edit($citation, []);

        $jobs = [
            new ExtractPidsJob($context->getId(), $citation->getId()),
            new CrossrefJob($context->getId(), $citation->getId(), $contactEmail),
            new OpenAlexJob($context->getId(), $citation->getId(), $contactEmail),
            new OrcidJob($context->getId(), $citation->getId(), $contactEmail),
            new IsProcessedJob($context->getId(), $citation->getId())
        ];

        Bus::chain($jobs)
            ->catch(function (Throwable $e) {
                error_log($e->getMessage());
            })
            ->dispatch();
    }
}
