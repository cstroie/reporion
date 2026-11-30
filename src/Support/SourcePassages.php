<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Support;

/**
 * A text cut into the passages Ask the notebook and Studio's check choose from (docs/library.md,
 * phases 5 and 7): about PASSAGE characters, cut at headings, paragraphs and sentences
 * (SourceChunks::split()), each with the page marker in force where it starts. The one place that
 * cuts them: `index:vectors` embeds a library source's passages by their place `n`, and the query
 * side reads the vector of passage `n` back for the same text (its sha says so), so the two must
 * never cut differently. Pure.
 */
final class SourcePassages
{
    /** A passage: about this many characters */
    public const PASSAGE = 1200;

    /**
     * @return list<array{n: int, page: ?int, section: string, text: string}>
     */
    public static function cut(string $text): array
    {
        $parts = [];
        foreach (SourceChunks::split($text, self::PASSAGE) as $part) {
            $words = mb_strlen(trim((string) preg_replace(self::MARKER, '', $part)));
            // A page marker alone says nothing
            if ($words === 0) {
                continue;
            }
            // A short tail joins the passage before it, when they fit together
            $last = \count($parts) - 1;
            if ($words < self::SHORT && $last >= 0 && mb_strlen($parts[$last]) + mb_strlen($part) + 2 <= (int) (self::PASSAGE * 1.25)) {
                $parts[$last] .= "\n\n" . $part;
                continue;
            }
            $parts[] = $part;
        }
        $out = [];
        $stack = [];
        foreach ($parts as $n => $part) {
            // The headings before a part's first text are its section; those further in set the
            // section of the parts after it
            $lead = (string) preg_replace(self::MARKER, '', $part);
            $section = null;
            foreach (preg_split('/\n/u', $lead) ?: [] as $line) {
                if (preg_match(self::HEADING, $line, $h) === 1) {
                    $stack = self::push($stack, \strlen($h[1]), $h[2]);
                } elseif ($section === null && trim($line) !== '') {
                    $section = implode(' > ', $stack);
                }
            }
            $section ??= implode(' > ', $stack);
            // A part opens with the page marker in force where it starts (SourceChunks::split())
            $out[] = ['n' => $n, 'page' => preg_match(self::MARKER, $part, $m) === 1 ? (int) $m[1] : null, 'section' => $section, 'text' => $part];
        }

        return $out;
    }

    /**
     * A library source's passages with their whole heading path: a book chapter's "Book > Chapter"
     * before its own (LibrarySource::bookTrail()). What passage_fts and passage_vectors both keep
     *
     * @param array<string, mixed> $frontmatter
     *
     * @return list<array{n: int, page: ?int, section: string, text: string}>
     */
    public static function ofPage(array $frontmatter, string $body): array
    {
        $book = LibrarySource::bookTrail($frontmatter);
        $out = [];
        foreach (self::ofSource($body) as $p) {
            $p['section'] = self::trail($book, $p['section']);
            $out[] = $p;
        }

        return $out;
    }

    /**
     * What a passage's vector is made from, and its sha checked against (2026-11-30): its heading
     * path, then its text, so a passage that never names its subject is still near a question about it
     */
    public static function forEmbedding(string $section, string $text): string
    {
        return $section !== '' ? '[' . $section . "]\n\n" . $text : $text;
    }

    /**
     * A passage's whole heading path: $outer (a chapter's "Book > Chapter") then its own, the
     * chapter's `#` title said once when its body repeats it
     */
    public static function trail(string $outer, string $section): string
    {
        $a = $outer === '' ? [] : explode(' > ', $outer);
        $b = $section === '' ? [] : explode(' > ', $section);
        if ($a !== [] && $b !== [] && mb_strtolower(end($a)) === mb_strtolower($b[0])) {
            array_shift($b);
        }

        return implode(' > ', [...$a, ...$b]);
    }

    /** A heading line `#`…`###` */
    private const HEADING = '/^(#{1,3})[ \t]+(.+)$/u';

    /**
     * @param array<int, string> $stack heading text by level
     *
     * @return array<int, string>
     */
    private static function push(array $stack, int $level, string $title): array
    {
        $stack = array_filter($stack, static fn (int $l): bool => $l < $level, ARRAY_FILTER_USE_KEY);
        $stack[$level] = trim($title, " \t#");
        ksort($stack);

        return $stack;
    }

    /** A page marker (Support\SourceText) */
    public const MARKER = '/\*— p\. (\d+) —\*/u';

    /** A part with fewer characters than this, markers aside, is joined to the one before */
    private const SHORT = 200;

    /**
     * A library source's passages: its body without the reference list it keeps at the end
     *
     * @return list<array{n: int, page: ?int, section: string, text: string}>
     */
    public static function ofSource(string $body): array
    {
        return self::cut(SourceChunks::withoutReferences($body));
    }
}
