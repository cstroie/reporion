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
use Reporion\Support\SpokenText;
use Reporion\Support\Wav;

/**
 * The audiobook (2026-12-02, `bin/reporion library:audiobook`): a library book's chapters (D68),
 * or one source, read aloud word for word by the speech model of Admin → AI (Speaker), no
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

    /** Seconds of silence after the title, and between pieces */
    private const TITLE_PAUSE = 1.2;
    private const GAP = 0.35;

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
     * The pages to read for `library:{key}`: a book's chapters in their order, else the source alone
     *
     * @return array{head: PageRecord, book: bool, chapters: list<PageRecord>}
     *
     * @throws LibraryException invalid: no library source at that key the reader reads
     */
    public function chapters(string $key, User $reader): array
    {
        $path = $this->namespace . ':' . trim($key, ': ');
        $row = $this->index->findByPath($path, $reader);
        try {
            $head = $row !== null ? $this->storage->read($path) : null;
        } catch (PageNotFoundException) {
            $head = null;
        }
        if ($head === null || !LibrarySource::isSource($head->frontmatter) || Analyses::isAnalysis($head->frontmatter)) {
            throw new LibraryException(LibraryException::INVALID);
        }
        $isBook = (($head->frontmatter['csl'] ?? [])['type'] ?? null) === 'book' && ($head->frontmatter['children'] ?? null) === 'chapters';
        if (!$isBook) {
            return ['head' => $head, 'book' => false, 'chapters' => [$head]];
        }
        $rows = array_values(array_filter(
            $this->index->listNamespaceMeta($head->path, $reader),
            static fn (array $r): bool => ($r['meta']['book'] ?? null) === trim($key, ': ') && !Analyses::isAnalysis($r['meta']),
        ));
        usort($rows, static fn (array $a, array $b): int => [(int) ($a['meta']['sort'] ?? 0), $a['path']] <=> [(int) ($b['meta']['sort'] ?? 0), $b['path']]);
        $chapters = [];
        foreach ($rows as $r) {
            try {
                $chapters[] = $this->storage->read((string) $r['path']);
            } catch (PageNotFoundException) {
            }
        }

        return ['head' => $head, 'book' => true, 'chapters' => $chapters];
    }

    /** Whether $chapter's audio is there, made from its current text */
    public function done(PageRecord $chapter): bool
    {
        try {
            $kept = $this->storage->read(Analyses::pathFor($chapter->path, self::PROMPT));
        } catch (PageNotFoundException) {
            return false;
        }

        return \is_array($kept->frontmatter['audio'] ?? null) && (($kept->frontmatter[Analyses::KEY] ?? [])['of_sha'] ?? null) === Analyses::textSha($chapter);
    }

    /**
     * What is read for $chapter: its title as the first piece, then its text in pieces
     *
     * @return list<string>
     */
    public static function script(PageRecord $chapter, ?int $number): array
    {
        $title = \is_string($chapter->frontmatter['title'] ?? null) ? trim($chapter->frontmatter['title']) : '';
        $body = SpokenText::of($chapter->body);
        // The page's own first heading repeats the title: read once
        if ($title !== '' && str_starts_with(mb_strtolower($body), mb_strtolower(rtrim($title, '.:') . '.'))) {
            $body = ltrim(mb_substr($body, mb_strlen(rtrim($title, '.:')) + 1));
        }
        $heading = trim(($number !== null ? $number . '. ' : '') . rtrim($title, '.:'));

        return [...($heading !== '' ? [$heading . '.'] : []), ...SpokenText::pieces($body)];
    }

    /**
     * Reads $chapter aloud and keeps it beside the chapter
     *
     * @param Closure(int, int): void $progress called with (piece, pieces) before each request
     *
     * @return array{path: string, pid: string, seconds: int, pieces: int, ext: string}
     *
     * @throws AiException identifier_leak (nothing sent), or the speech server's failure
     * @throws LibraryException no_text: nothing to read; invalid: a page at the audio's path that is not a saved analysis
     */
    public function read(PageRecord $chapter, ?int $number, Speaker $speaker, User $by, Closure $progress): array
    {
        $lines = array_values(array_filter(array_map(Context::speakable(...), self::script($chapter, $number)), static fn (string $l): bool => $l !== ''));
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
        $text = 'Read aloud by ' . $speaker->model . ($speaker->voices[0] !== '' ? ', voice ' . $speaker->voices[0] : '') . ': ' . sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) . '.';
        $kept = $this->analyses->save($chapter, self::PROMPT, 'Audiobook', $text, $by, $speaker->serverName, ['audio' => $file + ['seconds' => $seconds, 'turns' => \count($lines)]]);
        if ($kept === null) {
            throw new LibraryException(LibraryException::INVALID);
        }

        return ['path' => $kept['path'], 'pid' => $kept['pid'], 'seconds' => $seconds, 'pieces' => \count($lines), 'ext' => $ext];
    }

    /**
     * Each line spoken and appended to one WAV file, its header written last
     *
     * @param list<string> $lines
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
                    [$fmt, $pcm] = Wav::read($speaker->speak($line, 0));
                } catch (\InvalidArgumentException $e) {
                    throw new AiException('provider_error', 'The speech server did not answer with PCM WAV audio', null, $e->getMessage());
                }
                if ($format !== null && $fmt !== $format) {
                    throw new AiException('provider_error', 'The speech server answered in more than one audio format');
                }
                $format ??= $fmt;
                $block = $fmt['channels'] * intdiv($fmt['bits'], 8);
                if ($i > 0) {
                    $gap = str_repeat("\0", (int) round(($i === 1 ? self::TITLE_PAUSE : self::GAP) * $fmt['rate']) * $block);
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
