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

use APP\publication\Publication;
use APP\submissionFile\Repository as SubmissionFileRepository;
use Illuminate\Support\LazyCollection;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\bodyText\BodyText;
use PKP\bodyText\Repository;
use PKP\core\Registry;
use PKP\plugins\GenericPlugin;
use PKP\submissionFile\exceptions\UnableToCreateFileContentException;
use PKP\submissionFile\SubmissionFile;
use PKP\tests\PKPTestCase;

#[CoversClass(BodyText::class)]
#[CoversClass(Repository::class)]
class BodyTextTest extends PKPTestCase
{
    private function publication(string $locale = 'en'): Publication
    {
        $publication = new Publication();
        $publication->setData('locale', $locale);
        return $publication;
    }

    protected function getMockedContainerKeys(): array
    {
        return [Repository::class, SubmissionFileRepository::class];
    }

    protected function getMockedRegistryKeys(): array
    {
        return [...parent::getMockedRegistryKeys(), 'plugins'];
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
            $model->replaceTranslation('fr_CA', (object) ['type' => 'doc']);
            self::assertSame(['en', 'fr_CA'], $model->locales);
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
        self::assertJsonStringEqualsJsonString('{"doc":{"type":"doc","content":[]},"citationStyle":"apa"}', $content->editorContent);
        self::assertSame($json, $content->bodyTextContent);
    }

    public function testReplacingATranslationPreservesOtherDocumentsAndMetadata(): void
    {
        $content = new BodyText(['publication' => $this->publication()]);
        $content->bodyTextContent = '{"doc":{"fr_CA":{"type":"doc"}},"metadata":{},"citationStyle":"apa"}';
        $content->replaceTranslation('en', (object) ['type' => 'doc', 'content' => []]);
        self::assertJsonStringEqualsJsonString(
            '{"doc":{"fr_CA":{"type":"doc"},"en":{"type":"doc","content":[]}},"metadata":{},"citationStyle":"apa"}',
            $content->bodyTextContent
        );
        $content->replaceTranslation('en', (object) ['type' => 'doc'], 'ieee');
        $content->contentLocale = 'fr_CA';
        self::assertJsonStringEqualsJsonString('{"doc":{"type":"doc"},"metadata":{},"citationStyle":"ieee"}', $content->editorContent);
    }

    public function testUnreadableContentIsNotTreatedAsANewDocument(): void
    {
        $file = new BodyText(['publication' => $this->publication()]);
        $file->bodyTextContent = null;
        $this->expectException(\JsonException::class);
        $file->replaceTranslation('en', (object) ['type' => 'doc']);
    }

    public function testFirstTranslationLeavesUnselectedCitationStyleUnset(): void
    {
        $bodyText = new BodyText(['publication' => $this->publication()]);
        self::assertSame([], $bodyText->locales);
        $bodyText->replaceTranslation('fr_CA', (object) ['type' => 'doc']);
        self::assertSame(['fr_CA'], $bodyText->locales);
        self::assertTrue($bodyText->hasTranslation('fr_CA'));
        self::assertJsonStringEqualsJsonString('{"doc":{"fr_CA":{"type":"doc"}}}', $bodyText->bodyTextContent);
    }

    public function testEloquentSaveCannotWriteToATable(): void
    {
        $bodyText = new BodyText(['publication' => $this->publication()]);
        $this->expectException(\LogicException::class);
        $bodyText->save();
    }
}
