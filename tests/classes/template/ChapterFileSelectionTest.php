<?php

/**
 * @file tests/classes/template/ChapterFileSelectionTest.php
 *
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace PKP\tests\classes\template;

use PKP\db\DAORegistry;
use PKP\submission\Genre;
use PKP\submission\GenreDAO;
use PKP\template\PKPTemplateManager;
use PKP\tests\PKPTestCase;
use ReflectionClass;

class ChapterFileSelectionTest extends PKPTestCase
{
    protected function getMockedDAOs(): array
    {
        return ['GenreDAO'];
    }

    public function testChapterListsReuseGenreLookupsAndPreserveFileOrder(): void
    {
        $dao = new class extends GenreDAO {
            public array $lookups = [];

            public function getById($genreId, ?int $contextId = null)
            {
                $this->lookups[] = $genreId;
                $genre = new Genre();
                $genre->setDependent($genreId === 2);
                return $genre;
            }
        };
        DAORegistry::registerDAO('GenreDAO', $dao);

        $file = static fn (int $genreId, ?int $chapterId) => new class ($genreId, $chapterId) {
            public function __construct(private int $genreId, private ?int $chapterId)
            {
            }

            public function getGenreId(): int
            {
                return $this->genreId;
            }

            public function getChapterId(): ?int
            {
                return $this->chapterId;
            }
        };

        $chapterOne = $file(1, 10);
        $chapterTwo = $file(1, 20);
        $chapterOneSecondFile = $file(1, 10);
        $dependentFile = $file(2, 10);
        $bookFile = $file(1, null);

        $manager = (new ReflectionClass(PKPTemplateManager::class))->newInstanceWithoutConstructor();
        $smarty = new class {
            public array $files = [];

            public function assign(string $name, array $value): void
            {
                $this->files = $value;
            }
        };
        $params = [
            'assign' => 'files',
            'files' => [$chapterOne, $chapterTwo, $chapterOneSecondFile, $dependentFile, $bookFile],
            'by' => 'chapter',
        ];

        $expectedLists = [
            10 => [$chapterOne, $chapterOneSecondFile],
            20 => [$chapterTwo],
            0 => [$bookFile],
            'any' => [$chapterOne, $chapterTwo, $chapterOneSecondFile],
        ];
        foreach ($expectedLists as $chapterId => $expected) {
            $manager->smartyPluckFiles($params + ['value' => $chapterId], $smarty);
            self::assertSame($expected, $smarty->files);
        }

        self::assertSame([1, 2], $dao->lookups);
    }
}
