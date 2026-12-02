<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Cli;

use Reporion\Audit\AuditLog;
use Reporion\Auth\SystemActor;
use Reporion\Auth\User;
use Reporion\Exception\AiException;
use Reporion\Exception\LibraryException;
use Reporion\Service\Ai\Speaker;
use Reporion\Service\Library\Audiobook;
use Reporion\Support\SpokenText;

/**
 * bin/reporion library:audiobook <key> [--chapters=<1-5,8>] [--voice=<v>] [--force] [--actor=<u>]
 * [--dry-run] [--json]: a library book's chapters (D68), or one source, read aloud by the speech
 * model of Admin → AI (Service\Library\Audiobook), each kept beside its chapter as
 * `{chapter}:audiobook`, played on the chapter's page. Hours of speech belong on the command
 * line. Resumable: a chapter already read from its current text is skipped. The revisions are
 * system:librarian's (D41); audited `library.audiobook` with `on_behalf_of`.
 */
final class LibraryAudiobookCommand implements CommandInterface
{
    /** The narrator's pace unless --speed says otherwise: a little slower than a voice's normal, for listening at length */
    public const SPEED = 0.85;

    public function __construct(
        private readonly Audiobook $audiobook,
        private readonly ?Speaker $speaker,
        private readonly AuditLog $audit,
    ) {
    }

    public static function help(): CommandHelp
    {
        return new CommandHelp(
            summary: 'Reads a library book aloud, chapter by chapter, with the speech model of Admin → AI (an audiobook); or one source, or any page by its ## sections.',
            usage: '<key|path> [--chapters=<1-5,8>] [--voice=<n|name>] [--speed=<0.5-2>] [--force] [--actor=<username>] [--dry-run] [--json]',
            options: [
                '<key|path>' => 'a citation key (library:{key}: a book\'s chapters, or the source alone), or any page\'s path (docs:novellas:x): read by its ## sections when it has two or more, each its own file; never a report or a page with a patient',
                '--chapters=<list>' => 'only these chapters or sections, by number as --dry-run lists them: 3, 1-5, 1,4,7-9 (default: all)',
                '--voice=<n|name>' => 'the narrator\'s voice: 1 or 2, a voice of Admin → AI → Audio overview\'s list, or a name the server knows (af_heart); default 1',
                '--speed=<0.5-2>' => 'the pace: 1 the voice\'s normal, lower slower (default ' . self::SPEED . ')',
                '--force' => 'read again the chapters whose audio is already there',
                '--actor=<username>' => 'on whose behalf it runs (audit); default: cli. The revisions are system:librarian\'s (D41)',
                '--dry-run' => 'list the chapters, their length and what would be read; send nothing, write nothing',
                '--json' => 'print the result as JSON',
            ],
            details: 'Each chapter is its title, a pause, then its text word for word (no tables, citations or reference list), sent phrase by phrase (cut at lines, sentences, colons, semicolons and dashes, at most ' . SpokenText::MAX_CHARS . ' characters) to the speech server only, with a measured silence after each (a paragraph ' . SpokenText::PARAGRAPH . ' s, a line ' . SpokenText::LINE . ' s, a sentence ' . SpokenText::SENTENCE . ' s, a clause ' . SpokenText::CLAUSE . ' s) so the reading breathes; nothing goes to the assistant. The audio (MP3 by ffmpeg, else WAV) is kept as the private page {chapter}:audiobook and plays on the chapter\'s page. A chapter already read from its current text is skipped, so a run that stops is run again.',
        );
    }

    public function run(array $args, Output $output): int
    {
        $opts = ['chapters' => null, 'voice' => null, 'speed' => null, 'actor' => 'cli'];
        $positional = [];
        foreach ($args as $arg) {
            if (preg_match('/^--([a-z]+)=(.*)$/s', $arg, $m) === 1 && \array_key_exists($m[1], $opts) && $m[2] !== '') {
                $opts[$m[1]] = $m[2];
            } elseif (!str_starts_with($arg, '--')) {
                $positional[] = $arg;
            } elseif (!\in_array($arg, ['--dry-run', '--json', '--force'], true)) {
                $output->error('Unknown option ' . $arg);

                return 1;
            }
        }
        $json = \in_array('--json', $args, true);
        $dryRun = \in_array('--dry-run', $args, true);
        $force = \in_array('--force', $args, true);
        if (\count($positional) !== 1) {
            $output->error('Usage: bin/reporion library:audiobook ' . self::help()->usage);

            return 1;
        }
        $only = $opts['chapters'] !== null ? self::numbers((string) $opts['chapters']) : null;
        if ($only === []) {
            $output->error('--chapters: numbers or ranges, as 1-5,8');

            return 1;
        }
        $speaker = $this->speaker;
        if ($speaker === null && !$dryRun) {
            $output->error('No speech model: set the assistant on and a speech server and model in Admin → AI → Audio overview.');

            return 1;
        }
        if ($speaker !== null && $opts['voice'] !== null) {
            $speaker = $speaker->withVoice((string) $opts['voice']);
            if ($speaker === null) {
                $output->error('--voice: ' . $opts['voice'] . ' is past the voices of Admin → AI → Audio overview (' . implode(', ', array_filter($this->speaker->voices)) . ')');

                return 1;
            }
        }
        $speed = is_numeric($opts['speed'] ?? self::SPEED) ? (float) ($opts['speed'] ?? self::SPEED) : 0.0;
        if ($speed < 0.5 || $speed > 2.0) {
            $output->error('--speed: a number from 0.5 to 2 (1 the voice\'s normal pace)');

            return 1;
        }
        $speaker = $speaker?->withSpeed($speed);
        $librarian = new User(SystemActor::LIBRARIAN, '', true, [], true, '', '');
        try {
            $found = $this->audiobook->parts($positional[0], $librarian);
        } catch (LibraryException) {
            $output->error('No page to read aloud: ' . trim($positional[0], ': ') . ' (a library key, or a page\'s path; never a report or a patient\'s page)');

            return 1;
        }
        if (!$json) {
            $output->line(($dryRun ? 'Would read aloud ' : 'Reading aloud ') . $found['head']->path . ' (' . \count($found['parts']) . (\count($found['parts']) > 1 ? ' parts' : ' part') . ($speaker !== null ? ', ' . $speaker->model . ($speaker->voices[0] !== '' ? ' ' . $speaker->voices[0] : '') . ' at ' . $speaker->speed . 'x on ' . $speaker->serverName : '') . '):' . ($dryRun ? ' (dry run, nothing sent)' : ''));
        }

        $results = [];
        $failed = 0;
        foreach ($found['parts'] as $i => $part) {
            $number = $i + 1;
            if ($only !== null && !\in_array($number, $only, true)) {
                continue;
            }
            $script = Audiobook::script($part);
            $chars = array_sum(array_map(static fn (array $p): int => mb_strlen($p['text']), $script));
            $entry = ['n' => $number, 'path' => $part['of']->path, 'audiobook' => $part['prompt'], 'title' => $part['title'], 'pieces' => \count($script), 'chars' => $chars];
            if (!$force && $this->audiobook->done($part)) {
                $entry['status'] = 'kept';
            } elseif ($dryRun || $speaker === null) {
                $entry['status'] = 'would_read';
            } else {
                $progress = $json ? static function (int $step, int $steps): void {
                } : static function (int $step, int $steps) use ($output, $number): void {
                    $output->line(sprintf('  %2d  phrase %d/%d', $number, $step, $steps));
                };
                try {
                    $made = $this->audiobook->read($part, $speaker, $librarian, $progress);
                    $entry += ['status' => 'read', 'seconds' => $made['seconds'], 'ext' => $made['ext'], 'audio' => $made['path']];
                    $this->audit->record('page.save', SystemActor::LIBRARIAN, null, $made['pid'], $made['path'], null, extra: ['assisted' => Audiobook::PROMPT, 'on_behalf_of' => (string) $opts['actor']]);
                } catch (AiException $e) {
                    $entry += ['status' => 'failed', 'error' => $e->getMessage()];
                    ++$failed;
                } catch (LibraryException $e) {
                    $entry += ['status' => $e->reason === LibraryException::NO_TEXT ? 'empty' : 'failed', 'error' => $e->reason];
                    $failed += $e->reason === LibraryException::NO_TEXT ? 0 : 1;
                }
            }
            $results[] = $entry;
            if (!$json) {
                $output->line(sprintf('  %2d  %-10s %s  (%s)%s', $number, $entry['status'], $entry['title'], self::estimate($chars), isset($entry['seconds']) ? ' → ' . sprintf('%d:%02d', intdiv($entry['seconds'], 60), $entry['seconds'] % 60) . ' ' . $entry['ext'] : (isset($entry['error']) ? ' ' . $entry['error'] : '')));
            }
            // A failing server fails every chapter alike: stop at the first, the next run resumes
            if (($entry['status'] ?? '') === 'failed') {
                break;
            }
        }
        if (!$dryRun) {
            $counts = array_count_values(array_column($results, 'status'));
            $this->audit->record('library.audiobook', SystemActor::LIBRARIAN, null, $found['head']->pid, null, null, extra: ['chapters' => \count($results), 'on_behalf_of' => (string) $opts['actor']] + $counts);
        }
        if ($json) {
            $output->line((string) json_encode(['head' => $found['head']->path, 'dry_run' => $dryRun, 'chapters' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return $failed > 0 ? 1 : 0;
    }

    /** About how long $chars characters take to read: ~900 a minute */
    private static function estimate(int $chars): string
    {
        $minutes = (int) max(1, round($chars / 900));

        return '~' . ($minutes >= 60 ? intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min' : $minutes . ' min');
    }

    /** @return list<int> "1-5,8" → [1, 2, 3, 4, 5, 8]; [] for a bad list */
    public static function numbers(string $list): array
    {
        $out = [];
        foreach (explode(',', $list) as $part) {
            if (preg_match('/^\s*(\d+)\s*(?:-\s*(\d+))?\s*$/', $part, $m) !== 1) {
                return [];
            }
            $to = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : (int) $m[1];
            if ($to < (int) $m[1] || $to - (int) $m[1] > 1000) {
                return [];
            }
            $out = [...$out, ...range((int) $m[1], $to)];
        }

        return array_values(array_unique($out));
    }
}
