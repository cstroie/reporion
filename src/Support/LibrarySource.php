<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Support;

/**
 * Whether a page is a library source (docs/library.md, D58): it carries a bibliographic record
 * (`csl`) or an original (`original`). Such a page is always private, wherever it is moved: public,
 * or unlisted (readable by anyone with the link), would republish the article; grants decide who
 * reads it (owner, 2026-10-30). Storage enforces it on every write; the editor and the visibility
 * screen say it first.
 */
final class LibrarySource
{
    /** @param array<string, mixed> $frontmatter */
    public static function isSource(array $frontmatter): bool
    {
        return \is_array($frontmatter['csl'] ?? null) || \is_array($frontmatter['original'] ?? null);
    }

    /** @param array<string, mixed> $frontmatter */
    public static function refusesVisibility(array $frontmatter): bool
    {
        return self::isSource($frontmatter) && ($frontmatter['visibility'] ?? 'private') !== 'private';
    }

    /**
     * Whether a page is a book's head (D68, Service\Library\Book): a record of `type: book`
     * whose chapters are the pages under it
     *
     * @param array<string, mixed> $frontmatter
     */
    public static function isBook(array $frontmatter): bool
    {
        return \is_array($frontmatter['csl'] ?? null) && ($frontmatter['csl']['type'] ?? null) === 'book' && ($frontmatter['children'] ?? null) === 'chapters';
    }

    /**
     * A book chapter's place, prefixed to each of its passages' heading path: "Book > Chapter".
     * A chapter page (Service\Library\Book) carries `book` (the book's key) and a CSL record of
     * `type: chapter` whose `container-title` is the book; '' for any other page
     *
     * @param array<string, mixed> $frontmatter
     */
    public static function bookTrail(array $frontmatter): string
    {
        $csl = $frontmatter['csl'] ?? null;
        if (!\is_string($frontmatter['book'] ?? null) || !\is_array($csl)) {
            return '';
        }
        $parts = [];
        foreach (['container-title', 'title'] as $key) {
            $value = $csl[$key] ?? null;
            if (\is_string($value) && trim($value) !== '') {
                $parts[] = trim(str_replace('>', '›', $value));
            }
        }

        return implode(' > ', $parts);
    }
}
