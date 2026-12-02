<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Support;

/**
 * A library page's markdown as the audiobook reads it aloud (2026-12-02): headings become
 * sentences of their own, links and emphasis their words, images, code, tables, citations
 * (`[@key]`), bare numeric references (`[12]`, `[3–5]`), URLs and the reference list left out;
 * then cut into phrases (phrases()), each with the silence read after it, so the reading breathes at line breaks and punctuation. Pure.
 */
final class SpokenText
{
    /** The most characters one speech request carries */
    public const MAX_CHARS = 2000;

    /** Seconds of silence after a paragraph, a line, a sentence, and a clause (`:`, `;`, a spaced dash) */
    public const PARAGRAPH = 0.9;
    public const LINE = 0.55;
    public const SENTENCE = 0.5;
    public const CLAUSE = 0.3;

    /** Seconds of silence before and after a heading of the text */
    public const HEADING = 1.2;

    /** Marks, in of()'s text, a paragraph that was a markdown heading: phrases() pauses around it */
    public const HEADING_MARK = "\x1E";

    /** A clause shorter than this is read with its neighbour, so it keeps its intonation; a sentence always stands alone */
    private const MIN_PHRASE = 20;

    /** Abbreviations whose full stop ends no sentence */
    private const ABBREVIATION = '/(?:^|[\s(])(?:e\.g|i\.e|etc|vs|dr|fig|figs|nr|cf|al|approx|ca|mr|mrs|ms|prof|st|vol|no|nos|pp?|ed|eds|eq|ref|resp|sec|tab|max|min|aprox|ex|dl|dna|pag|art|alin|lit|\p{L})\.$/iu';

    /** Headings of a reference list: what follows them is not read */
    private const REFERENCES = '/^(references|bibliography|bibliografie|referințe|referinte|works cited|literature cited)$/iu';

    /** The text to read, paragraph by paragraph, from $markdown */
    public static function of(string $markdown): string
    {
        $text = str_replace("\r\n", "\n", $markdown);
        // Fenced code and HTML comments: not read
        $text = (string) preg_replace(['/^(```|~~~).*?^\1[^\n]*$/ms', '/<!--.*?-->/s'], '', $text);
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if (preg_match('/^#{1,6}\s+(.*?)\s*#*$/u', $line, $m) === 1) {
                $heading = self::inline($m[1]);
                if (preg_match(self::REFERENCES, rtrim($heading, '.:')) === 1) {
                    break;
                }
                $out[] = '';
                $out[] = $heading !== '' ? self::HEADING_MARK . rtrim($heading, '.:') . '.' : '';
                $out[] = '';
                continue;
            }
            // Tables, rules, images alone on a line, indented code: not read
            if (str_starts_with($line, '|') || preg_match('/^([-*_]\s*){3,}$/', $line) === 1 || preg_match('/^!\[[^\]]*\]\([^)]*\)$/', $line) === 1) {
                continue;
            }
            $line = (string) preg_replace('/^(>\s*)+|^([-*+]|\d+[.)])\s+|^:\s+/u', '', $line);
            $out[] = self::inline($line);
        }
        $paragraphs = preg_split('/\n\s*\n/', implode("\n", $out)) ?: [];
        $kept = [];
        foreach ($paragraphs as $p) {
            // A line break inside a paragraph is kept: it is read as a pause
            $lines = array_filter(array_map(static fn (string $l): string => trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), explode("\n", $p)), static fn (string $l): bool => $l !== '');
            if ($lines !== []) {
                $kept[] = implode("\n", $lines);
            }
        }

        return implode("\n\n", $kept);
    }

    /**
     * $text (as of() gives it) cut into phrases at headings (a pause before and after), paragraphs, lines, sentences, colons, semicolons
     * and spaced dashes, each with the seconds of silence read after it; commas are left to the
     * speech model. A short fragment is read with the next; a phrase past MAX_CHARS is cut at a space.
     *
     * @return list<array{text: string, pause: float}>
     */
    public static function phrases(string $text): array
    {
        $out = [];
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $paragraph) {
            if (str_starts_with($paragraph, self::HEADING_MARK)) {
                // A heading: a longer silence before it and after it
                $heading = trim(substr($paragraph, \strlen(self::HEADING_MARK)));
                if ($heading === '') {
                    continue;
                }
                if ($out !== []) {
                    $out[\count($out) - 1]['pause'] = max($out[\count($out) - 1]['pause'], self::HEADING);
                }
                $out[] = ['text' => (string) preg_replace('/\s+/u', ' ', $heading), 'pause' => self::HEADING];
                continue;
            }
            $lines = array_values(array_filter(array_map('trim', explode("\n", $paragraph)), static fn (string $l): bool => $l !== ''));
            foreach ($lines as $l => $line) {
                $phrases = self::lineFragments($line);
                $last = \count($phrases) - 1;
                foreach ($phrases as $i => [$fragment, $pause]) {
                    if ($i === $last) {
                        $pause = max($pause, $l === \count($lines) - 1 ? self::PARAGRAPH : self::LINE);
                    }
                    foreach (self::cut($fragment) as $piece) {
                        $out[] = ['text' => $piece, 'pause' => 0.0];
                    }
                    $out[\count($out) - 1]['pause'] = $pause;
                }
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: float}> one line's fragments, short ones joined to the next */
    private static function lineFragments(string $line): array
    {
        // Cut after a sentence's end, a colon or semicolon, or a spaced dash (kept: read as a clause)
        $raw = array_values(array_filter(preg_split('/(?<=[.!?…:;]|[.!?…]["\'”»)\]]|\s[—–])\s+/u', $line) ?: [], static fn (string $f): bool => $f !== ''));
        $out = [];
        $carry = '';
        foreach ($raw as $i => $f) {
            $f = $carry === '' ? $f : $carry . $f;
            $carry = '';
            $isLast = $i === \count($raw) - 1;
            if (!$isLast && preg_match(self::ABBREVIATION, $f) === 1) {
                $carry = $f . ' ';
                continue;
            }
            $pause = match (true) {
                preg_match('/[.!?…]["\'”»)\]]?$/u', $f) === 1 => self::SENTENCE,
                preg_match('/[:;—–]$/u', $f) === 1 => self::CLAUSE,
                default => 0.0,
            };
            if ($pause < self::SENTENCE && mb_strlen($f) < self::MIN_PHRASE) {
                // A short clause ("Note:", "then —") is read with the phrase before it, else the next; a short sentence ("Clean.") stands alone
                if ($out !== [] && $out[\count($out) - 1][1] < self::SENTENCE) {
                    $out[\count($out) - 1] = [$out[\count($out) - 1][0] . ' ' . $f, $pause];
                    continue;
                }
                if (!$isLast) {
                    $carry = $f . ' ';
                    continue;
                }
            }
            $out[] = [$f, $pause];
        }

        return $out;
    }

    /** @return list<string> $text cut at spaces into pieces of at most MAX_CHARS */
    private static function cut(string $text): array
    {
        $pieces = [];
        while (mb_strlen($text) > self::MAX_CHARS) {
            $cut = mb_strrpos(mb_substr($text, 0, self::MAX_CHARS), ' ') ?: self::MAX_CHARS;
            $pieces[] = trim(mb_substr($text, 0, $cut));
            $text = trim(mb_substr($text, $cut));
        }

        return [...$pieces, $text];
    }

    private static function inline(string $line): string
    {
        return trim((string) preg_replace(
            [
                '/!\[[^\]]*\]\([^)]*\)/u',                 // images
                '/\[@[^\]]*\]/u',                          // citations
                '/\[(\d+(?:\s*[-–,]\s*\d+)*)\]/u',         // numeric references
                '/\[\[([^\]|]*\|)?([^\]]*)\]\]/u',         // wiki links: their text
                '/\[([^\]]*)\]\([^)]*\)/u',                // links: their text
                '/https?:\/\/\S+/u',                       // bare URLs
                '/<[^>]+>/u',                              // HTML tags
                '/(\*\*|__|\*|_|`|~~|==)(?=\S)(.+?)(?<=\S)\1/u', // emphasis: its words
                '/\^\[[^\]]*\]|\[\^[^\]]*\]/u',            // footnotes
                '/\s+([.,;:!?])/u',
            ],
            ['', '', '', '$2', '$1', '', '', '$2', '', '$1'],
            $line,
        ));
    }
}
