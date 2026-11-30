<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Cli;

use Reporion\Audit\AuditLog;
use Reporion\Exception\LibraryException;
use Reporion\Service\Library\Book;

/**
 * bin/reporion library:book <file|folder> [--key=<k>] [--title=<t>] [--author=<a>] [--year=<y>]
 * [--publisher=<p>] [--isbn=<n>] [--tags=<a,b>] [--actor=<u>] [--dry-run] [--json]: a large book
 * into the library as a head page and one page per chapter (D68, Service\Library\Book). A long
 * read belongs on the command line, not in a web request. Resumable: run again with the same
 * `--key` and the chapters already there are kept. Audited `library.book` as the actor.
 */
final class LibraryBookCommand implements CommandInterface
{
    public function __construct(
        private readonly Book $book,
        private readonly AuditLog $audit,
    ) {
    }

    public static function help(): CommandHelp
    {
        return new CommandHelp(
            summary: 'Adds a large book (PDF, EPUB, HTML, Markdown, or a folder of chapters) to the library, one page per chapter.',
            usage: '<file|folder> [--key=<key>] [--title=<text>] [--author=<"Last, First; Last, First">] [--year=<yyyy>] [--publisher=<text>] [--isbn=<n>] [--tags=<a,b>] [--actor=<username>] [--dry-run] [--json]',
            options: [
                '<file|folder>' => 'the book: a PDF (chapters by its bookmarks, else by large-font chapter pages), an EPUB, HTML or Markdown file (by its top headings), or a folder whose files are its chapters in name order',
                '--key=<key>' => 'the citation key (library:{key}); the same key again resumes a book half written',
                '--title=<text>' => 'the book\'s title (default: the file\'s own)',
                '--author=<names>' => 'authors or editors, "Last, First" separated by ";"',
                '--year=<yyyy>' => 'the year of the edition',
                '--publisher=<text>' => 'the publisher',
                '--isbn=<n>' => 'the ISBN',
                '--tags=<a,b>' => 'tags for the book',
                '--actor=<username>' => 'attribute the revisions to this user (default: cli)',
                '--dry-run' => 'read the book and print its chapters; write nothing',
                '--json' => 'print the result as JSON',
            ],
            details: 'The book is private, like every library source. Each chapter is its own private page, indexed for Ask the library and Ask this book; its passages carry "Book > Chapter > Section". A chapter holding a patient\'s CNP is left out. Nothing is sent anywhere. Run index:vectors afterwards for search by meaning.',
        );
    }

    public function run(array $args, Output $output): int
    {
        $opts = ['key' => null, 'title' => null, 'author' => null, 'year' => null, 'publisher' => null, 'isbn' => null, 'tags' => null, 'actor' => 'cli'];
        $positional = [];
        foreach ($args as $arg) {
            if (preg_match('/^--([a-z]+)=(.*)$/s', $arg, $m) === 1 && \array_key_exists($m[1], $opts) && $m[2] !== '') {
                $opts[$m[1]] = $m[2];
            } elseif (!str_starts_with($arg, '--')) {
                $positional[] = $arg;
            } elseif (!\in_array($arg, ['--dry-run', '--json'], true)) {
                $output->error('Unknown option ' . $arg);

                return 1;
            }
        }
        $json = \in_array('--json', $args, true);
        $dryRun = \in_array('--dry-run', $args, true);
        if (\count($positional) !== 1) {
            $output->error('Usage: bin/reporion library:book ' . self::help()->usage);

            return 1;
        }
        $source = $positional[0];
        $files = [];
        if (is_dir($source)) {
            $names = array_values(array_filter(scandir($source) ?: [], static fn (string $n): bool => preg_match('/\.(md|markdown|txt|html?|pdf|epub|docx|odt)$/i', $n) === 1));
            natcasesort($names);
            foreach ($names as $name) {
                $files[] = ['name' => $name, 'bytes' => (string) file_get_contents($source . '/' . $name)];
            }
        } elseif (is_file($source) && is_readable($source)) {
            $files[] = ['name' => basename($source), 'bytes' => (string) file_get_contents($source)];
        }
        if ($files === []) {
            $output->error('Cannot read ' . $source);

            return 1;
        }
        if (!$json) {
            $output->line(($dryRun ? 'Reading ' : 'Adding the book ') . basename($source) . ' to the library:' . ($dryRun ? ' (dry run, nothing written)' : ''));
        }

        try {
            $book = $this->book->read($files, $opts['title']);
            $csl = array_filter([
                'author' => $opts['author'] !== null ? self::names($opts['author']) : null,
                'issued' => $opts['year'] !== null && ctype_digit($opts['year']) ? ['date-parts' => [[(int) $opts['year']]]] : null,
                'publisher' => $opts['publisher'],
                'ISBN' => $opts['isbn'],
            ], static fn (mixed $v): bool => $v !== null);
            $tags = $opts['tags'] !== null ? array_values(array_filter(array_map(static fn (string $t): string => trim(mb_strtolower($t)), explode(',', $opts['tags'])), static fn (string $t): bool => $t !== '')) : [];
            $original = \count($files) === 1 ? ['bytes' => $files[0]['bytes'], 'ext' => strtolower(pathinfo($files[0]['name'], PATHINFO_EXTENSION)), 'name' => $files[0]['name']] : null;
            $result = $this->book->write($book, $csl, $opts['key'], $tags, $original, (string) $opts['actor'], $dryRun);
        } catch (LibraryException $e) {
            $json ? $output->line((string) json_encode(['status' => $e->reason], JSON_PRETTY_PRINT)) : $output->error(t('library.err_' . $e->reason, $e->reason === LibraryException::TOO_LARGE ? ['—'] : []));

            return 1;
        }

        $counts = array_count_values(array_column($result['chapters'], 'status'));
        if (!$dryRun) {
            $this->audit->record('library.book', (string) $opts['actor'], null, null, null, null, extra: ['key' => $result['key'], 'chapters' => \count($result['chapters'])] + $counts);
        }
        if ($json) {
            $output->line((string) json_encode($result + ['title' => $book['title'], 'pages' => $book['pages'], 'by' => $book['by'], 'dry_run' => $dryRun], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $output->line($book['title'] . ' → ' . $result['head'] . ' (' . \count($result['chapters']) . ' chapters, by ' . $book['by'] . ($book['pages'] > 0 ? ', ' . $book['pages'] . ' pages' : '') . ')');
            foreach ($result['chapters'] as $c) {
                $output->line('  ' . $c['status'] . '  ' . $c['path'] . '  ' . $c['title']);
            }
        }

        return ($counts['refused_patient_data'] ?? 0) > 0 ? 1 : 0;
    }

    /** @return list<array{family: string, given?: string}> */
    private static function names(string $text): array
    {
        $out = [];
        foreach (explode(';', $text) as $name) {
            $parts = array_map('trim', explode(',', $name, 2));
            if ($parts[0] !== '') {
                $out[] = ['family' => $parts[0]] + (($parts[1] ?? '') !== '' ? ['given' => $parts[1]] : []);
            }
        }

        return $out;
    }
}
