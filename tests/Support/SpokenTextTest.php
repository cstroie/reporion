<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Support;

use PHPUnit\Framework\TestCase;
use Reporion\Cli\LibraryAudiobookCommand;
use Reporion\Support\SpokenText;

/** The audiobook's text: what is read aloud of a library page, and in what pieces */
final class SpokenTextTest extends TestCase
{
    public function testMarkupTablesCitationsAndTheReferenceListAreNotRead(): void
    {
        $md = "# Chapter one\n\nLesions are **graded** [@abel2020] in [most](https://x.org) cases [12].\n\n"
            . "| a | b |\n|---|---|\n| 1 | 2 |\n\n![fig](media/x.png)\n\n```\ncode\n```\n\n- A listed point\n\n## Summary:\n\nThe end, see https://example.org/x.\n\n"
            . "## References\n\n1. Abel. Never read.\n";

        self::assertSame("Chapter one.\n\nLesions are graded in most cases.\n\nA listed point\n\nSummary.\n\nThe end, see", SpokenText::of($md));
    }

    public function testPiecesAreCutAtSentencesAndNeverPastTheLimit(): void
    {
        $text = str_repeat('A sentence of some length here. ', 200) . "\n\n" . str_repeat('word ', 900);
        $pieces = SpokenText::pieces($text);

        self::assertGreaterThan(4, \count($pieces));
        foreach ($pieces as $piece) {
            self::assertLessThanOrEqual(SpokenText::MAX_CHARS, mb_strlen($piece));
            self::assertNotSame('', $piece);
        }
        self::assertStringEndsWith('here.', $pieces[0], 'cut after a sentence');
        self::assertSame(preg_replace('/\s+/', '', $text), preg_replace('/\s+/', '', implode('', $pieces)), 'nothing lost');
    }

    public function testChapterNumbersAreListsAndRanges(): void
    {
        self::assertSame([1, 2, 3, 5], LibraryAudiobookCommand::numbers('1-3, 5,2'));
        self::assertSame([], LibraryAudiobookCommand::numbers('3-1'));
        self::assertSame([], LibraryAudiobookCommand::numbers('one'));
    }
}
