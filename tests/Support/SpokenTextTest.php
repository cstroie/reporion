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

        self::assertSame("\x1EChapter one.\n\nLesions are graded in most cases.\n\nA listed point\n\n\x1ESummary.\n\nThe end, see", SpokenText::of($md));
    }

    public function testPhrasesBreatheAtLinesAndPunctuation(): void
    {
        $text = SpokenText::of("The first line of a short verse\nand the second line of the verse\n\nThe findings were these: a mass of some size; no more. Then came the very end — quietly and slowly.");
        self::assertSame([
            ['text' => 'The first line of a short verse', 'pause' => SpokenText::LINE],
            ['text' => 'and the second line of the verse', 'pause' => SpokenText::PARAGRAPH],
            ['text' => 'The findings were these:', 'pause' => SpokenText::CLAUSE],
            ['text' => 'a mass of some size;', 'pause' => SpokenText::CLAUSE],
            ['text' => 'no more.', 'pause' => SpokenText::SENTENCE],
        ], \array_slice(SpokenText::phrases($text), 0, 5), 'a short sentence ("no more.") stands alone');
        self::assertSame([['text' => 'Then came the very end —', 'pause' => SpokenText::CLAUSE], ['text' => 'quietly and slowly.', 'pause' => SpokenText::PARAGRAPH]], \array_slice(SpokenText::phrases($text), 5), 'a spaced dash pauses');
    }

    public function testShortSentencesAreEachAPhrase(): void
    {
        self::assertSame([
            ['text' => 'Clean.', 'pause' => SpokenText::SENTENCE],
            ['text' => 'Painless.', 'pause' => SpokenText::SENTENCE],
            ['text' => 'Necessary.', 'pause' => SpokenText::PARAGRAPH],
        ], SpokenText::phrases('Clean. Painless. Necessary.'));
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

    public function testHeadingsHaveALongerSilenceAroundThem(): void
    {
        $phrases = SpokenText::phrases(SpokenText::of("The last line of the opening part.\n\n### The storm\n\nRain came down on the roofs of the town."));
        self::assertSame([
            ['text' => 'The last line of the opening part.', 'pause' => SpokenText::HEADING],
            ['text' => 'The storm.', 'pause' => SpokenText::HEADING],
            ['text' => 'Rain came down on the roofs of the town.', 'pause' => SpokenText::PARAGRAPH],
        ], $phrases);
    }

    public function testPartsThatAreNoChapterAreReadAsWritten(): void
    {
        $h = static fn (string $t, ?int $n = null): array => \Reporion\Service\Library\Audiobook::heading(['title' => $t, 'n' => $n]);
        self::assertSame(['Prologue.'], $h('Prologue'));
        self::assertSame(['Part One.', 'The Return.'], $h('Part One: The Return'));
        self::assertSame(['Epilogue.', 'Years later.'], $h('Epilogue — Years later'));
        self::assertSame(['Dedication.'], $h('Dedication', 3));
        self::assertSame(['Appendix A.', 'Tables.'], $h('Appendix A. Tables'));
        self::assertSame(['Chapter Three.', 'The Storm.'], $h('Chapter Three: The Storm'));
        self::assertSame(['Chapter 4.', 'The Storm.'], $h('4. The Storm', 2), 'the title\'s own number wins');
        self::assertSame(['Chapter 2.', 'The Storm.'], $h('The Storm', 2));
        self::assertFalse(\Reporion\Service\Library\Audiobook::isChapter('Prefață'));
        self::assertTrue(\Reporion\Service\Library\Audiobook::isChapter('Capitolul 3'));
        self::assertTrue(\Reporion\Service\Library\Audiobook::isChapter('The Storm'));
    }

    public function testChapterNumbersAreListsAndRanges(): void
    {
        self::assertSame([1, 2, 3, 5], LibraryAudiobookCommand::numbers('1-3, 5,2'));
        self::assertSame([], LibraryAudiobookCommand::numbers('3-1'));
        self::assertSame([], LibraryAudiobookCommand::numbers('one'));
    }
}
