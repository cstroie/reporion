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

    public function testPhrasesBreatheAtLinesAndPunctuation(): void
    {
        $text = SpokenText::of("The first line of a short verse\nand the second line of the verse\n\nThe findings were these: a mass of some size; no more. Then came the very end — quietly and slowly.");
        self::assertSame([
            ['text' => 'The first line of a short verse', 'pause' => SpokenText::LINE],
            ['text' => 'and the second line of the verse', 'pause' => SpokenText::PARAGRAPH],
            ['text' => 'The findings were these:', 'pause' => SpokenText::CLAUSE],
            ['text' => 'a mass of some size; no more.', 'pause' => SpokenText::SENTENCE],
        ], \array_slice(SpokenText::phrases($text), 0, 4), 'a short fragment ("no more.") read with the one before it is not cut');
        self::assertSame(['text' => 'Then came the very end — quietly and slowly.', 'pause' => SpokenText::PARAGRAPH], SpokenText::phrases($text)[4], 'a short fragment after a dash is read with the phrase before it');
    }

    public function testAbbreviationsAndNumbersEndNoPhrase(): void
    {
        $phrases = SpokenText::phrases('As shown by Dr. Smith in Fig. 2, e.g. a value of 1.5 at 10:30 was found in all cases. Next sentence here.');
        self::assertSame('As shown by Dr. Smith in Fig. 2, e.g. a value of 1.5 at 10:30 was found in all cases.', $phrases[0]['text']);
        self::assertCount(2, $phrases);
    }

    public function testPhrasesNeverPassTheLimitAndLoseNothing(): void
    {
        $text = str_repeat('A sentence of some length here. ', 200) . "\n\n" . str_repeat('word ', 900);
        $phrases = SpokenText::phrases(SpokenText::of($text));

        foreach ($phrases as $p) {
            self::assertLessThanOrEqual(SpokenText::MAX_CHARS, mb_strlen($p['text']));
            self::assertNotSame('', $p['text']);
        }
        self::assertSame(preg_replace('/\s+/', '', $text), preg_replace('/\s+/', '', implode('', array_column($phrases, 'text'))), 'nothing lost');
    }

    public function testChapterNumbersAreListsAndRanges(): void
    {
        self::assertSame([1, 2, 3, 5], LibraryAudiobookCommand::numbers('1-3, 5,2'));
        self::assertSame([], LibraryAudiobookCommand::numbers('3-1'));
        self::assertSame([], LibraryAudiobookCommand::numbers('one'));
    }
}
