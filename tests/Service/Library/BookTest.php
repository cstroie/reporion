<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Service\Library;

use Reporion\Auth\Grant;
use Reporion\Auth\GrantRole;
use Reporion\Auth\User;
use Reporion\Index\Sqlite;
use Reporion\Service\Library\Book;
use Reporion\Service\Library\Extractor;
use Reporion\Service\Library\PassageSearch;
use Reporion\Storage\FileTree;
use Reporion\Tests\Storage\StorageTestCase;

/** A book into the library as a head page and its chapters (D68); synthetic text only */
final class BookTest extends StorageTestCase
{
    public function testThePdfOutlineGivesTheTopLevelBookmarksInPageOrder(): void
    {
        $xml = '<pdf2xml><page number="1"></page><outline><item page="9">Chest</item><outline><item page="10">Lung</item></outline><item page="3">Neuro &amp; spine</item></outline></pdf2xml>';
        self::assertSame([['title' => 'Neuro & spine', 'page' => 3], ['title' => 'Chest', 'page' => 9]], Book::outline($xml));
        self::assertSame([], Book::outline('<pdf2xml></pdf2xml>'));
    }

    public function testWithoutBookmarksAPageOpeningInALargeFontStartsAChapter(): void
    {
        $body = str_repeat('<text top="300" left="10" width="400" height="12" font="1">body text line here</text>', 20);
        $xml = '<fontspec id="1" size="10"/><fontspec id="2" size="24"/>'
            . '<page number="1"><text top="100" left="10" width="400" height="30" font="2">Neuroradiology</text>' . $body . '</page>'
            . '<page number="2"><text top="100" left="10" width="400" height="12" font="1">continued</text>' . $body . '</page>'
            . '<page number="3"><text top="90" left="10" width="400" height="30" font="2">Chest</text>' . $body . '</page>';
        self::assertSame([['title' => 'Neuroradiology', 'page' => 1], ['title' => 'Chest', 'page' => 3]], Book::largeFontStarts($xml));
    }

    public function testTheTextIsCutWhereEachChapterPageStarts(): void
    {
        $long = str_repeat('Words of a chapter. ', 40);
        $body = "Preface. {$long}\n\n*— p. 2 —*\n\n# One\n\n{$long}\n\n*— p. 3 —*\n\n{$long}\n\n*— p. 4 —*\n\n# Two\n\n{$long}";
        $chapters = Book::splitByPages($body, [['title' => 'One', 'page' => 2], ['title' => 'Two', 'page' => 4]], 5);
        self::assertSame(['Front matter', 'One', 'Two'], array_column($chapters, 'title'));
        self::assertSame([[1, 1], [2, 3], [4, 5]], array_map(static fn (array $c): array => [$c['from'], $c['to']], $chapters));
        self::assertStringStartsWith('*— p. 2 —*', $chapters[1]['text']);
    }

    public function testMarkdownIsCutAtItsTopHeadingsAndShortPartsJoinTheNext(): void
    {
        $long = str_repeat('Words of a chapter. ', 40);
        $chapters = Book::joinShort(Book::splitByHeadings("# Part I\n\n# Brain\n\n{$long}\n\n## Tumours\n\n{$long}\n\n# Spine\n\n{$long}"));
        self::assertSame(['Brain', 'Spine'], array_column($chapters, 'title'));
        self::assertStringContainsString('# Part I', $chapters[0]['text'], 'a part title page joins its first chapter');
    }

    public function testABookIsWrittenAsAHeadAndChaptersResumablyAndFoundBySection(): void
    {
        $index = new Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 3) . '/migrations');
        $storage = new FileTree($this->dataRoot, $index);
        $book = new Book($storage, new Extractor($this->dataRoot . '/tmp'));
        $filler = str_repeat('Sequences and parameters are listed for each field strength. ', 30);
        $read = $book->read([['name' => 'neuro.md', 'bytes' => "# Demyelinating disease\n\n## Multiple sclerosis\n\n{$filler}\n\n### MRI protocol\n\n{$filler}\n\n# Infection\n\n{$filler}\n"]], 'Neuroradiology');
        self::assertCount(2, $read['chapters']);

        $dry = $book->write($read, [], 'neuro2024', ['neuro'], null, 'owner', dryRun: true);
        self::assertSame(['would_write', 'would_write'], array_column($dry['chapters'], 'status'));
        self::assertFalse($storage->isPathTaken('library:neuro2024'));

        $done = $book->write($read, ['publisher' => 'Somewhere'], 'neuro2024', ['neuro'], null, 'owner');
        self::assertSame(['library:neuro2024:01-demyelinating-disease', 'library:neuro2024:02-infection'], array_column($done['chapters'], 'path'));
        $head = $storage->read('library:neuro2024');
        self::assertSame('chapters', $head->frontmatter['children']);
        self::assertSame('book', $head->frontmatter['csl']['type']);
        $chapter = $storage->read('library:neuro2024:01-demyelinating-disease');
        self::assertSame('private', $chapter->frontmatter['visibility']);
        self::assertSame('Neuroradiology', $chapter->frontmatter['csl']['container-title']);

        $again = $book->write($read, [], 'neuro2024', [], null, 'owner');
        self::assertSame(['kept', 'kept'], array_column($again['chapters'], 'status'), 'resumed: nothing written twice');

        $reader = new User('reader', '', false, [new Grant('library', GrantRole::Viewer)], true, 'now', 'now');
        $found = (new PassageSearch(null, $index))->find([], null, ['protocol', 'sclerosis'], 100000, '', $reader);
        self::assertStringStartsWith('[Neuroradiology > Demyelinating disease > Multiple sclerosis', $found['passages'][0]['text']);
    }

    public function testAChapterHoldingAPatientsCnpIsLeftOut(): void
    {
        $index = new Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 3) . '/migrations');
        $storage = new FileTree($this->dataRoot, $index);
        $book = new Book($storage, new Extractor($this->dataRoot . '/tmp'));
        $filler = str_repeat('Words of a chapter. ', 40);
        // A synthetic CNP with a valid check digit
        $cnp = self::cnp();
        $read = ['title' => 'T', 'pages' => 0, 'by' => 'headings', 'ext' => 'md', 'chapters' => [
            ['title' => 'One', 'text' => $filler, 'from' => null, 'to' => null],
            ['title' => 'Two', 'text' => $filler . ' ' . $cnp, 'from' => null, 'to' => null],
        ]];
        $done = $book->write($read, [], 'tbook', [], null, 'owner');
        self::assertSame(['written', 'refused_patient_data'], array_column($done['chapters'], 'status'));
        self::assertFalse($storage->isPathTaken('library:tbook:02-two'));
    }

    private static function cnp(): string
    {
        $base = '190010141000';
        $weights = '279146358279';
        $sum = 0;
        for ($i = 0; $i < 12; ++$i) {
            $sum += (int) $base[$i] * (int) $weights[$i];
        }
        $check = $sum % 11;

        return $base . ($check === 10 ? 1 : $check);
    }
}
