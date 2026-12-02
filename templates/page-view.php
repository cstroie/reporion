<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * GET /{path} for a signed-in reader: content only; Http\View::page()
 * wraps it in templates/layout.php, whose page header (templates/
 * page-header.php) carries crumbs, title, badges, the page tabs and the
 * page actions. Structure/classes from design/mockup/WikiPage.dc.html
 * (.wk-meta / .wk-prose / .wk-doc-foot). Anonymous readers get
 * templates/layout-public.php instead (invariant 9).
 *
 * The stub home page (no site:home yet) has no page header: there is no
 * page to act on, so its title is printed here instead.
 *
 * Variables in scope (Http\PageTemplateRenderer::render()):
 * string $title, $path, $contentHtml, $basePath; int $rev;
 * array $toc, $warnings, $frontmatter, $backlinks, ?array $latestRev
 */

declare(strict_types=1);

use Reporion\Support\MetaText;

/** @var string $title */
/** @var string $path */
/** @var int $rev */
/** @var string $contentHtml */
/** @var list<array{level: int, text: string, slug: string}> $toc */
/** @var list<array{path: string, title: string, exams: list<string>, html: string}> $references */
/** @var list<string> $warnings */
/** @var string $basePath */
?>
<article class="wk-doc" data-path="<?= htmlspecialchars($path, ENT_QUOTES) ?>" data-rev="<?= $rev ?>">
<?php if (!isset($headerPath)): ?>
<h1 class="wk-doc-title"><?= htmlspecialchars($title, ENT_QUOTES) ?></h1>
<?php endif; ?>
<?php if (isset($currentRev) && $currentRev !== $rev): ?>
<div class="wk-notice wk-notice-info" role="status"><i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i><div><?= htmlspecialchars(t('rev.viewing', [$rev, $currentRev]), ENT_QUOTES) ?> <a href="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>/<?= htmlspecialchars($path, ENT_QUOTES) ?>"><?= htmlspecialchars(t('rev.view_current'), ENT_QUOTES) ?></a></div></div>
<?php endif; ?>
<?php if (isset($signature)): ?>
<div class="wk-notice wk-sigcheck wk-notice-<?= $signature['matches'] ? 'ok' : 'warn' ?>" role="status"><i class="ph <?= $signature['matches'] ? 'ph-signature' : 'ph-warning' ?>" aria-hidden="true"></i><div><?= htmlspecialchars(t('rev.signed_by', [$rev, $signature['by'], \Reporion\Support\MetaText::when($signature['ts'])]), ENT_QUOTES) ?><?= $signature['parafa'] !== null ? ' · ' . htmlspecialchars(t('rev.parafa', [$signature['parafa']]), ENT_QUOTES) : '' ?><?= ($signature['carried_from'] ?? null) !== null ? '<br>' . htmlspecialchars(t('rev.carried', [$signature['carried_from'], implode(', ', $signature['keys'] ?? [])]), ENT_QUOTES) : '' ?><br><span class="wk-mono wk-dim"><?= htmlspecialchars($signature['alg'], ENT_QUOTES) ?> <?= htmlspecialchars($signature['digest'], ENT_QUOTES) ?></span><br><?= htmlspecialchars(t($signature['matches'] ? 'rev.digest_matches' : ($signature['unreadable'] ? 'rev.digest_unreadable' : 'rev.digest_differs')), ENT_QUOTES) ?></div></div>
<?php endif; ?>

<?php /* What is wrong with the page (rendering, exams that block signing): a notice above it, never in the report's text */ ?>
<?php foreach ($warnings as $warning): ?>
<?php $noticeKind = 'warn'; $noticeText = $warning; include __DIR__ . '/partials/notice.php'; ?>
<?php endforeach; ?>

<?php if (isset($frontmatter)): ?>
<?php $bodyFormat = \Reporion\Support\BodyFormat::isText($frontmatter) ? 'page.format_text' : 'page.format_markdown'; /* D40: what the body is written in */ ?>
<?php
/* A report's modality, device and day are shared by its exams, wherever the file keeps them; a single-exam report's exam fields are shown with the rest */
if (\Reporion\Support\ReportPath::isReport($path) || isset($frontmatter['exams'])) {
    $sharedMeta = \Reporion\Support\Exams::report($frontmatter);
    $frontmatter = \Reporion\Support\Exams::flat($frontmatter);
    // An older save of several exams kept the first exam's template, regions, number and title at the top: they are no report's (D48)
    if (\Reporion\Support\Exams::isMulti($frontmatter)) {
        unset($frontmatter['template'], $frontmatter['region'], $frontmatter['accession'], $frontmatter['exam_title'], $frontmatter['protocol']);
    }
    foreach (['modality' => $sharedMeta['modality'], 'device' => $sharedMeta['device'], 'study_date' => $sharedMeta['moment']] as $sharedKey => $sharedValue) {
        unset($frontmatter[$sharedKey]);
        if ($sharedValue !== '' && $sharedValue !== []) {
            $frontmatter[$sharedKey] = $sharedValue;
        }
    }
}
?>
<?php /* Open on reports, closed on every other page, where it carries little (TODO idea 6) */ ?>
<details class="wk-meta"<?= \Reporion\Support\ReportPath::isReport($path) ? ' open' : '' ?>>
<summary class="wk-meta-h"><span class="wk-eyebrow"><?= htmlspecialchars(t('meta.title'), ENT_QUOTES) ?></span><span class="wk-mono wk-dim"><?= htmlspecialchars(t($bodyFormat), ENT_QUOTES) ?></span></summary>
<dl class="wk-kv">
<?php if (isset($frontmatter['patient'])): ?>
<dt><?= htmlspecialchars(t('meta.patient'), ENT_QUOTES) ?></dt><dd class="wk-mono"><?= htmlspecialchars(MetaText::text($frontmatter['patient']['name'] ?? null), ENT_QUOTES) ?> · <?= htmlspecialchars(MetaText::text($frontmatter['patient']['born'] ?? null), ENT_QUOTES) ?> · <?= htmlspecialchars(MetaText::text($frontmatter['patient']['sex'] ?? null), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['accession'])): ?>
<dt><?= htmlspecialchars(t('meta.accession'), ENT_QUOTES) ?></dt><dd class="wk-mono"><?= htmlspecialchars(MetaText::text($frontmatter['accession']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php $exams = \Reporion\Support\Exams::declared($frontmatter); $examsOwn = $exams !== [] ? \Reporion\Support\Exams::of($frontmatter) : []; ?>
<?php if ($exams !== []): ?>
<?php /* A multi-exam report (phase 12): each exam, its number, a jump to it and: for a writer: straight into its tab */ ?>
<dt><?= htmlspecialchars(t('meta.exams'), ENT_QUOTES) ?></dt><dd class="wk-exams"><?php foreach ($exams as $i => $exam): ?><span class="wk-exam"><a href="#exam-<?= $i + 1 ?>"><?= $i + 1 ?>. <?= htmlspecialchars($exam['title'] !== '' ? $exam['title'] : t('meta.exam_untitled'), ENT_QUOTES) ?></a><?php $examDetails = array_filter([MetaText::text($examsOwn[$i]['time'] ?? null), implode(', ', $exam['region']), \Reporion\Support\ReportPath::leaf(MetaText::text($examsOwn[$i]['template'] ?? null)), $exam['accession']], static fn (string $d): bool => $d !== ''); ?><?php if ($examDetails !== []): ?> <span class="wk-exam-d wk-mono wk-dim"><?= htmlspecialchars(implode(' · ', $examDetails), ENT_QUOTES) ?></span><?php endif; ?><?php if (($canWrite ?? false) && !isset($currentRev)): ?> <a class="wk-exam-edit" href="<?= htmlspecialchars($basePath . '/' . $path, ENT_QUOTES) ?>/edit?exam=<?= $i + 1 ?>" title="<?= htmlspecialchars(t('meta.exam_edit'), ENT_QUOTES) ?>" aria-label="<?= htmlspecialchars(t('meta.exam_edit'), ENT_QUOTES) ?>"><i class="ph ph-pencil-simple" aria-hidden="true"></i></a><?php endif; ?></span><?php endforeach; ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['study_date'])): ?>
<dt><?= htmlspecialchars(t('meta.study_date'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::dateTime($frontmatter['study_date'], \Reporion\Support\MetaText::DATE, ' H:i'), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['modality'])): ?>
<dt><?= htmlspecialchars(t('meta.modality'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['modality']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['region'])): ?>
<dt><?= htmlspecialchars(t('meta.region'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['region']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['device'])): ?>
<dt><?= htmlspecialchars(t('meta.device'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['device']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['site'])): ?>
<dt><?= htmlspecialchars(t('meta.site'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['site']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['referrer'])): ?>
<dt><?= htmlspecialchars(t('meta.referrer'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['referrer']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['radiologist'])): ?>
<dt><?= htmlspecialchars(t('meta.radiologist'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['radiologist']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['indication'])): ?>
<dt><?= htmlspecialchars(t('meta.indication'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['indication']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['protocol'])): ?>
<dt><?= htmlspecialchars(t('meta.protocol'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['protocol']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['template'])): ?>
<dt><?= htmlspecialchars(t('meta.template'), ENT_QUOTES) ?></dt><dd><?= htmlspecialchars(MetaText::text($frontmatter['template']), ENT_QUOTES) ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['summary']) || ($aiSummary ?? false)): ?>
<?php /* Summarize (the reserved `summary` prompt): asks the assistant, then the writer saves or drops it: assets/js/ai-summary.js */ ?>
<dt><?= htmlspecialchars(t('meta.summary'), ENT_QUOTES) ?></dt><dd class="wk-dim"><?= htmlspecialchars(MetaText::text($frontmatter['summary'] ?? null), ENT_QUOTES) ?><?php if ($aiSummary ?? false): ?> <button type="button" class="btn btn-secondary btn-sm wk-ai-summarize" data-ai-summary><i class="ph ph-sparkle" aria-hidden="true"></i><?= htmlspecialchars(t('ai.summary.button'), ENT_QUOTES) ?></button><?php endif; ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['tags']) || ($aiTags ?? false)): ?>
<?php /* Suggest tags (the reserved `tags` prompt): asks the assistant, then the writer saves or drops them: assets/js/ai-tags.js */ ?>
<dt><?= htmlspecialchars(t('meta.tags'), ENT_QUOTES) ?></dt><dd><?php foreach ((array) ($frontmatter['tags'] ?? []) as $tag): ?><span class="wk-chip"><?= htmlspecialchars(MetaText::text($tag), ENT_QUOTES) ?></span><?php endforeach; ?><?php if ($aiTags ?? false): ?> <button type="button" class="btn btn-secondary btn-sm wk-ai-summarize" data-ai-tags><i class="ph ph-sparkle" aria-hidden="true"></i><?= htmlspecialchars(t('ai.tags.button'), ENT_QUOTES) ?></button><?php endif; ?></dd>
<?php endif; ?>
<?php if (isset($frontmatter['priors'])): ?>
<?php /* Each prior is a page path: a link to it (a reader who may not see it gets the same 404 as anywhere); anything that is not a path stays text */ ?>
<dt><?= htmlspecialchars(t('meta.priors'), ENT_QUOTES) ?></dt><dd class="wk-mono"><?php foreach (array_values(array_filter(array_map(MetaText::text(...), (array) $frontmatter['priors']), static fn (string $p): bool => $p !== '')) as $i => $prior): ?><?= $i > 0 ? ', ' : '' ?><?php $prior = trim($prior, ': '); ?><?php if (preg_match('/^[a-z0-9][a-z0-9_.-]*(:[a-z0-9][a-z0-9_.-]*)*$/', $prior) === 1): ?><a href="<?= htmlspecialchars($basePath . '/' . $prior, ENT_QUOTES) ?>"><?= htmlspecialchars($prior, ENT_QUOTES) ?></a><?php else: ?><?= htmlspecialchars($prior, ENT_QUOTES) ?><?php endif; ?><?php endforeach; ?></dd>
<?php endif; ?>
</dl>
</details>
<?php endif; ?>

<?php if (($librarySource ?? null) !== null): ?>
<?php /* A source's page in three tabs (2026-11-15): Overview (the card, Ask this paper), Text (the reader), Notes (comments and highlights). assets/js/library.js shows one; without JavaScript all three follow each other as before */ ?>
<nav class="wk-tabs wk-lib-tabs" data-lib-tabs hidden aria-label="<?= htmlspecialchars(t('library.tabs.label'), ENT_QUOTES) ?>">
<button type="button" class="wk-tab" data-lib-tab="overview" data-on="1"><i class="ph ph-book-open-text" aria-hidden="true"></i> <?= htmlspecialchars(t('library.tabs.overview'), ENT_QUOTES) ?></button>
<?php if (trim($contentHtml) !== ''): ?>
<button type="button" class="wk-tab" data-lib-tab="text"><i class="ph ph-text-align-left" aria-hidden="true"></i> <?= htmlspecialchars(t('library.tabs.text'), ENT_QUOTES) ?></button>
<?php endif; ?>
<?php if ($comments ?? false): ?>
<button type="button" class="wk-tab" data-lib-tab="notes"><i class="ph ph-highlighter" aria-hidden="true"></i> <?= htmlspecialchars(t('library.tabs.notes'), ENT_QUOTES) ?> <span class="wk-count" data-lib-notes-count hidden></span></button>
<?php endif; ?>
</nav>
<?php include __DIR__ . '/partials/library-source.php'; ?>
<?php if ($librarySource['ask'] ?? false): ?>
<?php include __DIR__ . '/partials/library-ask-source.php'; ?>
<?php endif; ?>
<?php endif; ?>
<?php if (($notebookAsk ?? null) !== null || ($notebookStudio ?? null) !== null): /* Ask and Studio: tool panels, placed like the Metadata panel (docs/design-rules.md) */ ?>
<?php if (($notebookAsk ?? null) !== null): ?>
<?php include __DIR__ . '/partials/notebook-ask.php'; ?>
<?php endif; ?>
<?php if (($notebookStudio ?? null) !== null): ?>
<?php include __DIR__ . '/partials/notebook-studio.php'; ?>
<?php endif; ?>
<?php endif; ?>

<div class="wk-docbody">
<div class="wk-docgrid<?= \count($toc) >= 2 ? ' wk-has-toc' : '' ?>">
<?php include __DIR__ . '/partials/toc.php'; ?>
<div class="wk-docmain">
<?php if (($librarySource ?? null) !== null && trim($contentHtml) !== ''): /* a library source's text is read with the reader's bar (find, pages, outline) */ ?>
<?php include __DIR__ . '/partials/library-reader.php'; ?>
<?php endif; ?>

<?php /* assets/js/copy-code.js puts a Copy button on each ## heading (that section); the whole text is the tab row's Copy */ ?>
<div class="wk-prosebox" data-copy-section="<?= htmlspecialchars(t('page.copy_section'), ENT_QUOTES) ?>">
<div class="wk-prose">
<?= $contentHtml ?>
</div>
</div>
<?php include __DIR__ . '/partials/audiobook.php'; ?>
<?php include __DIR__ . '/partials/children.php'; ?>
</div>
</div>
</div>
<?php if (str_contains($contentHtml, 'wk-ref-src') || ($notebookAsk ?? null) !== null || ($notebookStudio ?? null) !== null): /* a citation hovered shows its source's card (GET /api/v1/library/card) */ ?>
<script src="<?= htmlspecialchars(\Reporion\Support\Asset::url($basePath, 'js/library-card.js'), ENT_QUOTES) ?>" data-url="<?= htmlspecialchars($basePath . '/api/v1/library/card', ENT_QUOTES) ?>" data-open="<?= htmlspecialchars(t('library.card.open'), ENT_QUOTES) ?>" data-file="<?= htmlspecialchars(t('library.original'), ENT_QUOTES) ?>" defer></script>
<?php endif; ?>
<footer class="wk-doc-foot">
<?php /* Backlinks (2026-10-19): what links here, the latest first, each with its date and how it
 * links (in its text, or listing this report among its priors); past BACKLINKS_SHOWN the rest folds */ ?>
<?php $backlinksShown = 10; $backlinkRow = static function (array $link) use ($basePath): string {
    $when = $link['study_date'] ?? null;
    $when = $when !== null ? \Reporion\Support\MetaText::date($when, 'Y-m-d') : substr((string) $link['updated'], 0, 10);
    $kinds = implode(' · ', array_map(static fn (string $k): string => t('page.backlinks.kind.' . $k), $link['kinds'] ?? []));

    return '<li><a href="' . htmlspecialchars($basePath, ENT_QUOTES) . '/' . htmlspecialchars($link['path'], ENT_QUOTES) . '">' . htmlspecialchars($link['title'] !== '' ? $link['title'] : $link['path'], ENT_QUOTES) . '</a>'
        . '<span class="wk-mono wk-dim">' . htmlspecialchars(trim($when . ($kinds !== '' ? ' · ' . $kinds : ''), ' ·'), ENT_QUOTES) . '</span></li>';
}; ?>
<section class="wk-backlinks" id="backlinks"><h2 class="wk-eyebrow"><?= htmlspecialchars(t('page.backlinks'), ENT_QUOTES) ?><?php if ($backlinks !== []): ?> <span class="wk-dim">(<?= \count($backlinks) ?>)</span><?php endif; ?></h2>
<?php if ($backlinks !== []): ?>
<ul class="wk-backlink-list">
<?php foreach (\array_slice($backlinks, 0, $backlinksShown) as $link): ?>
<?= $backlinkRow($link) ?>
<?php endforeach; ?>
</ul>
<?php if (\count($backlinks) > $backlinksShown): ?>
<details class="wk-backlink-more"><summary class="wk-mono wk-dim"><?= htmlspecialchars(t('page.backlinks.more', [\count($backlinks) - $backlinksShown]), ENT_QUOTES) ?></summary>
<ul class="wk-backlink-list">
<?php foreach (\array_slice($backlinks, $backlinksShown) as $link): ?>
<?= $backlinkRow($link) ?>
<?php endforeach; ?>
</ul>
</details>
<?php endif; ?>
<?php else: ?>
<p class="wk-mono wk-dim"><?= htmlspecialchars(t('page.no_backlinks'), ENT_QUOTES) ?></p>
<?php endif; ?>
</section>
<?php if (isset($latestRev)): ?>
<?php /* The author by their display name, as the page header names them */ ?>
<section><h2 class="wk-eyebrow"><?= htmlspecialchars(t('page.revision'), ENT_QUOTES) ?></h2><p class="wk-mono wk-dim">rev <?= $rev ?> · <time datetime="<?= htmlspecialchars((string) $latestRev['ts'], ENT_QUOTES) ?>"><?= htmlspecialchars(\Reporion\Support\MetaText::when($latestRev['ts']), ENT_QUOTES) ?></time> · <?= htmlspecialchars(display_name((string) $latestRev['by']), ENT_QUOTES) ?><?= $latestRev['note'] !== null ? ' · "'.htmlspecialchars($latestRev['note'], ENT_QUOTES).'"' : '' ?></p></section>
<?php endif; ?>
<?php if ($similar ?? false): ?>
<?php /* Similar reports (phase 34e): other patients' reports nearest by their conclusions: loaded by assets/js/similar.js */ ?>
<section class="wk-similar" data-island="similar"><h2 class="wk-eyebrow"><?= htmlspecialchars(t('similar.title'), ENT_QUOTES) ?></h2>
<?php if (($similarExcluded ?? null) !== null): ?>
<p class="wk-mono wk-dim"><?= htmlspecialchars(t('similar.excluded.' . $similarExcluded), ENT_QUOTES) ?></p>
</section>
<?php else: ?>
<?php if ($similarStale ?? false): ?><p class="wk-mono wk-dim"><?= htmlspecialchars(t('similar.stale'), ENT_QUOTES) ?></p><?php endif; ?>
<ol class="wk-similar-list" data-similar-list><li class="wk-mono wk-dim"><?= htmlspecialchars(t('similar.loading'), ENT_QUOTES) ?></li></ol>
<script type="application/json" id="similar-config"><?= json_encode([
    'basePath' => $basePath,
    'path' => $path,
    'strings' => ['none' => t('similar.none'), 'failed' => t('similar.failed'), 'untitled' => t('meta.exam_untitled'),
        'status' => ['draft' => t('similar.status.draft'), 'signed' => t('similar.status.signed'), 'archived' => t('similar.status.archived')]],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
</section>
<script src="<?= htmlspecialchars(\Reporion\Support\Asset::url($basePath, 'js/similar.js'), ENT_QUOTES) ?>" defer></script>
<?php endif; ?>
<?php endif; ?>
<?php if ($comments ?? false): ?>
<?php /* Comments (D52, 2026-10-19): beside the page, never in it: not a revision, never signed or
 * exported. Select text in the report and Comment to quote it. assets/js/comments.js */ ?>
<?php include __DIR__ . '/partials/comments.php'; ?>
<script src="<?= htmlspecialchars(\Reporion\Support\Asset::url($basePath, 'js/comments.js'), ENT_QUOTES) ?>" defer></script>
<?php endif; ?>
</footer>
</article>
<?php $references ??= [];
include __DIR__ . '/partials/reference-panel.php'; ?>
<?php if ($aiSummary ?? false): ?>
<dialog class="wk-modal wk-modal-wide" id="ai-summary-modal" aria-labelledby="ai-summary-modal-title">
<header><h2 class="wk-eyebrow" id="ai-summary-modal-title"><?= htmlspecialchars(t('ai.summary.title'), ENT_QUOTES) ?></h2><span class="wk-mono wk-dim wk-text-xs" data-ai-summary-meta></span><button type="button" class="wk-tbtn" data-modal-close title="<?= htmlspecialchars(t('drawer.close'), ENT_QUOTES) ?>" aria-label="<?= htmlspecialchars(t('drawer.close'), ENT_QUOTES) ?>"><i class="ph ph-x"></i></button></header>
<div class="wk-modal-main" tabindex="-1" autofocus>
<p class="wk-ai-text" data-ai-summary-error hidden></p>
<label class="wk-ai-summary-field" data-ai-summary-field hidden><input class="input" type="text" maxlength="160" data-ai-summary-input></label>
</div>
<footer><button type="button" class="btn btn-secondary" data-ai-summary-close><i class="ph ph-x" aria-hidden="true"></i><?= htmlspecialchars(t('editor.ai.close'), ENT_QUOTES) ?></button><button type="button" class="btn btn-secondary" data-ai-summary-again hidden><i class="ph ph-arrow-clockwise" aria-hidden="true"></i><?= htmlspecialchars(t('ai.again'), ENT_QUOTES) ?></button><button type="button" class="btn btn-primary" data-ai-summary-apply hidden><i class="ph ph-check" aria-hidden="true"></i><?= htmlspecialchars(t('ai.summary.apply'), ENT_QUOTES) ?></button></footer>
</dialog>
<script type="application/json" id="ai-summary-config"><?= json_encode([
    'basePath' => $basePath,
    'path' => $path,
    'rev' => $rev,
    'strings' => [
        'failed' => t('editor.ai.failed'),
        'timeout' => t('editor.ai.timeout'),
        'empty' => t('ai.summary.empty'),
        'saveFailed' => t('ai.summary.save_failed'),
        'conflict' => t('ai.summary.conflict'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= htmlspecialchars(\Reporion\Support\Asset::url($basePath, 'js/ai-summary.js'), ENT_QUOTES) ?>" defer></script>
<?php endif; ?>
<?php if ($aiTags ?? false): ?>
<dialog class="wk-modal wk-modal-wide" id="ai-tags-modal" aria-labelledby="ai-tags-modal-title">
<header><h2 class="wk-eyebrow" id="ai-tags-modal-title"><?= htmlspecialchars(t('ai.tags.title'), ENT_QUOTES) ?></h2><span class="wk-mono wk-dim wk-text-xs" data-ai-tags-meta></span><button type="button" class="wk-tbtn" data-modal-close title="<?= htmlspecialchars(t('drawer.close'), ENT_QUOTES) ?>" aria-label="<?= htmlspecialchars(t('drawer.close'), ENT_QUOTES) ?>"><i class="ph ph-x"></i></button></header>
<div class="wk-modal-main" tabindex="-1" autofocus>
<p class="wk-ai-text" data-ai-tags-error hidden></p>
<label class="wk-ai-summary-field" data-ai-tags-field hidden><input class="input" type="text" maxlength="240" data-ai-tags-input><small><?= htmlspecialchars(t('ai.tags.help'), ENT_QUOTES) ?></small></label>
</div>
<footer><button type="button" class="btn btn-secondary" data-ai-tags-close><i class="ph ph-x" aria-hidden="true"></i><?= htmlspecialchars(t('editor.ai.close'), ENT_QUOTES) ?></button><button type="button" class="btn btn-secondary" data-ai-tags-again hidden><i class="ph ph-arrow-clockwise" aria-hidden="true"></i><?= htmlspecialchars(t('ai.again'), ENT_QUOTES) ?></button><button type="button" class="btn btn-primary" data-ai-tags-apply hidden><i class="ph ph-check" aria-hidden="true"></i><?= htmlspecialchars(t('ai.tags.apply'), ENT_QUOTES) ?></button></footer>
</dialog>
<script type="application/json" id="ai-tags-config"><?= json_encode([
    'basePath' => $basePath,
    'path' => $path,
    'rev' => $rev,
    'tags' => array_values(array_filter(array_map(static fn (mixed $t): string => MetaText::text($t), (array) ($frontmatter['tags'] ?? [])), static fn (string $t): bool => $t !== '')),
    'strings' => [
        'failed' => t('editor.ai.failed'),
        'timeout' => t('editor.ai.timeout'),
        'empty' => t('ai.tags.empty'),
        'saveFailed' => t('ai.tags.save_failed'),
        'conflict' => t('ai.tags.conflict'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= htmlspecialchars(\Reporion\Support\Asset::url($basePath, 'js/ai-tags.js'), ENT_QUOTES) ?>" defer></script>
<?php endif; ?>
