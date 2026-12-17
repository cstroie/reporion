<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Audit;

use DateTimeImmutable;
use Reporion\Http\Request;
use Reporion\Storage\PageRecord;
use Reporion\Support\ReportPath;
use Reporion\Support\Fsync;
use RuntimeException;
use Throwable;

/**
 * The audit trail (docs/FORMATS.md §6): one append-only NDJSON file per
 * month in data/audit/, outside SQLite: an audit log in a rebuildable
 * cache would not be one (invariant 1). Same append discipline as
 * Storage\Journal: flock, write, fflush, fsync file and directory.
 *
 * A page path never appears in a line: only `path_hash` (invariant 8, D1):
 * `hmac:<hex>` under a key derived from the session secret (2026-12-17),
 * so a report path (day and name) cannot be found by hashing guesses; lines
 * written before, or by an instance with no secret, carry `sha256:<hex>`.
 *
 * Recording is best-effort by design: it runs after the write it describes
 * has already succeeded, and turning that success into an error response
 * would make the caller retry a write that happened (the duplicate-page
 * failure this deployment has seen). A failure goes to the PHP error log
 * instead, and `bin/reporion doctor` checks the directory is writable.
 */
final class AuditLog
{
    public function __construct(private readonly string $dir, private readonly string $secret = '')
    {
    }

    /**
     * @param array<string, scalar|null> $extra action-specific fields (e.g. `format` for an export)
     */
    public function record(
        string $action,
        string $actor,
        ?Request $request = null,
        ?string $pid = null,
        ?string $path = null,
        ?int $rev = null,
        string $outcome = 'ok',
        array $extra = [],
    ): void {
        $now = new DateTimeImmutable('now');
        $line = [
            'ts' => $now->format('Y-m-d\TH:i:sP'),
            'actor' => $actor,
            'action' => $action,
            'pid' => $pid,
            'path_hash' => $path !== null ? $this->hashPath($path) : null,
            'rev' => $rev,
            'ip' => $request?->remoteAddr ?: null,
            'ua' => $request !== null && $request->userAgent !== '' ? mb_substr($request->userAgent, 0, 160) : null,
            'outcome' => $outcome,
        ] + $extra;

        try {
            $this->append($now, array_filter($line, static fn (mixed $value): bool => $value !== null));
        } catch (Throwable $e) {
            error_log('reporion audit: could not record ' . $action . ': ' . $e->getMessage());
        }
    }

    /**
     * `page.read` (2026-12-17, docs/compliance-analysis.md G6): someone opened
     * a patient page (Support\ReportPath::isPatientPage()) that is not
     * public: the page view, a revision of it, its timeline, the API. A
     * public page, or any other page, is not recorded: the notes app alone
     * would fill the log. $via names the screen; $rev the revision shown.
     */
    public function recordRead(?string $actor, ?Request $request, PageRecord $record, string $via, ?int $rev = null): void
    {
        if ($record->visibility === 'public' || !ReportPath::isPatientPage($record->path, $record->frontmatter)) {
            return;
        }
        $this->record('page.read', $actor ?? 'anonymous', $request, $record->pid, $record->path, $rev ?? $record->rev, extra: ['via' => $via]);
    }

    /** How this log names a page: `hmac:<hex>` with the instance secret, else pathHash() */
    public function hashPath(string $path): string
    {
        return $this->secret === ''
            ? self::pathHash($path)
            : 'hmac:' . hash_hmac('sha256', $path, hash_hkdf('sha256', $this->secret, 32, 'reporion:audit-path'));
    }

    /** `sha256:<hex>` of a colon path: how a maintenance report names a page it cannot give a pid for */
    public static function pathHash(string $path): string
    {
        return 'sha256:' . hash('sha256', $path);
    }

    public function directory(): string
    {
        return $this->dir;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function append(DateTimeImmutable $now, array $line): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Cannot create audit directory');
        }

        $file = $this->dir . '/' . $now->format('Y-m') . '.ndjson';
        $fh = @fopen($file, 'ab');
        if ($fh === false) {
            throw new RuntimeException('Cannot open audit file');
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                throw new RuntimeException('Cannot lock audit file');
            }
            $bytes = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $written = fwrite($fh, $bytes) === \strlen($bytes) && fflush($fh);
            flock($fh, LOCK_UN);
            if (!$written) {
                throw new RuntimeException('Cannot write audit line');
            }
        } finally {
            fclose($fh);
        }

        Fsync::file($file);
        Fsync::directory($this->dir);
    }
}
