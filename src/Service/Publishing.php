<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Service;

use InvalidArgumentException;
use Reporion\Audit\AuditLog;
use Reporion\Exception\SourceVisibilityException;
use Reporion\Http\Request;
use Reporion\Storage\PageRecord;
use Reporion\Storage\StorageInterface;
use Reporion\Support\LibrarySource;
use Reporion\Support\PageTitle;
use Reporion\Support\ReportPath;

/**
 * Changing a page's visibility (PATCH /pages/{path}/meta, the page's
 * Visibility… action): D16: making a page public is a deliberate, noisy
 * act, so it first shows exactly what becomes visible and applies only with
 * an explicit acknowledgement; it is audited as page.publish.
 *
 * A signed report is never changed here (decided 2026-09-26): visibility is
 * inside the signed digest, so a change would un-sign it. Publish a
 * duplicate instead (Service\Duplicates never copies patient fields), or
 * correct and re-sign.
 */
final class Publishing
{
    public const VISIBILITIES = ['private', 'unlisted', 'public'];

    public function __construct(
        private readonly StorageInterface $storage,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * What a public page shows, and what stays hidden, for the confirmation
     * step.
     *
     * @param int $attachedMedia files attached to the page (Storage::mediaOf()): they
     *                           become fetchable by everyone along with it
     *
     * @return array{path: string, title: string, pathLooksPersonal: bool, hiddenPatientFields: list<string>, attachedMedia: int, patientPage: bool}
     */
    public static function preview(PageRecord $page, int $attachedMedia = 0): array
    {
        return self::previewOf($page->path, $page->frontmatter, $attachedMedia, $page->body);
    }

    /**
     * preview() for a page as it is being edited: its frontmatter not yet
     * saved, or a page not yet created.
     *
     * @param array<string, mixed> $frontmatter
     *
     * @return array{path: string, title: string, pathLooksPersonal: bool, hiddenPatientFields: list<string>, attachedMedia: int, patientPage: bool}
     */
    public static function previewOf(string $path, array $frontmatter, int $attachedMedia = 0, string $body = ''): array
    {
        $hidden = [];
        if (\is_array($frontmatter['patient'] ?? null)) {
            foreach (array_keys($frontmatter['patient']) as $key) {
                $hidden[] = 'patient.' . $key;
            }
        }

        return [
            'path' => $path,
            'title' => PageTitle::of($frontmatter, $body) ?: $path,
            // The D1 path shape {yymmdd}-{name}: the URL itself would name the patient
            'pathLooksPersonal' => ReportPath::looksLikeReportName(ReportPath::leaf($path)),
            'hiddenPatientFields' => $hidden,
            'attachedMedia' => $attachedMedia,
            // Unlisted needs the acknowledgement too on a patient page (exposes())
            'patientPage' => self::isPatientPage($path, $frontmatter),
        ];
    }

    /** Whether $changes would expose $page further: the D16 acknowledgement step (see exposes()) */
    public static function needsAcknowledgement(PageRecord $page, array $changes): bool
    {
        $to = $changes['visibility'] ?? null;

        return \is_string($to) && self::exposes($page->path, self::merge($page->frontmatter, $changes), $page->visibility, $to);
    }

    /**
     * Whether going from visibility $from to $to needs the D16 acknowledgement:
     * becoming public always; becoming unlisted from private when the page is
     * about a patient (a report path or a `patient` block), since an unlisted
     * address is readable by anyone who has it (amended 2026-12-17). $from is
     * `private` for a page not written yet.
     *
     * @param array<string, mixed> $frontmatter the page as it would be saved
     */
    public static function exposes(string $path, array $frontmatter, string $from, string $to): bool
    {
        if ($to === 'public') {
            return $from !== 'public';
        }

        return $to === 'unlisted' && $from === 'private' && self::isPatientPage($path, $frontmatter);
    }

    /** @param array<string, mixed> $frontmatter */
    public static function isPatientPage(string $path, array $frontmatter): bool
    {
        return ReportPath::isReport($path) || \is_array($frontmatter['patient'] ?? null);
    }

    /**
     * $current with $changes laid over it: a key set to null is removed,
     * every other key is set, `status` is never touched this way (signing
     * is its own action). The one merge rule shared by every frontmatter
     * writer that is not a raw-document round trip (`PATCH /pages/{path}/meta`
     * here, the editor's Details panel: phase 14: elsewhere): a key
     * $changes does not mention is never touched, so nothing not shown to
     * whoever is editing is ever silently dropped.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    public static function merge(array $current, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if ($key === 'status') {
                continue;
            }
            if ($value === null) {
                unset($current[$key]);
            } else {
                $current[$key] = $value;
            }
        }

        return $current;
    }

    /**
     * Apply frontmatter $changes as one new revision: a key set to null is
     * removed, `status` is never set this way (signing is its own action).
     * Audited as page.save, plus page.publish when the change needed the
     * acknowledgement (public, or a patient page made unlisted).
     *
     * A signed report is refused here (see the class docblock): this is
     * this endpoint's own, stricter rule, not merge()'s: the editor's own
     * save (a full document, D3) allows correcting a signed report, since
     * that has always created a new draft revision needing re-signing.
     *
     * $minor: overwrite the unsigned revision $baseRev in place (Storage save()'s minor edit)
     * instead of adding one; the sign screen's summary and tags use it.
     *
     * $note: the revision note (the API's `note`); none: `metadata`, or `visibility: …`
     *
     * @param array<string, mixed> $changes
     *
     * @throws InvalidArgumentException for an unknown visibility or a signed page
     * @throws \Reporion\Exception\RevisionConflictException when $baseRev is stale
     */
    public function apply(PageRecord $page, array $changes, int $baseRev, string $actor, ?Request $request = null, bool $minor = false, ?string $note = null): PageRecord
    {
        if (LibrarySource::refusesVisibility(self::merge($page->frontmatter, $changes))) {
            throw new SourceVisibilityException();
        }
        if (isset($changes['visibility']) && !\in_array($changes['visibility'], self::VISIBILITIES, true)) {
            throw new InvalidArgumentException('visibility must be private, unlisted or public');
        }
        if ($page->status === 'signed') {
            throw new InvalidArgumentException(t('vis.err_signed'));
        }

        $frontmatter = self::merge($page->frontmatter, $changes);
        // The caller's own note, after `visibility: …` when that changes: publishing stays visible in the history (D16)
        $own = $note;
        $note = isset($changes['visibility']) ? 'visibility: ' . $changes['visibility'] . ($own !== null ? ' · ' . $own : '') : ($own ?? 'metadata');
        // A minor change keeps the revision's own note (the revision is overwritten, not added)
        $saved = $this->storage->save($page->path, $frontmatter, $page->body, $baseRev, $actor, $minor ? null : $note, minor: $minor);

        $this->audit->record('page.save', $actor, $request, $saved->pid, $saved->path, $saved->rev, extra: ['meta_only' => true]);
        if (self::needsAcknowledgement($page, $changes)) {
            $this->audit->record('page.publish', $actor, $request, $saved->pid, $saved->path, $saved->rev, extra: ['acknowledged' => true, 'visibility' => $changes['visibility']]);
        }

        return $saved;
    }
}
