<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Support;

/**
 * A library page's markdown as the audiobook reads it aloud (2026-12-02): headings become
 * sentences of their own, links and emphasis their words, images, code, tables, citations
 * (`[@key]`), bare numeric references (`[12]`, `[3–5]`), URLs and the reference list left out;
 * then cut at sentences into pieces a speech request takes. Pure.
 */
final class SpokenText
{
    /** The most characters one speech request carries */
    public const MAX_CHARS = 2000;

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
                $out[] = $heading !== '' ? rtrim($heading, '.:') . '.' : '';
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
            $p = trim((string) preg_replace('/\s+/u', ' ', $p));
            if ($p !== '') {
                $kept[] = $p;
            }
        }

        return implode("\n\n", $kept);
    }

    /** @return list<string> $text cut at paragraphs, then sentences, into pieces of at most MAX_CHARS */
    public static function pieces(string $text): array
    {
        $pieces = [];
        $current = '';
        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $paragraph) {
            foreach (preg_split('/(?<=[.!?…])\s+/u', trim($paragraph)) ?: [] as $sentence) {
                while (mb_strlen($sentence) > self::MAX_CHARS) {
                    if ($current !== '') {
                        $pieces[] = $current;
                        $current = '';
                    }
                    $cut = mb_strrpos(mb_substr($sentence, 0, self::MAX_CHARS), ' ') ?: self::MAX_CHARS;
                    $pieces[] = trim(mb_substr($sentence, 0, $cut));
                    $sentence = trim(mb_substr($sentence, $cut));
                }
                if ($sentence === '') {
                    continue;
                }
                if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > self::MAX_CHARS) {
                    $pieces[] = $current;
                    $current = '';
                }
                $current = $current === '' ? $sentence : $current . ' ' . $sentence;
            }
        }
        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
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
