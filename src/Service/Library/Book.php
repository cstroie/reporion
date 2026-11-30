<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Service\Library;

use Reporion\Exception\LibraryException;
use Reporion\Exception\PageNotFoundException;
use Reporion\Storage\StorageInterface;
use Reporion\Support\CitationKey;
use Reporion\Support\Slug;
use Reporion\Support\SourceText;

/**
 * A large book in the library (D68, 2026-11-30): too long for one page or one request, so it is a
 * head page `library:{key}` (the record, the original, the table of contents, `children:
 * chapters`, D61) and one private page per chapter `library:{key}:{nn}-{slug}` (`book`, a CSL
 * record of `type: chapter` whose `container-title` is the book). Each chapter is indexed like any
 * source; its passages carry "Book > Chapter > Section" (Support\SourcePassages) and a hit is
 * widened to its section (PassageSearch::widen()).
 *
 * Chapters are found by the PDF's bookmarks, else by the pages that open with a large font, else
 * (EPUB, HTML, Markdown, a folder of them) by the text's top headings or one file a chapter.
 * Writing is resumable (run again with the same `--key`): a chapter page already there is left as it is. A chapter holding a
 * patient's CNP is refused and left out (invariants 8, 10).
 */
final class Book
{
    /** A chapter shorter than this, markers aside, joins the next one (a part title page) */
    private const MIN_CHARS = 400;

    /** A page opens a chapter when its first line is at least this many times the body's font size */
    private const HEADING_RATIO = 1.6;

    public function __construct(
        private readonly StorageInterface $storage,
        private readonly Extractor $extractor,
        private readonly string $namespace = 'library',
    ) {
    }

    /**
     * The book read and cut into chapters; nothing written
     *
     * @param list<array{name: string, bytes: string}> $files one file, or a folder's files in order
     *
     * @return array{title: string, pages: int, by: string, ext: string, chapters: list<array{title: string, text: string, from: ?int, to: ?int}>}
     *
     * @throws LibraryException
     */
    public function read(array $files, ?string $title = null): array
    {
        if ($files === []) {
            throw new LibraryException(LibraryException::INVALID);
        }
        if (\count($files) > 1) {
            $chapters = [];
            foreach ($files as $file) {
                $ext = Extractor::extensionOf($file['name']) ?? throw new LibraryException(LibraryException::UNSUPPORTED);
                $text = $this->extractor->extract($file['bytes'], $ext)->body;
                $chapters[] = ['title' => self::titleOf($text) ?? pathinfo($file['name'], PATHINFO_FILENAME), 'text' => $text, 'from' => null, 'to' => null];
            }

            return ['title' => $title ?? 'Book', 'pages' => 0, 'by' => 'files', 'ext' => 'md', 'chapters' => self::joinShort($chapters)];
        }
        $file = $files[0];
        $ext = Extractor::extensionOf($file['name']) ?? throw new LibraryException(LibraryException::UNSUPPORTED);
        $extracted = $this->extractor->extract($file['bytes'], $ext);
        $title ??= \is_string($extracted->info['Title'] ?? null) && trim($extracted->info['Title']) !== '' ? trim($extracted->info['Title']) : (self::titleOf($extracted->body) ?? pathinfo($file['name'], PATHINFO_FILENAME));
        if ($ext === 'pdf') {
            $xml = $this->extractor->layoutXml($file['bytes']);
            $starts = self::outline($xml);
            $by = 'bookmarks';
            if (\count($starts) < 2) {
                $starts = self::largeFontStarts($xml);
                $by = 'headings';
            }
            $chapters = \count($starts) >= 2 ? self::splitByPages($extracted->body, $starts, $extracted->pages) : [];

            return ['title' => $title, 'pages' => $extracted->pages, 'by' => $chapters === [] ? 'none' : $by, 'ext' => $ext, 'chapters' => $chapters === [] ? [['title' => $title, 'text' => $extracted->body, 'from' => 1, 'to' => $extracted->pages]] : self::joinShort($chapters)];
        }
        $chapters = self::splitByHeadings($extracted->body);

        return ['title' => $title, 'pages' => $extracted->pages, 'by' => 'headings', 'ext' => $ext, 'chapters' => self::joinShort($chapters)];
    }

    /**
     * The book written: its head page, then each chapter not there yet
     *
     * @param array{title: string, pages: int, by: string, ext: string, chapters: list<array{title: string, text: string, from: ?int, to: ?int}>} $book read()'s
     * @param array<string, mixed>                                                                                                         $csl  the record (title, author, issued, publisher, ISBN…)
     * @param list<string>                                                                                                                 $tags
     * @param ?array{bytes: string, ext: string, name: string}                                                                             $original
     *
     * @return array{key: string, head: string, created: bool, chapters: list<array{path: string, title: string, status: string}>}
     *
     * @throws LibraryException DUPLICATE when the key is a page that is no book
     */
    public function write(array $book, array $csl, ?string $key, array $tags, ?array $original, string $actor, bool $dryRun = false): array
    {
        $csl = ['type' => 'book', 'title' => $book['title']] + array_filter($csl, static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []);
        $key = $key !== null && trim($key) !== '' ? trim($key) : CitationKey::make($csl, fn (string $k): bool => $this->storage->isPathTaken($this->namespace . ':' . $k) || $this->storage->redirectTarget($this->namespace . ':' . $k) !== null);
        if (!CitationKey::isValid($key)) {
            throw new LibraryException(LibraryException::INVALID);
        }
        $head = $this->namespace . ':' . $key;
        $taken = $this->storage->isPathTaken($head);
        if ($taken && !$this->isBook($head)) {
            throw new LibraryException(LibraryException::DUPLICATE);
        }

        $paths = [];
        foreach ($book['chapters'] as $i => $chapter) {
            $paths[] = $head . ':' . sprintf('%02d', $i + 1) . '-' . self::slug($chapter['title']);
        }
        if (!$taken && !$dryRun) {
            $frontmatter = array_filter([
                'title' => $book['title'],
                'visibility' => 'private',
                'tags' => $tags,
                'csl' => $csl,
                'original' => $original !== null ? $this->storage->storeOriginal($original['bytes'], $original['ext']) + ['name' => $original['name'], 'pages' => $book['pages'], 'text' => true] : [],
                'children' => 'chapters',
            ], static fn (mixed $v): bool => $v !== []);
            $this->storage->create($head, $frontmatter, self::contents($book, $paths), $actor, 'library: book (' . \count($paths) . ' chapters)', exclusive: true);
        }

        $out = [];
        foreach ($book['chapters'] as $i => $chapter) {
            $path = $paths[$i];
            $status = 'written';
            if ($this->storage->isPathTaken($path)) {
                $status = 'kept';
            } elseif (Library::holdsPatientData($chapter['text'])) {
                $status = 'refused_patient_data';
            } elseif (!$dryRun) {
                $page = array_filter(['type' => 'chapter', 'title' => $chapter['title'], 'container-title' => $book['title'], 'page' => $chapter['from'] !== null ? $chapter['from'] . '-' . $chapter['to'] : null]
                    + array_intersect_key($csl, array_flip(['author', 'editor', 'issued', 'publisher', 'ISBN', 'edition'])), static fn (mixed $v): bool => $v !== null);
                $this->storage->create($path, [
                    'title' => $chapter['title'],
                    'visibility' => 'private',
                    'sort' => $i + 1,
                    'book' => $key,
                    'csl' => $page,
                ], rtrim($chapter['text']) . "\n", $actor, 'library: chapter ' . ($i + 1) . ' of ' . $key, exclusive: true);
            } else {
                $status = 'would_write';
            }
            $out[] = ['path' => $path, 'title' => $chapter['title'], 'status' => $status];
        }

        return ['key' => $key, 'head' => $head, 'created' => !$taken, 'chapters' => $out];
    }

    private function isBook(string $path): bool
    {
        try {
            $page = $this->storage->read($path);
        } catch (PageNotFoundException) {
            return false;
        }

        return (($page->frontmatter['csl'] ?? [])['type'] ?? null) === 'book' && ($page->frontmatter['children'] ?? null) === 'chapters';
    }

    /**
     * The PDF's top-level bookmarks from `pdftohtml -xml`'s `<outline>`, in page order
     *
     * @return list<array{title: string, page: int}>
     */
    public static function outline(string $xml): array
    {
        $at = strpos($xml, '<outline>');
        if ($at === false) {
            return [];
        }
        $depth = 0;
        $out = [];
        preg_match_all('#<(/?)outline>|<item\s+page="(\d+)"[^>]*>(.*?)</item>#s', substr($xml, $at), $tokens, PREG_SET_ORDER);
        foreach ($tokens as $t) {
            if (($t[2] ?? '') === '' && str_ends_with($t[0], 'outline>')) {
                $depth += $t[1] === '/' ? -1 : 1;
                if ($depth === 0) {
                    break;
                }
                continue;
            }
            $title = self::plain($t[3]);
            if ($depth === 1 && $title !== '') {
                $out[] = ['title' => $title, 'page' => (int) $t[2]];
            }
        }
        usort($out, static fn (array $a, array $b): int => $a['page'] <=> $b['page']);

        return $out;
    }

    /**
     * Without bookmarks: the pages whose first line is set in a font much larger than the body's
     * (the size most text is in), that line their chapter's title
     *
     * @return list<array{title: string, page: int}>
     */
    public static function largeFontStarts(string $xml): array
    {
        $sizes = [];
        preg_match_all('/<fontspec\s+id="(\d+)"\s+size="([\d.]+)"/', $xml, $fonts, PREG_SET_ORDER);
        foreach ($fonts as $f) {
            $sizes[$f[1]] = (float) $f[2];
        }
        $chars = [];
        $firsts = [];
        preg_match_all('#<page\s+number="(\d+)"[^>]*>(.*?)</page>#s', $xml, $pages, PREG_SET_ORDER);
        foreach ($pages as $page) {
            preg_match_all('#<text\s+top="(\d+)"[^>]*font="(\d+)"[^>]*>(.*?)</text>#s', $page[2], $lines, PREG_SET_ORDER);
            $first = null;
            foreach ($lines as $line) {
                $text = self::plain($line[3]);
                $size = $sizes[$line[2]] ?? 0.0;
                $chars[(string) $size] = ($chars[(string) $size] ?? 0) + mb_strlen($text);
                if ($text !== '' && ($first === null || (int) $line[1] < $first['top'])) {
                    $first = ['top' => (int) $line[1], 'size' => $size, 'text' => $text];
                }
            }
            if ($first !== null) {
                $firsts[(int) $page[1]] = $first;
            }
        }
        if ($chars === []) {
            return [];
        }
        arsort($chars);
        $body = (float) array_key_first($chars);
        $out = [];
        foreach ($firsts as $n => $first) {
            if ($body > 0 && $first['size'] >= $body * self::HEADING_RATIO && mb_strlen($first['text']) <= 120) {
                $out[] = ['title' => $first['text'], 'page' => $n];
            }
        }

        return $out;
    }

    /**
     * The text (with its `*— p. N —*` markers) cut where each chapter's page starts; the pages
     * before the first chapter are the front matter, kept as one when long enough
     *
     * @param list<array{title: string, page: int}> $starts
     *
     * @return list<array{title: string, text: string, from: ?int, to: ?int}>
     */
    public static function splitByPages(string $body, array $starts, int $pages): array
    {
        $offsets = [];
        preg_match_all(SourceText::MARKER, $body, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($m as $hit) {
            $offsets[(int) $hit[1][0]] ??= $hit[0][1];
        }
        $at = static function (int $page) use ($offsets): ?int {
            if ($page <= 1) {
                return 0;
            }
            return $offsets[$page] ?? null;
        };
        $cuts = [];
        foreach ($starts as $s) {
            $offset = $at($s['page']);
            if ($offset !== null && ($cuts === [] || $offset > end($cuts)['offset'])) {
                $cuts[] = ['offset' => $offset, 'title' => $s['title'], 'page' => $s['page']];
            }
        }
        if ($cuts === []) {
            return [];
        }
        $out = [];
        if ($cuts[0]['offset'] > 0) {
            $out[] = ['title' => 'Front matter', 'text' => trim(substr($body, 0, $cuts[0]['offset'])), 'from' => 1, 'to' => $cuts[0]['page'] - 1];
        }
        foreach ($cuts as $i => $cut) {
            $end = $cuts[$i + 1]['offset'] ?? \strlen($body);
            $out[] = ['title' => $cut['title'], 'text' => trim(substr($body, $cut['offset'], $end - $cut['offset'])), 'from' => $cut['page'], 'to' => isset($cuts[$i + 1]) ? max($cut['page'], $cuts[$i + 1]['page'] - 1) : $pages];
        }

        return $out;
    }

    /**
     * A markdown text cut at its top heading level that occurs more than once (`#`, else `##`)
     *
     * @return list<array{title: string, text: string, from: ?int, to: ?int}>
     */
    public static function splitByHeadings(string $body): array
    {
        $level = null;
        foreach ([1, 2] as $l) {
            if (preg_match_all('/^#{' . $l . '}[ \t]+\S.*$/mu', $body) >= 2) {
                $level = $l;
                break;
            }
        }
        if ($level === null) {
            return [['title' => self::titleOf($body) ?? 'Text', 'text' => trim($body), 'from' => null, 'to' => null]];
        }
        $parts = preg_split('/(?=^#{' . $level . '}[ \t]+\S)/mu', $body, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $title = preg_match('/^#{' . $level . '}[ \t]+(.+)$/mu', $part, $h) === 1 && str_starts_with(ltrim($part), str_repeat('#', $level) . ' ') ? trim($h[1], " \t#") : 'Front matter';
            $out[] = ['title' => $title, 'text' => trim($part), 'from' => null, 'to' => null];
        }

        return $out;
    }

    /**
     * A chapter too short to say anything (a part's title page) joins the next one
     *
     * @param list<array{title: string, text: string, from: ?int, to: ?int}> $chapters
     *
     * @return list<array{title: string, text: string, from: ?int, to: ?int}>
     */
    public static function joinShort(array $chapters): array
    {
        $out = [];
        $carry = null;
        foreach ($chapters as $c) {
            if ($carry !== null) {
                $c = ['title' => $c['title'], 'text' => $carry['text'] . "\n\n" . $c['text'], 'from' => $carry['from'] ?? $c['from'], 'to' => $c['to']];
                $carry = null;
            }
            if (mb_strlen(trim((string) preg_replace(SourceText::MARKER, '', $c['text']))) < self::MIN_CHARS) {
                $carry = $c;
                continue;
            }
            $out[] = $c;
        }
        if ($carry !== null) {
            if ($out === []) {
                $out[] = $carry;
            } else {
                $last = array_key_last($out);
                $out[$last]['text'] .= "\n\n" . $carry['text'];
                $out[$last]['to'] = $carry['to'] ?? $out[$last]['to'];
            }
        }

        return $out;
    }

    /**
     * The head page's body: the book's title and its chapters, linked
     *
     * @param array{title: string, chapters: list<array{title: string, from: ?int, to: ?int}>} $book
     * @param list<string>                                                                    $paths
     */
    private static function contents(array $book, array $paths): string
    {
        $lines = ['# ' . $book['title'], ''];
        foreach ($book['chapters'] as $i => $c) {
            $lines[] = ($i + 1) . '. [' . str_replace(['[', ']'], '', $c['title']) . '](' . $paths[$i] . ')' . ($c['from'] !== null ? ' (pp. ' . $c['from'] . '–' . $c['to'] . ')' : '');
        }

        return implode("\n", $lines) . "\n";
    }

    private static function titleOf(string $text): ?string
    {
        return preg_match('/^#{1,3}[ \t]+(.+)$/mu', $text, $m) === 1 ? trim($m[1], " \t#") : null;
    }

    private static function slug(string $title): string
    {
        try {
            return Slug::normalize(mb_substr($title, 0, 60));
        } catch (\InvalidArgumentException) {
            return 'chapter';
        }
    }

    private static function plain(string $xml): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8')));
    }
}
