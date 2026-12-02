<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Support;

/**
 * The audio overview's script (docs/library.md, phase 8), as the `studio-audio` prompt writes it:
 * one turn a line, `A:` the first host, `B:` the second (a line that names neither continues the
 * turn before). The roles are kept whatever the labels say: the first line and a question are A's,
 * the line after A's question is B's. A line `[pause]` (added after the introduction when missing) ends the turn before it with a longer silence (after the
 * introduction). Consecutive turns of one host are one unless a pause parts them; a turn longer than a speech request takes
 * is cut at its sentences; at most MAX_TURNS requests, the rest left out (and said). Pure.
 */
final class AudioScript
{
    /** The most speech requests one overview makes */
    public const MAX_TURNS = 60;

    /** The most characters one speech request carries (OpenAI's limit is 4096) */
    public const MAX_CHARS = 3000;

    /**
     * @return array{turns: list<array{speaker: int, text: string, pause: bool}>, cut: bool}
     */
    public static function turns(string $script): array
    {
        $merged = [];
        $paused = preg_match('/^\W*pause\W*$/imu', $script) === 1;
        foreach (preg_split('/\R/u', $script) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\W*pause\W*$/iu', $line) === 1) {
                if ($merged !== []) {
                    $merged[\count($merged) - 1]['pause'] = true;
                }
                continue;
            }
            if (preg_match('/^\**\s*([AB])\s*\**\s*[:.]\s*\**\s*(.*)$/u', $line, $m) === 1) {
                $speaker = $m[1] === 'B' ? 1 : 0;
                $text = trim($m[2]);
            } elseif ($merged !== []) {
                $speaker = $merged[\count($merged) - 1]['speaker'];
                $text = $line;
            } else {
                continue;
            }
            if ($text === '') {
                continue;
            }
            $speaker = self::role($speaker, $text, $merged);
            if (!$paused && \count($merged) === 1) {
                $merged[0]['pause'] = $paused = true;
            }
            $last = \count($merged) - 1;
            if ($last >= 0 && $merged[$last]['speaker'] === $speaker && !$merged[$last]['pause']) {
                $merged[$last]['text'] .= ' ' . $text;
            } else {
                $merged[] = ['speaker' => $speaker, 'text' => $text, 'pause' => false];
            }
        }
        $turns = [];
        foreach ($merged as $turn) {
            $pieces = self::pieces($turn['text']);
            foreach ($pieces as $i => $piece) {
                $turns[] = ['speaker' => $turn['speaker'], 'text' => $piece, 'pause' => $turn['pause'] && $i === \count($pieces) - 1];
            }
        }

        return ['turns' => \array_slice($turns, 0, self::MAX_TURNS), 'cut' => \count($turns) > self::MAX_TURNS];
    }

    /** @return list<string> $text cut at sentences into pieces of at most MAX_CHARS */
    /**
     * The host a line belongs to, whatever its label says: A introduces and asks, B answers
     * (the prompt's rule, which a model may shift by one line). The first line is A's, a
     * line after A's question is B's, and a question is A's; any other line keeps its label.
     *
     * @param list<array{speaker: int, text: string, pause: bool}> $merged the turns so far
     */
    private static function role(int $speaker, string $text, array $merged): int
    {
        if ($merged === []) {
            return 0;
        }
        $last = $merged[\count($merged) - 1];
        if ($last['speaker'] === 0 && self::asks($last['text'])) {
            return 1;
        }

        return self::asks($text) ? 0 : $speaker;
    }

    /** Whether a line asks: its first sentence or its last is a question */
    private static function asks(string $text): bool
    {
        return preg_match('/^[^.!?]*\?|\?\W*$/u', $text) === 1;
    }

    private static function pieces(string $text): array
    {
        if (mb_strlen($text) <= self::MAX_CHARS) {
            return [$text];
        }
        $pieces = [];
        $current = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [$text] as $sentence) {
            while (mb_strlen($sentence) > self::MAX_CHARS) {
                if ($current !== '') {
                    $pieces[] = $current;
                    $current = '';
                }
                $pieces[] = mb_substr($sentence, 0, self::MAX_CHARS);
                $sentence = mb_substr($sentence, self::MAX_CHARS);
            }
            if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > self::MAX_CHARS) {
                $pieces[] = $current;
                $current = '';
            }
            $current = $current === '' ? $sentence : $current . ' ' . $sentence;
        }
        if (trim($current) !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }
}
