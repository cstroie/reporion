<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Service\Library;

use Closure;
use Reporion\Auth\User;
use Reporion\Exception\AiException;
use Reporion\Exception\LibraryException;
use Reporion\Exception\PageNotFoundException;
use Reporion\Index\IndexInterface;
use Reporion\Service\Ai\Context;
use Reporion\Service\Ai\Speaker;
use Reporion\Service\Backup\ProcessRun;
use Reporion\Storage\PageRecord;
use Reporion\Storage\StorageInterface;
use Reporion\Support\LibrarySource;
use Reporion\Support\PageTitle;
use Reporion\Support\ReportPath;
use Reporion\Support\SpokenText;
use Reporion\Support\Wav;

/**
 * The audiobook (2026-12-02, `bin/reporion library:audiobook`): a library book's chapters (D68),
 * one source, or any page by its `##` sections (parts()), read aloud word for word by the speech model of Admin → AI (Speaker), no
 * assistant, no script. Each chapter: its title, a pause, then its text (SpokenText: no tables,
 * citations or reference list), a request a piece, every piece made safe first
 * (Context::speakable(), as the audio overview's lines), written to a WAV in a private temp dir as
 * it comes (a chapter is long), then encoded to MP3 by ffmpeg (an argument list, a timeout; WAV
 * when ffmpeg is missing) and kept as the analysis `audiobook` beside the chapter (Analyses, frontmatter
 * `audio`), so the chapter's page plays it (GET /library/audio/{pid}). A chapter whose audio was
 * made from its current text is skipped: a run that stops is run again.
 */
final class Audiobook
{
    /** The analysis prompt the audio is kept under: `{chapter}:audiobook` */
    public const PROMPT = 'audiobook';

    /** Seconds of silence after each piece of the heading (the text's own pauses: SpokenText::phrases()) */
    private const TITLE_PAUSE = SpokenText::HEADING;

    /** Titles of a book's parts that are no numbered chapter: read as they are, never "Chapter N." */
    private const NOT_CHAPTER = '/^(?:prologue?|epilogue?|preface|foreword|introduction|afterword|postscript|dedication|acknowledge?ments?|appendix|annex|interlude|intermezzo|coda|overture|prelude|finale|part|book|volume|section|act|scene|contents|notes|glossary|index|about the author|author\'s note|prolog|epilog|prefa[țţt][ăa]|cuv[âa]nt [îi]nainte|introducere|postfa[țţt][ăa]|dedica[țţt]ie|mul[țţt]umiri|anex[ăa]|partea|cartea|volumul|sec[țţt]iunea|actul|scena|interludiu|not[ăe])\b/iu';


    /** Seconds ffmpeg may take to encode one chapter */
    private const ENCODE_SECONDS = 1800;

    /**
     * @param ?Closure(list<string>, int, array<string, string>): array{0: int, 1: string} $runner
     */
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly IndexInterface $index,
        private readonly Analyses $analyses,
        private readonly string $namespace,
        private readonly string $tmpRoot,
        private readonly string $ffmpeg = 'ffmpeg',
        private readonly ?Closure $runner = null,
    ) {
    }

    /**
     * What is read for $target, in order: a library key (`library:{key}`: a book's chapters, else
     * the source alone) or any other page's path, read by its `##` sections when it has two or more
     * (2026-12-02: a novella in one page), each section its own file `{page}:audiobook-{nn}`, the
     * text before the first a part `00` of its own. Never a report or a page with a patient.
     *
     * @return array{head: PageRecord, book: bool, parts: list<array{of: PageRecord, prompt: string, title: string, text: string, n: ?int}>}
     *
     * @throws LibraryException invalid: no such page the reader reads, or one never read aloud
     */
    public function parts(string $target, User $reader): array
    {
        $target = trim($target, ': ');
        $path = str_contains($target, ':') ? $target : $this->namespace . ':' . $target;
        $row = $target !== '' ? $this->index->findByPath($path, $reader) : null;
        try {
            $head = $row !== null ? $this->storage->read($path) : null;
        } catch (PageNotFoundException) {
            $head = null;
        }
        if ($head === null || Analyses::isAnalysis($head->frontmatter) || ReportPath::isReport($head->path) || isset($head->frontmatter['patient'])) {
            throw new LibraryException(LibraryException::INVALID);
        }
        $inLibrary = str_starts_with($head->path, $this->namespace . ':');
        if ($inLibrary && !LibrarySource::isSource($head->frontmatter)) {
            throw new LibraryException(LibraryException::INVALID);
        }
        $whole = static fn (PageRecord $p, ?int $n): array => ['of' => $p, 'prompt' => self::PROMPT, 'title' => self::titleOf($p), 'text' => $p->body, 'n' => $n];
        $isBook = $inLibrary && (($head->frontmatter['csl'] ?? [])['type'] ?? null) === 'book' && ($head->frontmatter['children'] ?? null) === 'chapters';
        if ($isBook) {
            $key = substr($head->path, \strlen($this->namespace) + 1);
            $rows = array_values(array_filter(
                $this->index->listNamespaceMeta($head->path, $reader),
                static fn (array $r): bool => ($r['meta']['book'] ?? null) === $key && !Analyses::isAnalysis($r['meta']),
            ));
            usort($rows, static fn (array $a, array $b): int => [(int) ($a['meta']['sort'] ?? 0), $a['path']] <=> [(int) ($b['meta']['sort'] ?? 0), $b['path']]);
            $parts = [];
            $chapters = 0;
            foreach ($rows as $r) {
                try {
                    $page = $this->storage->read((string) $r['path']);
                    $parts[] = $whole($page, self::isChapter(self::titleOf($page)) ? ++$chapters : null);
                } catch (PageNotFoundException) {
                }
            }

            return ['head' => $head, 'book' => true, 'parts' => $parts];
        }
        $sections = $inLibrary ? [] : self::sections($head->body);
        if (\count($sections) < 2) {
            return ['head' => $head, 'book' => false, 'parts' => [$whole($head, null)]];
        }
        $parts = [];
        $intro = trim(SpokenText::of((string) preg_replace('/^#\s+.*$/m', '', $sections[0]['text'], 1)));
        if ($sections[0]['title'] === null && $intro !== '') {
            $parts[] = ['of' => $head, 'prompt' => self::PROMPT . '-00', 'title' => self::titleOf($head), 'text' => (string) preg_replace('/^#\s+.*$/m', '', $sections[0]['text'], 1), 'n' => null];
        }
        $i = 0;
        foreach ($sections as $section) {
            if ($section['title'] === null) {
                continue;
            }
            ++$i;
            $parts[] = ['of' => $head, 'prompt' => sprintf('%s-%02d', self::PROMPT, $i), 'title' => $section['title'], 'text' => $section['text'], 'n' => null];
        }

        return ['head' => $head, 'book' => true, 'parts' => $parts];
    }

    /**
     * $markdown cut at its `##` headings (outside code fences): the text before the first (title
     * null), then each heading's title and the text under it
     *
     * @return list<array{title: ?string, text: string}>
     */
    public static function sections(string $markdown): array
    {
        $out = [['title' => null, 'text' => '']];
        $fence = false;
        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fence = !$fence;
            }
            if (!$fence && preg_match('/^##\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
                $out[] = ['title' => trim($m[1]), 'text' => ''];
                continue;
            }
            $out[\count($out) - 1]['text'] .= $line . "\n";
        }
        if ($out[0]['text'] === '' || trim($out[0]['text']) === '') {
            array_shift($out);
        }

        return $out;
    }

    private static function titleOf(PageRecord $page): string
    {
        return PageTitle::of($page->frontmatter, $page->body);
    }

    /** A part's text, as its audio records it: a change of it reads the part again */
    private static function textSha(string $text): string
    {
        return substr(hash('sha256', trim($text)), 0, 16);
    }

    /**
     * Whether $part's audio is there, made from its current text
     *
     * @param array{of: PageRecord, prompt: string, title: string, text: string, n: ?int} $part
     */
    public function done(array $part): bool
    {
        try {
            $kept = $this->storage->read(Analyses::pathFor($part['of']->path, $part['prompt']));
        } catch (PageNotFoundException) {
            return false;
        }

        return (($kept->frontmatter['audio'] ?? [])['text_sha'] ?? null) === self::textSha($part['text']);
    }

    /**
     * What is read for $part: its number and title, then its text in phrases, each with the
     * seconds of silence after it
     *
     * @param array{of: PageRecord, prompt: string, title: string, text: string, n: ?int} $part
     *
     * @return list<array{text: string, pause: float}>
     */
    public static function script(array $part): array
    {
        $title = rtrim($part['title'], '.: ');
        $body = SpokenText::of($part['text']);
        // The page's own first heading repeats the title: read once
        $first = SpokenText::HEADING_MARK . $title . '.';
        if ($title !== '' && str_starts_with(mb_strtolower($body), mb_strtolower($first))) {
            $body = ltrim(mb_substr($body, mb_strlen($first)));
        }

        $heading = array_map(static fn (string $h): array => ['text' => $h, 'pause' => self::TITLE_PAUSE], self::heading($part));

        return [...$heading, ...SpokenText::phrases($body)];
    }

    /**
     * The heading read before $part's text, each piece followed by a pause: a number of its own,
     * "Chapter 2." (a bare "2. The Garbage Queue" is read "to the garbage queue"), then the title
     *
     * @param array{title: string, n: ?int} $part
     *
     * @return list<string>
     */
    public static function heading(array $part): array
    {
        $title = trim(rtrim($part['title'], '.: '));
        $number = $part['n'];
        // "Part One: The Return", "Prologue", "Appendix A. Tables": read as written, the label a sentence of its own
        if (!self::isChapter($title)) {
            if (preg_match('/^(.+?)\s*[.:\-–—]\s+(.+)$/u', $title, $m) === 1 && mb_strlen($m[1]) <= 30) {
                return [rtrim($m[1], '.:') . '.', rtrim($m[2], '.: ') . '.'];
            }

            return $title !== '' ? [$title . '.'] : [];
        }
        if (preg_match('/^(?:chapter|capitolul|cap\.?)?\s*(\d+|[IVXLC]+)\s*[.):\-–—]\s*(.+)$/iu', $title, $m) === 1) {
            $number = ctype_digit($m[1]) ? (int) $m[1] : $number;
            $title = ctype_digit($m[1]) ? trim($m[2]) : $title;
        } elseif (preg_match('/^(chapter|capitolul)\s+(\S+)(?:\s*[.:\-–—]\s*(.*))?$/iu', $title, $m) === 1) {
            // "Chapter Three: The Storm", "Chapter 3": its own label, never a second number
            return [ucfirst($m[1]) . ' ' . rtrim($m[2], '.:') . '.', ...(($m[3] ?? '') !== '' ? [rtrim($m[3], '.: ') . '.'] : [])];
        }

        return [...($number !== null ? ['Chapter ' . $number . '.'] : []), ...($title !== '' ? [$title . '.'] : [])];
    }

    /** Whether $title names a numbered chapter, not a prologue, part, appendix… */
    public static function isChapter(string $title): bool
    {
        $title = trim($title);
        if (preg_match('/^(?:chapter|capitolul|cap\.?)\b/iu', $title) === 1) {
            return true;
        }

        return preg_match(self::NOT_CHAPTER, $title) !== 1;
    }

    /**
     * Reads $part aloud and keeps it beside its page
     *
     * @param array{of: PageRecord, prompt: string, title: string, text: string, n: ?int} $part
     * @param Closure(int, int): void $progress called with (piece, pieces) before each request
     *
     * @return array{path: string, pid: string, seconds: int, pieces: int, ext: string}
     *
     * @throws AiException identifier_leak (nothing sent), or the speech server's failure
     * @throws LibraryException no_text: nothing to read; invalid: a page at the audio's path that is not a saved analysis
     */
    public function read(array $part, Speaker $speaker, User $by, Closure $progress): array
    {
        $lines = [];
        foreach (self::script($part) as $phrase) {
            $spoken = Context::speakable($phrase['text']);
            if ($spoken !== '') {
                $lines[] = ['text' => $spoken, 'pause' => $phrase['pause']];
            } elseif ($lines !== []) {
                $lines[\count($lines) - 1]['pause'] = max($lines[\count($lines) - 1]['pause'], $phrase['pause']);
            }
        }
        if ($lines === []) {
            throw new LibraryException(LibraryException::NO_TEXT);
        }
        $dir = $this->tmpRoot . '/audiobook-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700, true)) {
            throw new AiException('provider_error', 'Cannot make a temporary directory for the audio');
        }
        try {
            $wavPath = $dir . '/chapter.wav';
            $seconds = $this->speakTo($wavPath, $lines, $speaker, $progress);
            $mp3 = $this->mp3($wavPath, $dir . '/chapter.mp3');
            $ext = $mp3 !== null ? 'mp3' : 'wav';
            $file = $this->storage->storeOriginal((string) file_get_contents($mp3 ?? $wavPath), $ext);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $text = 'Read aloud by ' . $speaker->model . ($speaker->voices[0] !== '' ? ', voice ' . $speaker->voices[0] : '') . ($speaker->speed !== null ? ', at ' . $speaker->speed . 'x' : '') . ': ' . sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) . '.';
        $label = $part['prompt'] === self::PROMPT ? 'Audiobook' : 'Audiobook, ' . $part['title'];
        $kept = $this->analyses->save($part['of'], $part['prompt'], $label, $text, $by, $speaker->serverName, ['audio' => $file + ['seconds' => $seconds, 'turns' => \count($lines), 'text_sha' => self::textSha($part['text']), 'part' => $part['title']]]);
        if ($kept === null) {
            throw new LibraryException(LibraryException::INVALID);
        }

        return ['path' => $kept['path'], 'pid' => $kept['pid'], 'seconds' => $seconds, 'pieces' => \count($lines), 'ext' => $ext];
    }

    /**
     * Each line spoken and appended to one WAV file, the silence after it between, its header written last
     *
     * @param list<array{text: string, pause: float}> $lines
     * @param Closure(int, int): void $progress
     */
    private function speakTo(string $path, array $lines, Speaker $speaker, Closure $progress): int
    {
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new AiException('provider_error', 'Cannot write the audio');
        }
        $format = null;
        $bytes = 0;
        try {
            fwrite($out, str_repeat("\0", 44));
            foreach ($lines as $i => $line) {
                $progress($i + 1, \count($lines));
                @set_time_limit(300);
                try {
                    [$fmt, $pcm] = Wav::read($speaker->speak($line['text'], 0));
                } catch (\InvalidArgumentException $e) {
                    throw new AiException('provider_error', 'The speech server did not answer with PCM WAV audio', null, $e->getMessage());
                }
                if ($format !== null && $fmt !== $format) {
                    throw new AiException('provider_error', 'The speech server answered in more than one audio format');
                }
                $format ??= $fmt;
                $block = $fmt['channels'] * intdiv($fmt['bits'], 8);
                if ($i > 0) {
                    // A slower reading has longer silences: the pause follows the speed
                    $gap = str_repeat("\0", (int) round($lines[$i - 1]['pause'] / ($speaker->speed ?? 1.0) * $fmt['rate']) * $block);
                    fwrite($out, $gap);
                    $bytes += \strlen($gap);
                }
                fwrite($out, $pcm);
                $bytes += \strlen($pcm);
            }
            ['channels' => $channels, 'rate' => $rate, 'bits' => $bits] = $format ?? ['channels' => 1, 'rate' => Speaker::PCM_RATE, 'bits' => 16];
            $block = $channels * intdiv($bits, 8);
            rewind($out);
            fwrite($out, 'RIFF' . pack('V', 36 + $bytes) . 'WAVE'
                . 'fmt ' . pack('VvvVVvv', 16, 1, $channels, $rate, $rate * $block, $block, $bits)
                . 'data' . pack('V', $bytes));
        } finally {
            fclose($out);
        }

        return (int) round($bytes / max(1, $rate * $block));
    }

    /** $wav encoded to $mp3 by ffmpeg; null when it is missing or fails */
    private function mp3(string $wav, string $mp3): ?string
    {
        $argv = [$this->ffmpeg, '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-i', $wav, '-codec:a', 'libmp3lame', '-q:a', '5', $mp3];
        [$exit] = $this->runner !== null ? ($this->runner)($argv, self::ENCODE_SECONDS, []) : ProcessRun::run($argv, self::ENCODE_SECONDS);

        return $exit === 0 && is_file($mp3) && filesize($mp3) > 0 ? $mp3 : null;
    }
}
