<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Controller;

use InvalidArgumentException;
use Reporion\Audit\AuditLog;
use Reporion\Auth\User;
use Reporion\Exception\PageExistsException;
use Reporion\Exception\PageNotFoundException;
use Reporion\Exception\RevisionConflictException;
use Reporion\Http\ApiResponse;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\TemplateLintText;
use Reporion\Index\IndexInterface;
use Reporion\Service\Duplicates;
use Reporion\Service\ExamAccessions;
use Reporion\Service\FrontmatterGuess;
use Reporion\Service\PageMoves;
use Reporion\Service\Publishing;
use Reporion\Service\Render;
use Reporion\Service\Signing;
use Reporion\Storage\PageRecord;
use Reporion\Storage\StorageInterface;
use Reporion\Support\ConclusionSummary;
use Reporion\Support\DocumentFormat;
use Reporion\Support\Exams;
use Reporion\Support\Merge3;
use Reporion\Support\ReportPath;
use Reporion\Support\TemplateLint;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * POST /pages, PUT /pages/{path}, DELETE /pages/{path} (docs/architecture-api.md
 * Table 2: Pages). D35–D37: a write requires an `editor` (or `owner`)
 * grant covering the target path's namespace, not just being signed in.
 * Refused as 404, not 401/403, same as an anonymous caller: these are
 * writes, not reads of a public page, and their existence is not
 * information worth confirming to a caller who cannot use them either way
 * (invariant 9's "404, never 403" reasoning extended past anonymous).
 *
 * Every response is written through Storage with the real signed-in
 * username as the actor, not a fixed 'owner' string: meta.json's
 * append-only revlog is what "who wrote this" (D35/D37: whoever holds the
 * write grant signs their own work) actually depends on.
 *
 * No Idempotency-Key: dropped (owner, 2026-10-09, docs/FORMATS.md §7)
 * a save carries its base revision (409 when stale), signing is
 * idempotent per revision.
 */
final class PagesApiController
{
    /** The longest revision note a write may carry (characters) */
    private const NOTE_MAX = 500;

    public function __construct(
        private readonly StorageInterface $storage,
        private readonly Signing $signing,
        private readonly AuditLog $audit,
        private readonly PageMoves $moves,
        private readonly IndexInterface $index,
        private readonly Render $render,
        private readonly Publishing $publishing,
        private readonly ExamAccessions $examAccessions,
        // The library's namespace: a person's text there never holds a patient's CNP (2026-11-04)
        private readonly string $libraryNamespace = 'library',
    ) {
    }

    /**
     * GET /pages: the listing (docs/architecture-api.md): pages the caller
     * can see (Index::listRecent(), the listing predicate: anonymous gets
     * public pages only), newest update first. Filters: ns, modality,
     * region, site, status, from / to (study date), updated_by. Paging:
     * limit (≤ 200, default 50) and offset; `fields=meta,body` adds each page's frontmatter and
     * text (withFields()). -> { data: […], page: {limit, offset, next} }
     */
    public function index(Request $request, ?User $principal): Response
    {
        $q = $request->query;
        $filters = [];
        foreach (['ns' => 'ns', 'modality' => 'modality', 'region' => 'region', 'site' => 'site', 'status' => 'status', 'updated_by' => 'updated_by', 'from' => 'study_from', 'to' => 'study_to'] as $param => $filter) {
            if (\is_string($q[$param] ?? null) && $q[$param] !== '') {
                $filters[$filter] = trim($q[$param], ' :');
            }
        }
        $limit = isset($q['limit']) && ctype_digit((string) $q['limit']) ? max(1, min(200, (int) $q['limit'])) : 50;
        $offset = isset($q['offset']) && ctype_digit((string) $q['offset']) ? (int) $q['offset'] : 0;

        // `fields=meta,body` (2026-10-24): each page's frontmatter and text too, read as GET /pages/{path} reads them
        $extra = array_values(array_intersect(['meta', 'body'], array_map('trim', explode(',', \is_string($q['fields'] ?? null) ? $q['fields'] : ''))));

        // One extra row tells whether there is a next page
        $rows = $this->index->listRecent($principal, $filters, $limit + 1, $offset);
        $next = \count($rows) > $limit ? $offset + $limit : null;
        $rows = \array_slice($rows, 0, $limit);

        return ApiResponse::json([
            'data' => array_map(fn (array $row): array => $this->withFields([
                'pid' => (string) $row['pid'],
                'path' => (string) $row['path'],
                'title' => (string) $row['title'],
                'rev' => (int) $row['rev'],
                'status' => (string) $row['status'],
                'visibility' => (string) $row['visibility'],
                'site' => $row['site'],
                'modality' => ($row['modality'] ?? '') !== '' ? explode(', ', (string) $row['modality']) : [],
                'study_date' => $row['study_date'],
                'summary' => $row['summary'],
                'updated' => (string) $row['updated'],
                'updated_by' => (string) $row['updated_by'],
            ], $extra, $principal), $rows),
            'page' => ['limit' => $limit, 'offset' => $offset, 'next' => $next],
        ]);
    }

    /**
     * A listed page with the `fields` asked for: `meta` (no patient block for an anonymous caller, as
     * show() and the public layout) and `body`. The row passed the listing predicate already
     * (invariant 6); a page whose file cannot be read now is listed without them.
     *
     * @param array<string, mixed> $item
     * @param list<string>         $fields
     *
     * @return array<string, mixed>
     */
    private function withFields(array $item, array $fields, ?User $principal): array
    {
        if ($fields === []) {
            return $item;
        }
        try {
            $record = $this->storage->read((string) $item['path']);
        } catch (RuntimeException) {
            return $item;
        }
        if (\in_array('meta', $fields, true)) {
            $item['meta'] = $record->frontmatter;
            if ($principal === null) {
                unset($item['meta']['patient']);
            }
        }
        if (\in_array('body', $fields, true)) {
            $item['body'] = $record->body;
        }

        return $item;
    }

    /**
     * GET /pages/{path}: frontmatter, raw markdown and rendered HTML
     * (`?render=0` skips the HTML). The page's own access rule; an
     * anonymous caller never gets the patient block (as the public layout
     * never shows it).
     */
    public function show(Request $request, string $path, ?User $principal): Response
    {
        if ($this->index->findByPath($path, $principal) === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $record = $this->storage->read($path);
        $this->audit->recordRead($principal?->username, $request, $record, 'api');
        $frontmatter = $record->frontmatter;
        if ($principal === null) {
            unset($frontmatter['patient']);
        }

        $payload = [
            'pid' => $record->pid,
            'path' => $record->path,
            'rev' => $record->rev,
            'status' => $record->status,
            'visibility' => $record->visibility,
            'meta' => $frontmatter,
            'body' => $record->body,
        ];
        // A report's values read in every shape it may be stored in (D48): `meta` is what is stored,
        // `report` what a reader wants without walking the exams. Read only: never written back
        if (ReportPath::isReport($record->path)) {
            $payload['report'] = self::reportView($record->frontmatter);
        }
        // A report template: what the Create action would read badly (Support\TemplateLint), for a signed-in caller
        if ($principal !== null && TemplateLint::applies($record->path, $record->frontmatter)) {
            $payload['lint'] = array_map(static fn (array $p): array => $p + ['message' => TemplateLintText::message($p)], TemplateLint::problems($record->frontmatter, $record->body));
        }
        if (($request->query['render'] ?? null) !== '0') {
            $payload['html'] = $this->render->body($record->body, $record->frontmatter, $request->basePath)->html;
        }

        return ApiResponse::json($payload);
    }

    /**
     * POST /pages { path, meta, body?, note? } or { path, document, note? } -> 201
     * { pid, path, rev }. Without frontmatter (no `meta`, or a document
     * with no block), Service\FrontmatterGuess fills it from the page.
     */
    public function create(Request $request, ?User $principal): Response
    {
        // A coarse gate, not the real check: the target namespace lives in
        // the JSON body, not a route parameter, so there is nothing to run
        // canWrite() against yet. This only rules out a caller who could
        // never create a page anywhere (anonymous, or a pure viewer)
        // still 404 for them regardless of what they submit, matching
        // invariant 9's "never confirm a restricted route's existence."
        if ($principal === null || !$principal->hasAnyWriteAccess()) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        $fields = $request->json();
        $path = $fields['path'] ?? null;
        $meta = $fields['meta'] ?? null;
        $body = $fields['body'] ?? '';
        if (\is_string($fields['document'] ?? null)) {
            try {
                [$meta, $body] = DocumentFormat::parseOrBare($fields['document']);
            } catch (RuntimeException | ParseException $e) {
                return ApiResponse::error(422, 'invalid_document', t('editor.err_parse', [$e->getMessage()]));
            }
        }
        // No frontmatter sent: what the page itself says (decided 2026-09-27)
        if ($meta === null && \is_string($path) && $path !== '' && \is_string($body)) {
            $meta = FrontmatterGuess::forNewPage($path, $body);
        }

        if (!\is_string($path) || $path === '' || !\is_array($meta) || !\is_string($body)) {
            return ApiResponse::error(422, 'invalid_body', '"path" (string) is required, with "meta" (object) and "body", or a "document".');
        }

        // Now that $path is well-formed, the real per-namespace check: a
        // real editor grant elsewhere still gets 404 here, not 422: the
        // path was fine, they just aren't entitled to write under it.
        if (!$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        // D16 (2026-12-17): a patient page written straight to public or unlisted asks for the acknowledgement, as PATCH meta does
        $exposedAs = self::exposedPatientPage($path, $meta, 'private');
        if ($exposedAs !== null && ($fields['acknowledge'] ?? null) !== true) {
            return self::acknowledgeRequired($path, $meta, $body);
        }

        // A multi-exam report's exams get their accessions now, as on a save (phase 12, D20)
        $meta = $this->examAccessions->fill($path, $meta);
        $meta = ConclusionSummary::fill($path, $meta, $body);
        if (\Reporion\Service\Library\Library::refusesText($path, $meta, $body, $this->libraryNamespace)) {
            return ApiResponse::error(422, 'patient_data', t('library.err_text_patient'));
        }
        try {
            // Exclusive: a page there is a 409, never a quiet `{path}-2` (a repeated create)
            $record = $this->storage->create($path, $meta, $body, $principal->username, self::note($fields), exclusive: true);
        } catch (InvalidArgumentException) {
            return ApiResponse::error(422, 'invalid_path', 'The given path is not valid.');
        } catch (PageExistsException) {
            return ApiResponse::error(409, 'exists', 'A page already exists at this path; update it with PUT /api/v1/pages/{path}.', ['path' => $path]);
        }
        // A page the assistant proposed (Studio's template, D8): its note says so, and so does the audit line
        $assisted = self::assisted(self::note($fields));
        $this->audit->record('page.create', $principal->username, $request, $record->pid, $record->path, $record->rev, extra: $assisted !== [] ? ['assisted' => $assisted] : []);
        if ($exposedAs !== null) {
            $this->audit->record('page.publish', $principal->username, $request, $record->pid, $record->path, $record->rev, extra: ['acknowledged' => true, 'visibility' => $exposedAs]);
        }

        return $this->recordResponse($record, 201);
    }

    /**
     * PUT /pages/{path} { meta, body?, base_rev, note? } or { document, base_rev, note? }
     * -> 200 { pid, path, rev }, or 409 { error: { code: 'conflict' },
     * current, submitted_base_rev } with both bodies for the editor's
     * three-way merge (A2). `document` is the whole raw page. YAML
     * frontmatter and body: parsed here exactly as the editor's plain form
     * save does (Support\DocumentFormat); a document that does not parse is
     * 422 and nothing is saved. `merge: true` merges a stale save instead of
     * refusing it (saveMerged(), D55).
     */
    public function save(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        $fields = $request->json();
        $meta = $fields['meta'] ?? null;
        $body = $fields['body'] ?? '';
        $baseRev = $fields['base_rev'] ?? null;
        if (\is_string($fields['document'] ?? null)) {
            try {
                [$meta, $body] = DocumentFormat::parseOrBare($fields['document']);
            } catch (RuntimeException | ParseException $e) {
                return ApiResponse::error(422, 'invalid_document', t('editor.err_parse', [$e->getMessage()]));
            }
            // The frontmatter left out: the page keeps the one it has
            if ($meta === null) {
                try {
                    $meta = $this->storage->read($path)->frontmatter;
                } catch (PageNotFoundException) {
                    return ApiResponse::error(404, 'not_found', 'Not found.');
                }
            }
        }

        if (!\is_array($meta) || !\is_string($body) || !\is_int($baseRev)) {
            return ApiResponse::error(422, 'invalid_body', '"meta" (object), "body" (string) and "base_rev" (integer) are required.');
        }
        $minor = ($fields['minor'] ?? false) === true;

        try {
            $previous = $this->storage->read($path);
        } catch (PageNotFoundException) {
            $previous = null;
        }
        $previousBody = $previous?->body;
        // D16 (2026-12-17): as on a create
        $exposedAs = self::exposedPatientPage($path, $meta, $previous?->visibility ?? 'private');
        if ($exposedAs !== null && ($fields['acknowledge'] ?? null) !== true) {
            return self::acknowledgeRequired($path, $meta, $body);
        }
        // An exam added since the last save gets its accession now (phase 12, D20)
        $meta = $this->examAccessions->fill($path, $meta);
        $meta = ConclusionSummary::fill($path, $meta, $body, $previousBody);
        if (\Reporion\Service\Library\Library::refusesText($path, $meta, $body, $this->libraryNamespace, $previousBody)) {
            return ApiResponse::error(422, 'patient_data', t('library.err_text_patient'));
        }
        try {
            // A minor edit keeps its revision's note, as in the editor
            $record = $this->storage->save($path, $meta, $body, $baseRev, $principal->username, $minor ? null : self::note($fields), minor: $minor);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        } catch (RevisionConflictException $e) {
            if (($fields['merge'] ?? false) === true) {
                return $this->saveMerged($request, $path, $meta, $body, $e, $principal, self::note($fields));
            }

            return ApiResponse::json([
                'error' => ['code' => 'conflict', 'message' => 'The page has a newer revision than base_rev.'],
                'submitted_base_rev' => $e->submittedBaseRev,
                'current' => $this->recordPayload($e->current),
            ], 409);
        }
        $this->audit->record('page.save', $principal->username, $request, $record->pid, $record->path, $record->rev);
        if ($exposedAs !== null) {
            $this->audit->record('page.publish', $principal->username, $request, $record->pid, $record->path, $record->rev, extra: ['acknowledged' => true, 'visibility' => $exposedAs]);
        }

        return $this->recordResponse($record, 200);
    }

    /**
     * The visibility a write would expose a patient page at (Publishing::exposes()
     * on a report path or a `patient` block), else null. Only patient pages are
     * held on POST and PUT; any page is on PATCH meta.
     *
     * @param array<string, mixed> $meta
     */
    private static function exposedPatientPage(string $path, array $meta, string $from): ?string
    {
        $to = $meta['visibility'] ?? null;

        return \is_string($to) && Publishing::isPatientPage($path, $meta) && Publishing::exposes($path, $meta, $from, $to) ? $to : null;
    }

    /** @param array<string, mixed> $meta */
    private static function acknowledgeRequired(string $path, array $meta, string $body): Response
    {
        return ApiResponse::json([
            'error' => ['code' => 'acknowledge_required', 'message' => 'Making this page public, or a patient page unlisted, needs "acknowledge": true.'],
            'preview' => Publishing::previewOf($path, $meta, 0, $body),
        ], 409);
    }

    /**
     * A stale PUT with `merge: true` (the notes app, D55): the body merged
     * line by line (Support\Merge3) from the revision it started from
     * (base_rev), what the page holds now and what was sent; the
     * frontmatter key by key (mergeMeta(): the notes app's `title`). Clean -> saved as a new revision, 200
     * with `merged: true`; overlapping edits -> 409 with the text and its
     * conflict markers in `merged`, nothing saved. A signed page, or a
     * base_rev the attic does not hold, is the plain 409.
     */
    /**
     * @param array<string, mixed> $meta the frontmatter sent
     */
    private function saveMerged(Request $request, string $path, array $meta, string $body, RevisionConflictException $e, User $principal, ?string $note = null): Response
    {
        $current = $e->current;
        $conflict = [
            'error' => ['code' => 'conflict', 'message' => 'The page has a newer revision than base_rev.'],
            'submitted_base_rev' => $e->submittedBaseRev,
            'current' => $this->recordPayload($current),
        ];
        if ($current->status === 'signed' || $e->submittedBaseRev < 1 || $e->submittedBaseRev > $current->rev) {
            return ApiResponse::json($conflict, 409);
        }
        try {
            [$baseMeta, $base] = DocumentFormat::parse($this->storage->readRevision($path, $e->submittedBaseRev));
        } catch (PageNotFoundException | RuntimeException | ParseException) {
            return ApiResponse::json($conflict, 409);
        }

        $merge = Merge3::merge($base, $current->body, $body);
        if ($merge['conflicts'] > 0) {
            return ApiResponse::json($conflict + ['merged' => $merge['text'], 'conflicts' => $merge['conflicts']], 409);
        }

        $meta = ConclusionSummary::fill($path, self::mergeMeta($baseMeta, $current->frontmatter, $meta), $merge['text'], $current->body);
        try {
            $record = $this->storage->save($path, $meta, $merge['text'], $current->rev, $principal->username, $note);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        } catch (RevisionConflictException $again) {
            // Saved again in between: the client retries from the newer revision
            return ApiResponse::json([
                'error' => ['code' => 'conflict', 'message' => 'The page has a newer revision than base_rev.'],
                'submitted_base_rev' => $e->submittedBaseRev,
                'current' => $this->recordPayload($again->current),
            ], 409);
        }
        $this->audit->record('page.save', $principal->username, $request, $record->pid, $record->path, $record->rev, extra: ['merged_from' => $e->submittedBaseRev]);

        return ApiResponse::json($this->recordPayload($record) + ['merged' => true], 200);
    }

    /**
     * PUT /pages/{path}/autosave { base_rev, raw, form } -> 204: the server
     * autosave of the editor (D25 amended 2026-10-12): the editor's form kept
     * as the caller's own disposable draft in the page's directory, never a
     * revision. Writers of the page only (404 otherwise); 409 and nothing
     * stored when base_rev is no longer the current revision (the editor is
     * behind, and an autosave landing after a Save cannot leave a stale
     * draft); 422 for a missing field or a form over the size limit. Not
     * audited (a minute-by-minute write of disposable text).
     */
    public function saveDraft(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $fields = $request->json();
        if (!\is_int($fields['base_rev'] ?? null) || !\is_string($fields['form'] ?? null) || !\is_bool($fields['raw'] ?? false)) {
            return ApiResponse::error(422, 'invalid_body', '"base_rev" (integer), "raw" (boolean) and "form" (string) are required.');
        }
        try {
            $this->storage->saveDraft($path, $principal->username, $fields['base_rev'], ($fields['raw'] ?? false) === true, $fields['form']);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        } catch (RevisionConflictException $e) {
            return ApiResponse::json([
                'error' => ['code' => 'conflict', 'message' => 'The page has a newer revision than base_rev.'],
                'submitted_base_rev' => $e->submittedBaseRev,
                'current_rev' => $e->current->rev,
            ], 409);
        } catch (InvalidArgumentException) {
            return ApiResponse::error(422, 'too_large', 'The draft is too large.');
        }

        return new Response(204, '', []);
    }

    /**
     * GET /pages/{path}/autosave -> 200 { ts, base_rev, current_rev, stale, raw }
     * the caller's own draft, metadata only (its text comes back only
     * through the editor's restore), or 404 when there is none.
     */
    public function showDraft(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        try {
            $draft = $this->storage->readDraft($path, $principal->username);
        } catch (PageNotFoundException) {
            $draft = null;
        }
        if ($draft === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        return ApiResponse::json([
            'ts' => $draft['ts'],
            'base_rev' => $draft['base_rev'],
            'current_rev' => $draft['current_rev'],
            'stale' => $draft['base_rev'] !== $draft['current_rev'],
            'raw' => $draft['raw'],
        ]);
    }

    /** DELETE /pages/{path}/autosave -> 204: the caller's own draft discarded (none is fine) */
    public function discardDraft(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        try {
            $this->storage->discardDraft($path, $principal->username);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        return new Response(204, '', []);
    }

    /**
     * DELETE /pages/{path} -> 200 { deleted: true, path }. Soft delete only
     * (moves to trash/): ?purge=1 (permanent, owner-only, audited per D3b)
     * is not implemented; there is no audit log infrastructure yet to
     * satisfy "writes an audit entry naming the operator" (see
     * docs/BUILD_LOG.md).
     */
    public function delete(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        // ?purge=1: gone for good, not just trashed: owner-only (D3b), and
        // a signed page additionally needs include_signed=1
        $purge = ($request->query['purge'] ?? null) === '1';
        if ($purge && !$principal->isOwner) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        try {
            $deleted = $this->storage->read($path);
            if ($purge && $deleted->meta['signatures'] !== [] && ($request->query['include_signed'] ?? null) !== '1') {
                return ApiResponse::error(422, 'signed', 'Signed content is purged only with include_signed=1 (D3b).');
            }
            // With its saved analyses, and for a head page (D61) the pages under it
            $this->moves->trash($path, $principal->username, $request);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        } catch (\Reporion\Exception\SubtreeMoveException $e) {
            return ApiResponse::error(409, 'subtree_signed', $e->getMessage());
        }
        if ($purge) {
            $this->storage->purge($deleted->pid, $principal->username, includeSigned: true);
            $this->audit->record('page.purge', $principal->username, $request, $deleted->pid, $deleted->path, $deleted->rev, extra: ['signed' => $deleted->meta['signatures'] !== []]);

            return ApiResponse::json(['deleted' => true, 'purged' => true, 'path' => $path]);
        }

        return ApiResponse::json(['deleted' => true, 'path' => $path]);
    }

    /**
     * POST /pages/{path}/revert { to: 6 } -> 200 { pid, path, rev }. A2:
     * writes a brand new revision, never rewrites history: the response's
     * `rev` is always the *new* revision number, one past whatever was
     * current before this call, never `to` itself.
     */
    public function revert(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        $fields = $request->json();
        $to = $fields['to'] ?? null;

        if (!\is_int($to)) {
            return ApiResponse::error(422, 'invalid_body', '"to" (integer revision number) is required.');
        }

        try {
            $record = $this->storage->revert($path, $to, $principal->username);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $this->audit->record('page.revert', $principal->username, $request, $record->pid, $record->path, $record->rev, extra: ['to' => $to]);

        return $this->recordResponse($record, 200);
    }

    /**
     * POST /pages/{path}/sign { parafa? } -> 200 { pid, path, rev, status },
     * or 422 { error: { code: 'incomplete', fields: [...] } } if a
     * resources/schema-required field is missing (D7: required blocks signing,
     * never saving). D37: the write grant is the whole authority check
     * whoever can write here signs as themselves, no separate review step.
     */
    public function sign(Request $request, string $path, ?User $principal): Response
    {
        // Seen, but not theirs to sign: an owner who is not a radiologist (D37 amended, D47): a 403;
        // anyone else who may not write it: not there
        if ($principal !== null && !$principal->isRadiologist() && $principal->canRead($path)) {
            return ApiResponse::error(403, 'not_radiologist', 'Only a radiologist may sign.');
        }
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        try {
            $record = $this->storage->read($path);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        // Already signed: a retry by the same signer is the idempotent no-op;
        // anyone else must not get a 200 (and a page.sign audit line) for a
        // signature that is not theirs.
        if (Signing::isSigned($record)) {
            foreach ((array) ($record->meta['signatures'] ?? []) as $signature) {
                if (\is_array($signature) && (int) ($signature['rev'] ?? 0) === $record->rev && ($signature['by'] ?? null) !== $principal->username) {
                    return ApiResponse::error(409, 'already_signed', 'This revision is already signed by someone else.');
                }
            }

            return $this->recordResponse($record, 200);
        }

        $missing = $this->signing->missing($record);
        if ($missing !== []) {
            return ApiResponse::error(422, 'incomplete', 'Required fields missing for signing.', ['missing' => $missing]);
        }

        $fields = $request->json();
        $parafa = \is_string($fields['parafa'] ?? null) ? $fields['parafa'] : null;

        $signed = $this->signing->sign($record, $principal, $parafa, $request);

        return $this->recordResponse($signed, 200);
    }

    /**
     * POST /pages/{path}/move { to } -> 200 { pid, path, rev, links_fixed,
     * links_left_signed, links_skipped }. Write access at both paths; 422 for a taken or
     * invalid target (docs/architecture-api.md).
     */
    public function move(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $to = $request->json()['to'] ?? null;
        if (!\is_string($to) || trim($to, " \t:") === '') {
            return ApiResponse::error(422, 'invalid_body', '"to" (string path) is required.');
        }
        $to = trim($to, " \t:");
        if (!$principal->canWrite($to)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        try {
            $result = $this->moves->move($path, $to, $principal->username, $request);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        } catch (\Reporion\Exception\SubtreeMoveException $e) {
            // D61: a head page's subtree that cannot follow it (signed, a report, a taken path): nothing moved
            return ApiResponse::error(409, 'subtree_' . $e->reason, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error(422, 'invalid_target', $e->getMessage());
        }

        return ApiResponse::json([
            'pid' => $result['moved']->pid,
            'path' => $result['moved']->path,
            'rev' => $result['moved']->rev,
            'links_fixed' => \count($result['fixed']),
            'links_left_signed' => $result['skippedSigned'],
            'links_skipped' => $result['skipped'],
        ]);
    }

    /**
     * PATCH /pages/{path}/meta { meta, base_rev, acknowledge?, minor? }: frontmatter
     * only, one new revision (Service\Publishing); `minor: true` overwrites the
     * unsigned revision base_rev instead (the response's `rev` is then base_rev). A signed report is
     * refused (409 `signed`); making a page public without
     * `acknowledge: true` returns 409 `acknowledge_required` with a `preview`
     * of what would become visible (D16).
     */
    public function meta(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $fields = $request->json();
        $changes = $fields['meta'] ?? null;
        $baseRev = $fields['base_rev'] ?? null;
        if (!\is_array($changes) || !\is_int($baseRev)) {
            return ApiResponse::error(422, 'invalid_body', '"meta" (object) and "base_rev" (integer) are required.');
        }

        try {
            $page = $this->storage->read($path);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if ($page->status === 'signed') {
            return ApiResponse::error(409, 'signed', t('vis.err_signed'));
        }
        if (Publishing::needsAcknowledgement($page, $changes) && ($fields['acknowledge'] ?? null) !== true) {
            return ApiResponse::json([
                'error' => ['code' => 'acknowledge_required', 'message' => 'Making this page public, or a patient page unlisted, needs "acknowledge": true.'],
                'preview' => Publishing::preview($page, \count($this->storage->mediaOf($page->path))),
            ], 409);
        }

        try {
            $saved = $this->publishing->apply($page, $changes, $baseRev, $principal->username, $request, ($fields['minor'] ?? false) === true, self::note($fields));
        } catch (RevisionConflictException $e) {
            return ApiResponse::json([
                'error' => ['code' => 'conflict', 'message' => 'The page has a newer revision than base_rev.'],
                'submitted_base_rev' => $e->submittedBaseRev,
                'current' => $this->recordPayload($e->current),
            ], 409);
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error(422, 'invalid_meta', $e->getMessage());
        }

        return $this->recordResponse($saved, 200);
    }

    /**
     * POST /pages/{path}/restore -> 200 { pid, path, rev }: the most
     * recently deleted page that lived at {path}, back at that path or the
     * next free -N one. Write access to {path}'s namespace.
     */
    public function restore(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canWrite($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        foreach ($this->storage->trash() as $entry) {
            if ($entry['path'] === $path) {
                $record = $this->storage->restore($entry['pid'], $principal->username);
                $this->audit->record('page.restore', $principal->username, $request, $record->pid, $record->path, $record->rev);

                return $this->recordResponse($record, 200);
            }
        }

        return ApiResponse::error(404, 'not_found', 'Not found.');
    }

    /**
     * POST /pages/{path}/duplicate { to, keep_meta? } -> 201 { pid, path, rev }
     * a new private draft from the source's body and exam fields
     * (Service\Duplicates; keep_meta narrows or widens the carried keys,
     * patient fields never cross). Read access at the source, write at `to`.
     */
    public function duplicate(Request $request, string $path, ?User $principal): Response
    {
        if ($principal === null || !$principal->canRead($path)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $fields = $request->json();
        $to = \is_string($fields['to'] ?? null) ? trim($fields['to'], " \t:") : '';
        if ($to === '') {
            return ApiResponse::error(422, 'invalid_body', '"to" (string path) is required.');
        }
        if (!$principal->canWrite($to)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $keep = \is_array($fields['keep_meta'] ?? null)
            ? array_values(array_filter($fields['keep_meta'], \is_string(...)))
            : Duplicates::DEFAULT_KEEP;

        try {
            $source = $this->storage->read($path);
            [$frontmatter, $body] = Duplicates::document($source, $keep);
            $record = $this->storage->create($to, $frontmatter, $body, $principal->username, 'duplicated from ' . $source->pid);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        } catch (InvalidArgumentException) {
            return ApiResponse::error(422, 'invalid_path', 'The given path is not valid.');
        }
        $this->audit->record('page.create', $principal->username, $request, $record->pid, $record->path, $record->rev, extra: ['duplicated_from' => $source->pid]);

        return $this->recordResponse($record, 201);
    }

    /**
     * The frontmatter of a merged save, key by key: a top-level key the
     * sender changed (set, altered or removed) since the base and the page
     * did not is the sender's; any other key stays as the page has it (the
     * page wins a key both changed). `pid` and the system keys are never
     * the sender's to change here.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $current
     * @param array<string, mixed> $sent
     *
     * @return array<string, mixed>
     */
    private static function mergeMeta(array $base, array $current, array $sent): array
    {
        $merged = $current;
        foreach (array_unique([...array_keys($base), ...array_keys($sent)]) as $key) {
            if (\in_array($key, ['pid', 'status', 'signatures'], true)) {
                continue;
            }
            $was = $base[$key] ?? null;
            $now = $sent[$key] ?? null;
            if ($now === $was || ($current[$key] ?? null) !== $was) {
                continue;
            }
            if ($now === null) {
                unset($merged[$key]);
            } else {
                $merged[$key] = $now;
            }
        }

        return $merged;
    }

    /**
     * The assistant's prompt ids a note `assisted: a, b` names (the editor's own marking, D8), else none
     *
     * @return list<string>
     */
    private static function assisted(?string $note): array
    {
        if ($note === null || preg_match('/^assisted: ([a-z0-9][a-z0-9_-]{0,31}(?:, [a-z0-9][a-z0-9_-]{0,31})*)$/', $note, $m) !== 1) {
            return [];
        }

        return array_values(array_unique(explode(', ', $m[1])));
    }

    /**
     * The revision note a write carries: `note`, the editor's *What changed?* field, trimmed and
     * capped; null when none is sent (the revision then has no note, or Publishing's own)
     *
     * @param array<string, mixed> $fields
     */
    private static function note(array $fields): ?string
    {
        $note = \is_string($fields['note'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $fields['note'])) : '';

        return $note !== '' ? mb_substr($note, 0, self::NOTE_MAX) : null;
    }

    private function recordResponse(PageRecord $record, int $status): Response
    {
        return ApiResponse::json($this->recordPayload($record), $status);
    }

    /**
     * A report's shared values and each exam's own, in the current shape, from any stored shape (D48)
     *
     * @param array<string, mixed> $frontmatter
     *
     * @return array{modality: list<string>, device: string, study_date: string, exam_title: string, regions: list<string>, exams: list<array<string, mixed>>}
     */
    private static function reportView(array $frontmatter): array
    {
        $shared = Exams::report($frontmatter);

        return [
            'modality' => $shared['modality'],
            'device' => $shared['device'],
            'study_date' => $shared['date'],
            'exam_title' => Exams::title($frontmatter),
            'regions' => Exams::regions($frontmatter),
            'exams' => Exams::of($frontmatter),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordPayload(PageRecord $record): array
    {
        return [
            'pid' => $record->pid,
            'path' => $record->path,
            'rev' => $record->rev,
            'status' => $record->status,
            'visibility' => $record->visibility,
            'meta' => $record->frontmatter,
            'body' => $record->body,
        ];
    }
}
