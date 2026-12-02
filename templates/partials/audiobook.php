<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * The page read aloud (bin/reporion library:audiobook, 2026-12-02): one player a part, in order,
 * each from GET /library/audio/{pid}; assets/js/audiobook.js plays on to the next part.
 *
 * Variables in scope: list<array{pid: string, title: string, seconds: int, ext: string}> $audiobook; string $basePath
 */

declare(strict_types=1);

/** @var list<array{pid: string, title: string, seconds: int, ext: string}> $audiobook */
/** @var string $basePath */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
?>
<?php if (($audiobook ?? []) !== []): ?>
<section class="wk-saved wk-audiobook" data-audiobook aria-label="<?= $e(t('audiobook.title')) ?>">
<h3 class="wk-eyebrow" title="<?= $e(t('audiobook.help')) ?>"><i class="ph ph-headphones" aria-hidden="true"></i> <?= $e(t('audiobook.title')) ?></h3>
<?php foreach ($audiobook as $part): ?>
<p class="wk-saved-audio"><?php if ($part['title'] !== ''): ?><span class="wk-audiobook-title"><?= $e($part['title']) ?></span><?php endif; ?>
<audio controls preload="none" src="<?= $e($basePath . '/library/audio/' . $part['pid']) ?>"></audio>
<span class="wk-dim wk-text-xs wk-mono"><?= $e(sprintf('%d:%02d', intdiv($part['seconds'], 60), $part['seconds'] % 60)) ?></span></p>
<?php endforeach; ?>
</section>
<script src="<?= $e(\Reporion\Support\Asset::url($basePath, 'js/audiobook.js')) ?>" defer></script>
<?php endif; ?>
