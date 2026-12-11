<?php

/**
 * @file tests/classes/bodyText/BodyTextTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class BodyTextTest
 *
 * @brief Tests for file-backed body text, its translations, and citation style selection.
 */

namespace PKP\tests\classes\bodyText;

use APP\core\Application;
use APP\core\Request;
use APP\publication\Publication;
use APP\publication\Repository as PublicationRepository;
use APP\submission\Repository as SubmissionRepository;
use APP\submission\Submission;
use APP\submissionFile\Repository as SubmissionFileRepository;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request as IlluminateRequest;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\API\v1\bodyText\formRequests\SaveBodyText;
use PKP\API\v1\bodyText\resources\BodyTextResource;
use PKP\bodyText\BodyText;
use PKP\bodyText\Repository;
use PKP\core\Registry;
use PKP\plugins\GenericPlugin;
use PKP\submissionFile\exceptions\UnableToCreateFileContentException;
use PKP\submissionFile\SubmissionFile;
use PKP\tests\PKPTestCase;

#[CoversClass(BodyText::class)]
#[CoversClass(BodyTextResource::class)]
#[CoversClass(Repository::class)]
class BodyTextTest extends PKPTestCase
{
    private function publication(string $locale = 'en'): Publication
    {
        $publication = new Publication();
        $publication->setData('locale', $locale);
        return $publication;
    }

    private function mockRequestContext(): void
    {
        $context = Application::getContextDAO()->newDataObject();
        $context->setData('supportedSubmissionLocales', ['en']);
        $request = $this->createStub(Request::class);
        $request->method('getContext')->willReturn($context);
        Registry::set('request', $request);
    }

    protected function getMockedContainerKeys(): array
    {
        return [Repository::class, SubmissionFileRepository::class, PublicationRepository::class, SubmissionRepository::class];
    }

    protected function getMockedRegistryKeys(): array
    {
        return [...parent::getMockedRegistryKeys(), 'plugins', 'request'];
    }

    public static function citationStyleOrders(): array
    {
        $abnt = 'associacao-brasileira-de-normas-tecnicas';
        return [
            'IEEE enabled' => [[$abnt, 'apa', 'ieee'], ['ieee', $abnt, 'apa']],
            'IEEE already first' => [['ieee', 'apa'], ['ieee', 'apa']],
            'IEEE disabled' => [[$abnt, 'apa'], [$abnt, 'apa']],
            'renamed CSL file' => [['vancouver'], ['nlm-citation-sequence']],
            'no enabled styles' => [[], []],
        ];
    }

    #[DataProvider('citationStyleOrders')]
    public function testDefaultStyleComesFirstOnlyWhenEnabled(array $enabled, array $expected): void
    {
        $plugin = Mockery::mock(GenericPlugin::class);
        $plugin->shouldReceive('getEnabled')->with(1)->andReturn(true);
        $plugin->shouldReceive('getEnabledCitationStyles')->with(1)->andReturn(
            array_map(static fn (string $id): array => ['id' => $id, 'title' => "Title for {$id}"], $enabled)
        );
        $plugins = ['generic' => ['citationstylelanguageplugin' => $plugin]];
        Registry::set('plugins', $plugins);

        $repository = new Repository();
        self::assertSame($expected, $repository->getCitationStyleIds(1));
        $styles = $repository->getCitationStyles(1);
        foreach ($enabled as $pluginId) {
            self::assertContains(['id' => $repository->mapPluginCitationStyleId($pluginId), 'label' => "Title for {$pluginId}"], $styles);
        }
    }

    public function testMissingCitationStylePluginOffersOnlyIeee(): void
    {
        $plugins = ['generic' => []];
        Registry::set('plugins', $plugins);
        self::assertSame([['id' => 'ieee', 'label' => 'IEEE']], (new Repository())->getCitationStyles(1));
    }

    public function testDisabledPluginLabelsSavedStylesWithoutOfferingThem(): void
    {
        $plugin = Mockery::mock(GenericPlugin::class);
        $plugin->shouldReceive('getEnabled')->with(1)->andReturn(false);
        $plugin->shouldReceive('getCitationStyles')->andReturn([['id' => 'vancouver', 'title' => 'Localized Vancouver']]);
        $plugins = ['generic' => ['citationstylelanguageplugin' => $plugin]];
        Registry::set('plugins', $plugins);

        $repository = new Repository();
        self::assertSame(['ieee'], $repository->getCitationStyleIds(1));
        self::assertSame('Localized Vancouver', $repository->getSavedCitationStyleLabel('nlm-citation-sequence', 1));
        self::assertNull($repository->getSavedCitationStyleLabel('unknown', 1));
    }

    public function testResourceUsesSubmissionContextForCitationStylesBeforeFirstSave(): void
    {
        $this->mockRequestContext();
        $submission = new Submission();
        $submission->setData('contextId', 42);
        $styles = [['id' => 'apa', 'label' => 'APA']];
        $repository = $this->createMock(Repository::class);
        $repository->expects($this->once())
            ->method('getCitationStyles')
            ->with(42)
            ->willReturn($styles);
        app()->instance(Repository::class, $repository);

        $bodyText = new BodyText(['publication' => $this->publication(), 'submission' => $submission]);
        $data = (new BodyTextResource($bodyText))->resolve(new IlluminateRequest());
        self::assertSame($styles, $data['citationStyles']);
    }

    public function testBibliographyHeadingFollowsTheSelectedTranslation(): void
    {
        $this->mockRequestContext();
        $submission = new Submission();
        $submission->setData('contextId', 42);
        app()->instance(Repository::class, $this->createStub(Repository::class));
        $bodyText = new BodyText(['publication' => $this->publication('fr_CA'), 'submission' => $submission]);

        // The publication's language is the default, even before the first save.
        $data = (new BodyTextResource($bodyText))->resolve(new IlluminateRequest());
        self::assertSame(__('submission.citations', locale: 'fr_CA'), $data['bibliographyHeading']);

        $bodyText->contentLocale = 'en';
        $translation = (new BodyTextResource($bodyText))->resolve(new IlluminateRequest());
        self::assertSame(__('submission.citations', locale: 'en'), $translation['bibliographyHeading']);
        self::assertNotSame($data['bibliographyHeading'], $translation['bibliographyHeading']);
    }

    public function testGetByPublicationIdsLoadsMatchingSubmissions(): void
    {
        $files = [];
        $publications = [];
        $expected = [];
        foreach ([41 => 1, 42 => 2] as $publicationId => $submissionId) {
            $publications[$publicationId] = $this->publication();
            $publications[$publicationId]->setData('submissionId', $submissionId);
            $file = new SubmissionFile();
            $file->setData('assocId', $publicationId);
            $file->setData('submissionId', $submissionId);
            $files[] = $file;
            $expected[$submissionId] = new Submission();
            $expected[$submissionId]->setId($submissionId);
        }

        $publicationRepository = $this->createStub(PublicationRepository::class);
        $publicationRepository->method('get')->willReturnCallback(fn (int $id) => $publications[$id]);
        app()->instance(PublicationRepository::class, $publicationRepository);
        $submissions = $this->createMock(SubmissionRepository::class);
        $submissions->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(fn (int $id) => $expected[$id]);
        app()->instance(SubmissionRepository::class, $submissions);
        $repository = $this->getMockBuilder(Repository::class)
            ->onlyMethods(['getSubmissionFiles'])
            ->getMock();
        $repository->method('getSubmissionFiles')->willReturn(new LazyCollection($files));

        [$first, $second] = $repository->getByPublicationIds([41, 42])->all();
        self::assertSame($publications[41], $first->publication);
        self::assertSame($files[0], $first->submissionFile);
        self::assertSame($expected[1], $first->submission);
        self::assertSame($publications[42], $second->publication);
        self::assertSame($files[1], $second->submissionFile);
        self::assertSame($expected[2], $second->submission);
    }

    public static function fileReadScenarios(): array
    {
        return [
            'readable file, error accessed first' => [true, false],
            'unreadable file, error accessed first' => [true, true],
            'unreadable file, content accessed first' => [false, true],
        ];
    }

    #[DataProvider('fileReadScenarios')]
    public function testContentAndErrorShareOneLazyFileRead(bool $errorFirst, bool $unreadable): void
    {
        $publication = $this->publication();
        $publication->setId(42);
        $model = new BodyText(['publication' => $publication]);
        self::assertSame($publication, $model->publication);
        $file = new SubmissionFile();
        $lookup = $this->createMock(Repository::class);
        $lookup->expects($this->once())
            ->method('getSubmissionFiles')
            ->with([42])
            ->willReturn(new LazyCollection([$file]));
        app()->instance(Repository::class, $lookup);
        self::assertSame($file, $model->submissionFile);

        $files = $this->createMock(SubmissionFileRepository::class);
        $read = $files->expects($this->once())->method('getSubmissionFileContent')->with($file);
        app()->instance(SubmissionFileRepository::class, $files);
        $json = '{"doc":{"en":{"type":"doc"}}}';
        $error = null;
        if ($unreadable) {
            $exception = new UnableToCreateFileContentException('missing.json');
            $read->willThrowException($exception);
            $error = $exception->getMessage();
        } else {
            $read->willReturn($json);
        }

        if ($errorFirst) {
            self::assertSame($error, $model->loadingContentError);
        }
        self::assertSame($unreadable ? null : $json, $model->bodyTextContent);
        self::assertSame($error, $model->loadingContentError);
        if (!$unreadable) {
            self::assertSame(['en'], $model->locales);
        }
    }

    public static function legacyDocuments(): array
    {
        $doc = (object) ['type' => 'doc', 'content' => [], 'attrs' => new \stdClass()];
        return [
            'bare document' => [$doc, null],
            'document with shared style' => [(object) ['doc' => $doc, 'citationStyle' => 'apa'], 'apa'],
        ];
    }

    #[DataProvider('legacyDocuments')]
    public function testLegacyDocumentIsReadAsPrimaryTranslation(\stdClass $input, ?string $style): void
    {
        $json = json_encode($input, JSON_THROW_ON_ERROR);
        $content = new BodyText(['publication' => $this->publication('fr_CA')]);
        $content->bodyTextContent = $json;
        self::assertEquals($input->doc ?? $input, $content->localizedContent->doc->fr_CA);
        self::assertSame($json, $content->bodyTextContent);
        $payload = json_decode($content->editorContent, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($input->doc ?? $input, $payload->doc);
        self::assertSame(['fr_CA'], $content->locales);
        self::assertSame($style, $payload->citationStyle ?? null);
    }

    public function testLocalizedFileRoundTripsWithoutNestingLocaleKeys(): void
    {
        $json = '{"doc":{"en":{"type":"doc"},"fr_CA":{"type":"doc","attrs":{}}},"citationStyle":"apa"}';
        $content = new BodyText(['publication' => $this->publication()]);
        $content->bodyTextContent = $json;
        self::assertTrue($content->hasTranslation('fr_CA'));
        self::assertFalse($content->hasTranslation('de'));
        $content->contentLocale = 'fr_CA';
        self::assertJsonStringEqualsJsonString('{"doc":{"type":"doc","attrs":{}},"citationStyle":"apa"}', $content->editorContent);
        $content->contentLocale = 'de';
        self::assertJsonStringEqualsJsonString('{"doc":null,"citationStyle":"apa"}', $content->editorContent);
        self::assertSame($json, $content->bodyTextContent);
    }

    public function testJsonSaveKeepsEditorAttributesAndContent(): void
    {
        $json = '{"doc":{"type":"doc","attrs":{},"content":[{"type":"paragraph","content":[{"type":"text","text":"Hello "}]},{"type":"paragraph","content":[]}]}}';
        $this->mockRequestContext();
        $request = SaveBodyText::create('/?contentLocale=en', 'PUT', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
        $data = app(Pipeline::class)->send($request)
            ->through([TrimStrings::class, ConvertEmptyStringsToNull::class])
            ->then(fn ($request) => app('validator')->make($request->validationData(), $request->rules())->validated());
        self::assertSame('en', $data['contentLocale']);
        self::assertSame($json, json_encode(['doc' => $data['doc']], JSON_THROW_ON_ERROR));
    }

    public function testSaveRequiresAQueryLocale(): void
    {
        $request = SaveBodyText::create('/', 'PUT', server: ['CONTENT_TYPE' => 'application/json'], content: '{"doc":{"type":"doc"},"contentLocale":"en"}');
        $validator = app('validator')->make($request->validationData(), $request->rules());
        self::assertSame(['contentLocale'], $validator->errors()->keys());
    }

    public function testUnreadableContentIsNotTreatedAsANewDocument(): void
    {
        $file = new BodyText(['publication' => $this->publication()]);
        $file->bodyTextContent = null;
        $this->expectException(\JsonException::class);
        $file->getAttribute('localizedContent');
    }

    public static function translationSaves(): array
    {
        $stored = '{"doc":{"en":{"type":"doc"},"fr_CA":{"type":"doc"}},"metadata":{},"citationStyle":"apa"}';
        return [
            'first translation without style' => ['{"doc":{}}', [], '{"doc":{"fr_CA":{"type":"doc","content":[]}}}'],
            'keep existing style' => [$stored, [], '{"doc":{"en":{"type":"doc"},"fr_CA":{"type":"doc","content":[]}},"metadata":{},"citationStyle":"apa"}'],
            'change shared style' => [$stored, ['citationStyle' => 'ieee'], '{"doc":{"en":{"type":"doc"},"fr_CA":{"type":"doc","content":[]}},"metadata":{},"citationStyle":"ieee"}'],
        ];
    }

    #[DataProvider('translationSaves')]
    public function testSaveMergesSelectedTranslation(string $stored, array $options, string $expected): void
    {
        $publication = $this->publication();
        $publication->setId(42);
        $publication->setData('submissionId', 1);
        $publications = $this->createStub(PublicationRepository::class);
        $publications->method('get')->willReturn($publication);
        app()->instance(PublicationRepository::class, $publications);
        $submission = new Submission();
        $submissions = $this->createMock(SubmissionRepository::class);
        $submissions->expects($this->once())
            ->method('get')
            ->with(1)
            ->willReturn($submission);
        app()->instance(SubmissionRepository::class, $submissions);

        $file = new SubmissionFile();
        $files = $this->createStub(SubmissionFileRepository::class);
        $files->method('getSubmissionFileContent')->willReturn($stored);
        app()->instance(SubmissionFileRepository::class, $files);
        $repository = $this->getMockBuilder(Repository::class)
            ->onlyMethods(['getSubmissionFiles', 'updateBodyTextFile'])
            ->getMock();
        app()->instance(Repository::class, $repository);
        $repository->method('getSubmissionFiles')->willReturn(new LazyCollection([$file]));
        $repository->expects($this->once())
            ->method('updateBodyTextFile')
            ->with($file, $expected, $this->isInstanceOf(Submission::class));

        $database = DB::getFacadeRoot();
        try {
            DB::shouldReceive('transaction')->once()->andReturnUsing(fn ($save) => $save());
            DB::shouldReceive('table->where->lockForUpdate->firstOrFail')->once();
            $saved = $repository->setBodyText(['contentLocale' => 'fr_CA', 'doc' => (object) ['type' => 'doc', 'content' => []], ...$options], 42);
            self::assertSame($submission, $saved->submission);
        } finally {
            DB::swap($database);
        }
    }

    public function testEloquentSaveCannotWriteToATable(): void
    {
        $bodyText = new BodyText(['publication' => $this->publication()]);
        $this->expectException(\LogicException::class);
        $bodyText->save();
    }
}
