<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * A library source's card on its page view (docs/library.md, phase 2): the reference in
 * Vancouver, the original to open, the reference to copy, what it cites (its reference list
 * against the library, phase 7), and for a writer the record to correct (assets/js/library.js,
 * PUT /api/v1/library/{pid}/record).
 *
 * Variables in scope: array{pid: string, key: string, rev: int, citation: string, csl: array<string, mixed>,
 * tags: list<string>, aiTasks: list<string>, path: string, cover: string, summary: string, original: ?array{ext: string, pages: int, bytes: int}, canEdit: bool, canLookup: bool,
 * cites: ?array{entries: list<array{text: string, doi: ?string, match: ?array{key: string, path: string, title: string, by: string}}>, found: int},
 * saved: list<array{prompt: string, path: string, at: string, provider: string, stale: bool, html: string}>} $librarySource;
 * string $basePath
 */

declare(strict_types=1);

/** @var array{pid: string, key: string, rev: int, citation: string, csl: array<string, mixed>, tags: list<string>, original: ?array{ext: string, pages: int, bytes: int}, canEdit: bool} $librarySource */
/** @var string $basePath */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$source = $librarySource;
$doi = \is_string($source['csl']['DOI'] ?? null) ? $source['csl']['DOI'] : '';
$pmid = \is_scalar($source['csl']['PMID'] ?? null) ? (string) $source['csl']['PMID'] : '';
?>
<section class="wk-panel wk-lib-source" data-island="library-record">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><i class="ph ph-book-open-text" aria-hidden="true"></i> <?= $e(t('library.source')) ?></h2></hgroup>
<div class="wk-actions">
<a class="btn btn-ghost btn-sm" href="<?= $e($basePath . '/library') ?>" data-lib-back title="<?= $e(t('library.back')) ?>"><i class="ph ph-arrow-left" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.back')) ?></span></a>
<?php if (isset($source['mark'])): /* the reader's own star and reading status (Auth\LibraryMarks) */ ?>
<?php $markPid = $source['pid']; $markStatus = $source['mark']['status']; $markStar = $source['mark']['star']; include __DIR__ . '/library-mark.php'; ?>
<?php endif; ?>
<?php if ($source['original'] !== null): ?>
<a class="btn btn-secondary btn-sm" href="<?= $e($basePath . '/library/file/' . $source['pid']) ?>"<?= $source['original']['ext'] === 'pdf' ? ' target="_blank" rel="noopener"' : '' ?>><i class="ph ph-file" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.open_original', [strtoupper($source['original']['ext'])])) ?></span></a>
<?php endif; ?>
<button class="btn btn-ghost btn-sm" type="button" data-lib-copy title="<?= $e(t('library.copy_ref')) ?>"><i class="ph ph-copy" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.copy_ref')) ?></span></button>
<a class="btn btn-ghost btn-sm" href="<?= $e($basePath . '/library/export?format=bibtex&key=' . rawurlencode($source['key'])) ?>" title="<?= $e(t('library.export_title', [t('library.export_bibtex')])) ?>"><i class="ph ph-download-simple" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.export_bibtex')) ?></span></a>
<a class="btn btn-ghost btn-sm" href="<?= $e($basePath . '/library/export?format=ris&key=' . rawurlencode($source['key'])) ?>" title="<?= $e(t('library.export_title', [t('library.export_ris')])) ?>"><span class="wk-btn-label"><?= $e(t('library.export_ris')) ?></span></a>
<?php if ($source['canLookup'] ?? false): ?>
<button class="btn btn-ghost btn-sm" type="button" data-lib-lookup title="<?= $e(t('library.lookup_title')) ?>"><i class="ph ph-magnifying-glass" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.lookup')) ?></span></button>
<?php endif; ?>
<?php if ($source['canFulltext'] ?? false): ?>
<button class="btn btn-ghost btn-sm" type="button" data-lib-fulltext data-url="<?= $e($basePath . '/api/v1/library/' . $source['pid'] . '/fulltext') ?>" title="<?= $e(t('library.fulltext_title')) ?>"><i class="ph ph-file-arrow-down" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.fulltext')) ?></span></button>
<?php endif; ?>
<?php if ($source['canAttach'] ?? false): ?>
<label class="btn btn-ghost btn-sm" title="<?= $e(t('library.attach_file_title')) ?>"><i class="ph ph-paperclip" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.attach_file')) ?></span><input type="file" hidden data-lib-attach data-url="<?= $e($basePath . '/api/v1/library/' . $source['pid'] . '/file') ?>" accept="<?= $e(implode(',', array_map(static fn (string $x): string => '.' . $x, array_keys(\Reporion\Service\Library\Extractor::TYPES)))) ?>"></label>
<?php endif; ?>
<?php if ($source['canEdit']): ?>
<button class="btn btn-ghost btn-sm" type="button" data-lib-edit><i class="ph ph-pencil-simple" aria-hidden="true"></i><span class="wk-btn-label"><?= $e(t('library.edit_record')) ?></span></button>
<?php endif; ?>
</div></header>
<?php if ($source['canLookup'] ?? false): ?>
<div data-lib-lookup-status aria-live="polite"></div>
<?php endif; ?>
<?php if ($source['canFulltext'] ?? false): ?>
<div data-lib-fulltext-status aria-live="polite" data-strings="<?= $e((string) json_encode([
    'working' => t('library.fulltext_working'), 'failed' => t('library.failed'),
    'attached' => t('library.fulltext_attached'), 'none' => t('library.fulltext_none'), 'not_pdf' => t('library.fulltext_not_pdf'), 'mismatch' => t('library.fulltext_mismatch'),
    'duplicate' => t('library.fulltext_duplicate'), 'refused' => t('library.fulltext_refused'), 'has_file' => t('library.fulltext_has_file'), 'no_doi' => t('library.fulltext_no_doi'),
], JSON_UNESCAPED_UNICODE)) ?>"></div>
<?php endif; ?>
<?php if ($source['canAttach'] ?? false): ?>
<div data-lib-attach-status aria-live="polite" data-strings="<?= $e((string) json_encode(['working' => t('library.attach_file_working'), 'attached' => t('library.fulltext_attached'), 'failed' => t('library.failed')], JSON_UNESCAPED_UNICODE)) ?>"></div>
<?php endif; ?>
<?php if (($source['notice'] ?? null) !== null): ?>
<?php
$noticeKind = ['retracted' => 'error', 'concern' => 'warn', 'corrected' => 'info'][$source['notice']['status']];
$noticeText = t('library.notice.banner_' . $source['notice']['status']);
$noticeItems = array_map(static fn (array $i): string => t('library.notice.type_' . $i['type']) . (isset($i['date']) ? ' · ' . $i['date'] : '') . (isset($i['doi']) ? ' · doi:' . $i['doi'] : ''), $source['notice']['items']);
$noticeClass = 'wk-lib-flag';
include __DIR__ . '/notice.php';
?>
<?php endif; ?>
<div class="wk-lib-head">
<?php if (($source['cover'] ?? '') !== ''): /* the PDF's first page: a paper is told from another at a glance; it opens the PDF */ ?>
<a class="wk-lib-cover wk-lib-cover-lg" href="<?= $e($basePath . '/library/file/' . $source['pid']) ?>" target="_blank" rel="noopener" title="<?= $e(t('library.open_original', ['PDF'])) ?>"><img src="<?= $e($basePath . '/library/thumb/' . $source['pid'] . '?v=' . $source['cover']) ?>" alt="<?= $e(t('library.cover')) ?>" width="150" height="212" decoding="async"></a>
<?php endif; ?>
<div class="wk-lib-head-text">
<p class="wk-lib-ref" data-lib-ref><?= $e($source['citation']) ?></p>
<?php if (($source['summary'] ?? '') !== ''): ?>
<p class="wk-lib-lead"><?= $e($source['summary']) ?></p>
<?php endif; ?>
<?php if ($doi !== '' || $pmid !== '' || $source['original'] !== null): ?>
<p class="wk-dim wk-text-xs wk-mono wk-lib-ids">
<?php if ($doi !== ''): ?><a href="https://doi.org/<?= $e($doi) ?>" rel="noopener noreferrer" target="_blank">doi:<?= $e($doi) ?></a><?php endif; ?>
<?php if ($pmid !== ''): ?> <a href="https://pubmed.ncbi.nlm.nih.gov/<?= $e($pmid) ?>/" rel="noopener noreferrer" target="_blank">PMID <?= $e($pmid) ?></a><?php endif; ?>
<?php if ($source['original'] !== null): ?> <?= $e($source['original']['ext'] === 'pdf' && $source['original']['pages'] > 0
    ? t('library.original_info_pages', [strtoupper($source['original']['ext']), (string) $source['original']['pages'], (string) max(1, (int) round($source['original']['bytes'] / 1024))])
    : t('library.original_info', [strtoupper($source['original']['ext']), (string) max(1, (int) round($source['original']['bytes'] / 1024))])) ?><?php endif; ?>
</p>
<?php endif; ?>
<?php if (($source['abstract'] ?? null) !== null): ?>
<details class="wk-disclosure wk-lib-abstract" data-lib-abstract open>
<summary><span><i class="ph ph-article" aria-hidden="true"></i> <?= $e(t('library.abstract.title')) ?></span> <span class="wk-dim wk-text-xs">· <?= $e(t('library.abstract.from_' . ($source['abstract']['from'] === 'record' ? 'record' : 'text'))) ?></span></summary>
<div class="wk-lib-abstract-text wk-text-sm">
<?php foreach (preg_split('/\n\s*\n/', $source['abstract']['text']) ?: [] as $paragraph): ?>
<p><?= nl2br($e(trim($paragraph))) ?></p>
<?php endforeach; ?>
</div>
<p class="wk-dim wk-text-xs"><a href="<?= $e($basePath . '/' . $source['abstract']['path']) ?>"><?= $e(t('library.abstract.open')) ?></a> · <?= $e(t('library.abstract.note')) ?></p>
</details>
<?php endif; ?>
</div>
</div>
<?php
$savedAnalyses = $source['saved'] ?? [];
$savedLabels = [];
foreach (\Reporion\Service\Library\SourceAnalysis::TASKS as $savedTask => $savedPrompt) {
    $savedLabels[$savedPrompt] = t('library.ai.' . $savedTask);
}
$savedLabels[\Reporion\Service\Library\Audiobook::PROMPT] = t('library.ai.audiobook');
$savedCanSpeak = $source['canSpeak'] ?? false;
$savedSpeakPath = $source['path'];
include __DIR__ . '/saved-analyses.php';
?>
<details class="wk-disclosure wk-lib-related" data-island="library-tools" data-tool="related">
<summary><span><i class="ph ph-graph" aria-hidden="true"></i> <?= $e(t('library.related.title')) ?></span></summary>
<ul class="wk-lib-related-list wk-text-sm" data-related-list aria-live="polite"></ul>
<script type="application/json"><?= json_encode([
    'url' => $basePath . '/api/v1/library/' . $source['pid'] . '/related',
    'strings' => ['none' => t('library.related.none'), 'failed' => t('library.failed'), 'loading' => t('library.related.loading'), 'cited' => t('library.related.cited'), 'meaning' => t('library.related.meaning'), 'tags' => t('library.related.tags')],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
</details>
<?php if (($source['cites'] ?? null) !== null): ?>
<details class="wk-disclosure">
<summary><span><i class="ph ph-list-numbers" aria-hidden="true"></i> <?= $e(t('library.cites', [(string) \count($source['cites']['entries']), (string) $source['cites']['found']])) ?></span></summary>
<ol class="wk-lib-cites-list wk-text-sm">
<?php foreach ($source['cites']['entries'] as $entry): ?>
<li>
<?php if ($entry['match'] !== null): ?><a href="<?= $e($basePath . '/' . $entry['match']['path']) ?>" title="<?= $e(t('library.cites_by_' . $entry['match']['by'])) ?>"><i class="ph ph-book-open-text" aria-hidden="true"></i> <?= $e($entry['match']['title']) ?></a> <code class="wk-dim">[@<?= $e($entry['match']['key']) ?>]</code><br><?php endif; ?>
<span class="wk-dim"><?= $e($entry['text']) ?></span>
<?php if ($entry['match'] === null && $entry['doi'] !== null): ?> <a href="https://doi.org/<?= $e($entry['doi']) ?>" rel="noopener noreferrer" target="_blank" class="wk-mono">doi</a><?php endif; ?>
</li>
<?php endforeach; ?>
</ol>
</details>
<?php endif; ?>
<?php if ($source['canEdit']): ?>
<div class="wk-lib-edit" data-lib-edit-host hidden></div>
<template data-lib-form-template><?php $libraryFormMode = 'edit'; include __DIR__ . '/library-record-form.php'; ?></template>
<script type="application/json"><?= json_encode([
    'basePath' => $basePath,
    'pid' => $source['pid'],
    'rev' => $source['rev'],
    'csl' => $source['csl'],
    'tags' => $source['tags'],
    'strings' => [
        'saving' => t('library.saving'), 'failed' => t('library.failed'), 'copied' => t('library.copied'),
        'title_needed' => t('library.title_needed'), 'conflict' => t('library.err_conflict'), 'duplicate' => t('library.duplicate'),
        'lookup_confirm' => t('library.relookup_confirm'), 'lookup_working' => t('library.relookup_working'),
        'lookup_updated' => t('library.relookup_updated'), 'lookup_unchanged' => t('library.relookup_unchanged'), 'lookup_no_id' => t('library.relookup_no_id'),
        'lookup_none' => t('library.relookup_none'), 'lookup_failed' => t('library.relookup_failed'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php else: ?>
<script type="application/json"><?= json_encode(['strings' => ['copied' => t('library.copied')]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
<?php if ($source['canEdit'] && ($source['aiTasks'] ?? []) !== []): ?>
<div class="wk-lib-ai" data-island="library-ai">
<h3 class="wk-eyebrow"><i class="ph ph-sparkle" aria-hidden="true"></i> <?= $e(t('library.ai.title')) ?></h3>
<div class="wk-lib-ai-tasks">
<?php foreach ($source['aiTasks'] as $task): ?>
<button class="btn btn-secondary btn-sm" type="button" data-lib-ai-task="<?= $e($task) ?>"><?= $e(t('library.ai.' . $task)) ?></button>
<?php endforeach; ?>
</div>
<div class="wk-lib-ai-out" data-lib-ai-out aria-live="polite" hidden></div>
<script type="application/json"><?= json_encode([
    'basePath' => $basePath,
    'pid' => $source['pid'],
    'path' => $source['path'],
    'rev' => $source['rev'],
    'strings' => [
        'working' => t('library.ai.working'), 'progress' => t('library.ai.progress'), 'failed' => t('library.ai.failed'), 'note' => t('library.ai.note'), 'from_abstract' => t('library.ai.from_abstract'),
        'copy' => t('library.ai.copy'), 'copied' => t('library.ai.copied'), 'use_summary' => t('library.ai.use_summary'), 'saved' => t('library.saved.as'),
        'speaking' => t('studio.speaking'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
</div>
<script src="<?= $e(\Reporion\Support\Asset::url($basePath, 'js/render-client.js')) ?>" defer></script>
<?php endif; ?>
</section>
<script src="<?= $e(\Reporion\Support\Asset::url($basePath, 'js/library.js')) ?>" defer></script>
<script src="<?= $e(\Reporion\Support\Asset::url($basePath, 'js/library-tools.js')) ?>" defer></script>
