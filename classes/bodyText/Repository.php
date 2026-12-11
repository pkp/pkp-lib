<?php

/**
 * @file classes/bodyText/Repository.php
 *
 * Copyright (c) 2025 Simon Fraser University
 * Copyright (c) 2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Repository
 *
 * @brief A repository to find and manage body text files.
 */

namespace PKP\bodyText;

use APP\core\Application;
use APP\facades\Repo;
use APP\publication\Publication;
use APP\submission\Submission;
use Exception;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Masterminds\HTML5;
use PKP\context\Context;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\galley\Galley;
use PKP\plugins\PluginRegistry;
use PKP\submission\Genre;
use PKP\submission\Representation;
use PKP\submissionFile\SubmissionFile;
use PKP\user\User;
use stdClass;

class Repository
{
    /**
     * List the journal's enabled citation styles, placing the default one, IEEE, first when enabled
     * and preserving the plugin's order for the other styles.
     * For example, [ABNT, APA, IEEE] becomes [IEEE, ABNT, APA], while [ABNT, APA] stays unchanged.
     * If the plugin is disabled or unavailable, return only default one.
     *
     * @return list<array{id: string, label: string}>
     */
    public function getCitationStyles(int $contextId): array
    {
        $plugin = PluginRegistry::getPlugin('generic', 'citationstylelanguageplugin');
        if (!$plugin?->getEnabled($contextId)) {
            return [[
                'id' => BodyText::DEFAULT_CITATION_STYLE,
                'label' => BodyText::DEFAULT_CITATION_STYLE_LABEL,
            ]];
        }

        return collect($plugin->getEnabledCitationStyles($contextId))
            ->map(fn (array $style): array => [
                'id' => $this->mapPluginCitationStyleId($style['id']),
                'label' => $style['title'],
            ])
            ->sortByDesc(static fn (array $style): bool => $style['id'] === BodyText::DEFAULT_CITATION_STYLE)
            ->values()
            ->all();
    }

    /**
     * When saving body text, we check the selected citation style against this journal's list.
     * The list uses the same IDs as the editor, such as `nlm-citation-sequence` for Vancouver.
     *
     * @return list<string> Citation style IDs in the same order as getCitationStyles().
     */
    public function getCitationStyleIds(int $contextId): array
    {
        return array_column($this->getCitationStyles($contextId), 'id');
    }

    /**
     * Get a saved citation style's name from CSL plugin. This is needed, for example, when
     * editor saves `apa` ID but the journal manager later disables this citations style or the plugin.
     * While the plugin is installed, the UI can still show “APA” as a disabled option.
     *
     * @param string $styleId Style ID stored in the body text, e.g. `nlm-citation-sequence` for Vancouver.
     *
     * @return string|null Localized label, or null if the plugin is unavailable or the style is unknown.
     */
    public function getSavedCitationStyleLabel(string $styleId, int $contextId): ?string
    {
        $plugin = PluginRegistry::getPlugin('generic', 'citationstylelanguageplugin');
        if (!$plugin && is_dir(app()->basePath('plugins/generic/citationStyleLanguage'))) {
            $plugin = PluginRegistry::loadPlugin('generic', 'citationStyleLanguage', $contextId);
        }

        foreach ($plugin?->getCitationStyles() ?? [] as $style) {
            if ($this->mapPluginCitationStyleId($style['id']) === $styleId) {
                return $style['title'];
            }
        }
        return null;
    }

    public function mapPluginCitationStyleId(string $id): string
    {
        return BodyText::CITATION_STYLE_ID_MAP[$id] ?? $id;
    }

    public function newBodyTextFromPublication(
        Publication $publication,
        ?Submission $submission = null,
        ?SubmissionFile $submissionFile = null,
    ): BodyText {
        return new BodyText([
            'publication' => $publication,
            'submission' => $submission,
            'submissionFile' => $submissionFile,
        ]);
    }

    /**
     * @brief Get body text by publication IDs
     *
     * @return LazyCollection<int, BodyText>
     */
    public function getByPublicationIds(array $publicationIds): LazyCollection
    {
        return $this->getSubmissionFiles($publicationIds)->map(
            fn (SubmissionFile $file) => $this->newBodyTextFromPublication(
                Repo::publication()->get($file->getData('assocId')),
                Repo::submission()->get($file->getData('submissionId')),
                $file
            )
        );
    }

    /**
     * Delete the submission file associated with the body text, if it exists.
     */
    public function delete(BodyText $bodyText): void
    {
        $file = $bodyText->submissionFile;
        if ($file !== null) {
            Repo::submissionFile()->delete($file);
        }
    }

    /** @return LazyCollection<int, SubmissionFile> */
    public function getSubmissionFiles(array $publicationIds): LazyCollection
    {
        return Repo::submissionFile()
            ->getCollector()
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_BODY_TEXT])
            ->filterByAssoc(Application::ASSOC_TYPE_PUBLICATION, $publicationIds)
            ->getMany();
    }

    /**
     * Save localized body text and, when supplied, the publication's bibliography order.
     *
     * @param array{doc: stdClass, contentLocale: string, citationStyle?: string, citationOrder?: list<int|string>} $data
     */
    public function setBodyText(array $data, int $publicationId): BodyText
    {
        return DB::transaction(function () use ($publicationId, $data) {
            // Also serialize the first save, before a submission file exists to lock.
            DB::table('publications')->where('publication_id', $publicationId)->lockForUpdate()->firstOrFail();
            $publication = Repo::publication()->get($publicationId);
            $file = $this->newBodyTextFromPublication($publication);
            $localizedContent = $file->localizedContent;
            $localizedContent->doc->{$data['contentLocale']} = $data['doc'];
            if (isset($data['citationStyle'])) {
                $localizedContent->citationStyle = $data['citationStyle'];
            }
            $file->bodyTextContent = json_encode($localizedContent, JSON_THROW_ON_ERROR);

            if (isset($data['citationOrder'])) {
                Repo::citation()->syncBibliographyOrder($publicationId, $data['citationOrder']);
            }

            $submission = $file->submission;
            if ($file->submissionFile) {
                $this->updateBodyTextFile($file->submissionFile, $file->bodyTextContent, $submission);
                return $this->newBodyTextFromPublication($publication, $submission);
            }

            $request = Application::get()->getRequest();
            return $this->createBodyTextFile($file->bodyTextContent, $publication, $submission, $request->getContext(), $request->getUser());
        });
    }

    /**
     * Store body text content to file storage
     */
    protected function storeContent(string $bodyText, Submission $submission): int
    {
        $submissionDir = Repo::submissionFile()->getSubmissionDir(
            $submission->getData('contextId'),
            $submission->getId()
        );

        $path = $submissionDir . '/' . uniqid() . '.json';
        $files = app()->get('file');
        // A database rollback cannot remove the JSON file written by addFromString().
        DB::afterRollBack(fn () => $files->fs->delete($path));
        return $files->addFromString($bodyText, $path, 'application/json');
    }

    /**
     * Update existing body text file content
     */
    protected function updateBodyTextFile(
        SubmissionFile $submissionFile,
        string $bodyText,
        Submission $submission,
    ): void {
        $newFileId = $this->storeContent($bodyText, $submission);

        $oldFileId = $submissionFile->getData('fileId');
        Repo::submissionFile()->edit($submissionFile, ['fileId' => $newFileId]);
        DB::afterCommit(fn () => app()->get('file')->delete($oldFileId));
    }

    /**
     * Create new body text file
     */
    protected function createBodyTextFile(
        string $bodyText,
        Publication $publication,
        Submission $submission,
        Context $context,
        User $user,
    ): BodyText {
        $fileId = $this->storeContent($bodyText, $submission);

        $primaryLocale = $context->getPrimaryLocale();
        $allowedLocales = $context->getData('supportedSubmissionLocales');

        $params = [
            'fileId' => $fileId,
            'submissionId' => $submission->getId(),
            'uploaderUserId' => $user->getId(),
            'fileStage' => SubmissionFile::SUBMISSION_FILE_BODY_TEXT,
            'name' => [$primaryLocale => 'bodyText.json'],
            'assocType' => Application::ASSOC_TYPE_PUBLICATION,
            'assocId' => $publication->getId(),
        ];

        $errors = Repo::submissionFile()->validate(
            null,
            $params,
            $allowedLocales,
            $primaryLocale
        );

        if (!empty($errors)) {
            app()->get('file')->delete($fileId);
            throw new Exception(print_r($errors, true));
        }

        $submissionFile = Repo::submissionFile()->newDataObject($params);
        Repo::submissionFile()->add($submissionFile);

        return $this->newBodyTextFromPublication($publication, $submission);
    }

    /**
     * Get all valid file stages
     *
     * Valid file stages should be passed through
     * the hook SubmissionFile::fileStages.
     */
    public function getFileStages(): array
    {
        return [SubmissionFile::SUBMISSION_FILE_BODY_TEXT];
    }

    /**
     * Create a PDF galley or add a revision.
     *
     * @throws \Throwable
     */
    public function createPdfGalley(string $pdf, int $publicationId, ?string $locale = null): Galley
    {
        return $this->createGalleyFile($pdf, $publicationId, 'PDF', 'pdf', 'application/pdf', $locale);
    }

    /**
     * Create an HTML galley or add a revision.
     *
     * @throws \Throwable
     */
    public function createHtmlFile(string $html, int $publicationId, ?string $locale = null): Galley
    {
        return $this->createGalleyFile($html, $publicationId, 'HTML', 'html', 'text/html', $locale);
    }

    /**
     * Store generated content as a galley, preserving previous revisions.
     */
    protected function createGalleyFile(string $content, int $publicationId, string $label, string $extension, string $mimeType, ?string $locale): Galley
    {
        $publication = Repo::publication()->get($publicationId);
        $submission = Repo::submission()->get($publication->getData('submissionId'));
        $context = Application::get()->getRequest()->getContext();
        if (!$context) {
            $contextDao = Application::get()->getContextDAO();
            $context = $contextDao->getById($submission->getData('contextId'));
        }
        $user = Application::get()->getRequest()->getUser();
        $primaryGenres = DAORegistry::getDAO('GenreDAO')->getPrimaryByContextId($context->getId())->toArray();
        // retrieve the submission genre, if it exists in the genres.xml file
        $genre = collect($primaryGenres)->first(fn (Genre $genre) => $genre->getKey() === 'SUBMISSION');

        $submissionDir = Repo::submissionFile()->getSubmissionDir(
            $submission->getData('contextId'),
            $submission->getId()
        );
        $createdPaths = [];
        $primary = $publication->getData('locale');
        $locale ??= $primary;
        $allowedLocales = array_unique([$locale, $primary, ...$context->getSupportedSubmissionLocales()]);
        try {
            $galleyId = DB::transaction(function () use ($content, $mimeType, $submissionDir, &$createdPaths, $submission, $publication, $user, $context, $publicationId, $label, $extension, $genre, $locale, $allowedLocales) {

                // Catch the images referenced in the HTML and rewrite their src attributes to point to the new image supplement file.
                $images = [];
                if ($mimeType === 'text/html') {
                    [$content, $images] = $this->prepareHtmlImages($content, $publicationId, $submission);
                }
                $path = $submissionDir . '/' . uniqid() . '.' . $extension;
                $createdPaths[] = $path;
                $fileId = app()->get('file')->addFromString($content, $path, $mimeType);

                // Check if galley generated from the Editor already exists
                $galleys = Repo::galley()->getCollector()->filterByPublicationIds([$publicationId])->getMany()->collect();
                $galley = $galleys->first(fn (Galley $galley) =>
                    $galley->getData('label') === $label &&
                    $galley->getData('locale') === $locale &&
                    !$galley->getData('urlRemote') &&
                    $galley->getData('generatedFrom') === Representation::GENERATED_FROM_EDITOR);

                // If galley doesn't exist, create a new galley and submission file.
                if (!$galley) {
                    $params = [
                        'fileId' => $fileId,
                        'submissionId' => $submission->getId(),
                        'uploaderUserId' => $user?->getId(),
                        'fileStage' => SubmissionFile::SUBMISSION_FILE_PROOF,
                        'name' => [$context->getPrimaryLocale() => 'bodyText-' . $publicationId . '.' . $extension],
                    ];
                    if ($genre) {
                        $params['genreId'] = $genre->getId();
                    }
                    $errors = Repo::submissionFile()->validate(
                        null,
                        $params,
                        $context->getData('supportedSubmissionLocales'),
                        $context->getPrimaryLocale()
                    );
                    if (!empty($errors)) {
                        throw new Exception(json_encode($errors));
                    }

                    $submissionFile = Repo::submissionFile()->newDataObject($params);
                    $submissionFileId = Repo::submissionFile()->add($submissionFile);

                    $params = [
                        'publicationId' => $publicationId,
                        'label' => $label,
                        'locale' => $locale,
                        'submissionFileId' => $submissionFileId,
                        'isApproved' => false,
                    ];
                    $errors = Repo::galley()->validate(
                        null,
                        $params,
                        $allowedLocales,
                        $context->getPrimaryLocale()
                    );
                    if (!empty($errors)) {
                        throw new Exception(json_encode($errors));
                    }

                    $galley = Repo::galley()->newDataObject($params);
                    $galley->setData('generatedFrom', Representation::GENERATED_FROM_EDITOR);
                    $galleyId = Repo::galley()->add($galley);
                    Repo::submissionFile()->edit(Repo::submissionFile()->get($submissionFileId), [
                        'assocType' => PKPApplication::ASSOC_TYPE_REPRESENTATION,
                        'assocId' => $galleyId,
                    ]);
                } else {
                    $submissionFileId = $galley->getData('submissionFileId');
                    $submissionFile = $submissionFileId
                        ? Repo::submissionFile()->get($submissionFileId)
                        : null;
                    if (
                        !$submissionFile ||
                        (int) $submissionFile->getData('submissionId') !== (int) $submission->getId()
                    ) {
                        throw new ConversionException(ConversionException::INVALID_GALLEY_FILE);
                    }

                    /**
                     * New version of the publication clones galleys and retains their submission files.
                     * Changes in the submission file of the cloned galley will affect the original galley of the previous publication version.
                     * If there is already another galley with the same submission file ID, create a new submission file.
                     */
                    $isShared = Repo::galley()->getCollector()
                        ->filterBySubmissionFileIds([$submissionFileId])
                        ->getMany()
                        ->contains(fn (Galley $other) => $other->getId() !== $galley->getId());

                    $params = ['fileId' => $fileId];
                    $genreId = $submissionFile->getData('genreId') ?: $genre?->getId();
                    if ($genreId !== null) {
                        $params['genreId'] = $genreId;
                    }
                    if ($isShared) {
                        $params += [
                            'submissionId' => $submission->getId(),
                            'uploaderUserId' => $user?->getId(),
                            'fileStage' => SubmissionFile::SUBMISSION_FILE_PROOF,
                            'name' => $submissionFile->getData('name'),
                            'assocType' => PKPApplication::ASSOC_TYPE_REPRESENTATION,
                            'assocId' => $galley->getId(),
                        ];
                    }
                    $errors = Repo::submissionFile()->validate(
                        $isShared ? null : $submissionFile,
                        $params,
                        $context->getData('supportedSubmissionLocales'),
                        $context->getPrimaryLocale()
                    );
                    if (!empty($errors)) {
                        throw new Exception(json_encode($errors));
                    }

                    $galleyParams = ['isApproved' => false];
                    if ($isShared) {
                        $submissionFile = Repo::submissionFile()->newDataObject($params);
                        $submissionFileId = Repo::submissionFile()->add($submissionFile);
                        $galleyParams['submissionFileId'] = $submissionFileId;
                    } else {
                        // Only this galley uses the file, so normal revision handling is safe.
                        Repo::submissionFile()->edit($submissionFile, $params);
                    }

                    $errors = Repo::galley()->validate(
                        $galley,
                        $galleyParams,
                        $allowedLocales,
                        $context->getPrimaryLocale()
                    );
                    if (!empty($errors)) {
                        throw new Exception(json_encode($errors));
                    }
                    $galleyParams['generatedFrom'] = Representation::GENERATED_FROM_EDITOR;
                    Repo::galley()->edit($galley, $galleyParams);
                    $galleyId = $galley->getId();
                }
                $this->attachHtmlImages($submissionFile, $images, $submissionDir, $context, $user, $createdPaths);
                return $galleyId;
            });
        } catch (\Throwable $exception) {
            // The transaction rolls back file records, but not filesystem writes.
            foreach ($createdPaths as $path) {
                try {
                    app()->get('file')->fs->delete($path);
                } catch (\Throwable $cleanupException) {
                    error_log('Unable to clean up generated file ' . $path . ': ' . $cleanupException->getMessage());
                }
            }
            throw $exception;
        }
        if ($mimeType === 'text/html') {
            Cache::forget('htmlArticleGalley-' . $galleyId);
        }

        return Repo::galley()->get($galleyId);
    }

    /**
     * Resolve only this publication's body-text images, without fetching URLs.
     * HTML5 parsing preserves MathJax's SVG namespaces and case-sensitive attributes.
     *
     * @return array{string, array<string, SubmissionFile>}
     */
    protected function prepareHtmlImages(string $html, int $publicationId, Submission $submission): array
    {
        $request = Application::get()->getRequest();
        $baseUrl = $request->getBaseUrl() . '/';
        $bodyText = Repo::bodyText()->getByPublicationIds([$publicationId])->first();

        $sourcesByUrl = []; // ['url' => SubmissionFile]
        $schemaMap = Repo::submissionFile()->getSchemaMap($submission, []);
        $files = $bodyText?->submissionFile
            ? Repo::submissionFile()->getCollector()
                ->filterBySubmissionIds([$submission->getId()])
                ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$bodyText->submissionFile->getId()])
                ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
                ->includeDependentFiles()
                ->getMany()
            : [];
        foreach ($files as $file) {
            if (str_starts_with($file->getData('mimetype'), 'image/')) {
                $url = $schemaMap->map($file)['url'];
                $sourcesByUrl[$this->normalizeImageUrl($url, $baseUrl)] = $file;
            }
        }

        $parser = new HTML5();
        $document = $parser->loadHTML($html);
        $images = [];

        // Iterate through all <img> elements in the HTML document and rewrite their src attributes to point to the new image supplement file.
        foreach ($document->getElementsByTagName('img') as $image) {
            $src = $image->getAttribute('src');
            if (!$src || str_starts_with($src, 'data:')) {
                continue;
            }
            $url = $this->normalizeImageUrl($src, $baseUrl);
            $source = $sourcesByUrl[$url] ?? null;
            if (!$source) {
                // Only images attached to this body text are copied; local files from elsewhere are rejected.
                $uri = new Uri($url);
                parse_str($uri->getQuery(), $query);
                $base = new Uri($baseUrl);
                if (isset($query['submissionFileId']) && $uri->getScheme() === $base->getScheme() && $uri->getAuthority() === $base->getAuthority()) {
                    throw new ConversionException(ConversionException::IMAGE_NOT_ATTACHED);
                }
                if (!in_array($uri->getScheme(), ['http', 'https'], true)) {
                    throw new ConversionException(ConversionException::IMAGE_NOT_EXPORTABLE);
                }
                // Explicit external/public image URLs are left unchanged.
                continue;
            }
            $name = app()->get('file')->formatFilename(
                $source->getData('path'),
                'figure-' . $source->getId() . '-' . $source->getData('fileId')
            );
            $image->setAttribute('src', $name);
            $images[$name] = $source;
            for ($parent = $image->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode) {
                if ($parent->localName === 'figure') {
                    $parent->setAttribute('data-src', $name);
                    break;
                }
            }
        }
        return [$parser->saveHTML($document), $images];
    }

    /**
     * Make image URLs comparable by putting them into a consistent form
     */
    protected function normalizeImageUrl(string $url, string $baseUrl): string
    {
        $uri = UriResolver::resolve(new Uri($baseUrl), new Uri($url));
        parse_str($uri->getQuery(), $query);
        ksort($query);
        return (string) $uri->withFragment('')->withQuery(http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Copy SubmissionFile representing images and attach them to the HTML file as dependent files.
     *
     * @param array<string, SubmissionFile> $images
     * @param string[] $createdPaths Paths to remove if the conversion rolls back
     */
    protected function attachHtmlImages(SubmissionFile $htmlFile, array $images, string $submissionDir, Context $context, ?User $user, array &$createdPaths): void
    {
        if (!$images) {
            return;
        }
        // retrieve the image genre, if it exists in the genres.xml file
        $imageGenre = DAORegistry::getDAO('GenreDAO')->getByKey('IMAGE', $context->getId());
        $existingNames = Repo::submissionFile()->getCollector()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$htmlFile->getId()])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
            ->includeDependentFiles()
            ->getMany()
            ->flatMap(fn (SubmissionFile $file) => array_values($file->getData('name') ?? []))
            ->all();
        foreach ($images as $name => $source) {

            // Avoid copying the same image multiple times on every HTML export
            if (in_array($name, $existingNames, true)) {
                continue;
            }
            $path = $submissionDir . '/' . uniqid('figure-', true) . '.' . pathinfo($name, PATHINFO_EXTENSION);
            $createdPaths[] = $path;
            $fileId = app()->get('file')->addFromString(
                app()->get('file')->fs->read($source->getData('path')),
                $path,
                $source->getData('mimetype')
            );
            $params = [
                'fileId' => $fileId,
                'submissionId' => $htmlFile->getData('submissionId'),
                'uploaderUserId' => $user?->getId(),
                'fileStage' => SubmissionFile::SUBMISSION_FILE_DEPENDENT,
                'assocType' => Application::ASSOC_TYPE_SUBMISSION_FILE,
                'assocId' => $htmlFile->getId(),
                'name' => array_fill_keys($context->getData('supportedSubmissionLocales'), $name),
            ];
            $genreId = $source->getData('genreId') ?: $imageGenre?->getId();
            if ($genreId !== null) {
                $params['genreId'] = $genreId;
            }
            $errors = Repo::submissionFile()->validate(null, $params, $context->getData('supportedSubmissionLocales'), $context->getPrimaryLocale());
            if ($errors) {
                throw new \RuntimeException(
                    'Unable to validate a generated HTML image attachment: '
                    . json_encode($errors)
                );
            }
            Repo::submissionFile()->add(Repo::submissionFile()->newDataObject($params));
        }
    }

}
