<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * The one control that changes a page's visibility: the editor's Metadata
 * view and GET /{path}/visibility both include it. Three option cards
 * (Support\Visibility: icon, label, sentence); the saved level is marked
 * "now". Choosing Public on a page that is not public opens, in place, what
 * D16 asks for: what everyone will be able to read and the acknowledgement
 * (`acknowledge=1`), which the server requires (Service\Publishing): the
 * CSS shows it, nothing is hidden from a form without it. On a private
 * patient page (Publishing::exposes()) Unlisted opens it too, worded for
 * "anyone with the address" (amended 2026-12-17).
 *
 * Variables in scope: string $visName (the radio's name); string $visNow
 * (saved); string $visChosen; array $visPreview (Publishing::previewOf());
 * bool $visAckMissing (a post that chose Public without the acknowledgement)
 */

declare(strict_types=1);

use Reporion\Support\Visibility;

/** @var string $visName */
/** @var string $visNow */
/** @var string $visChosen */
/** @var array{path: string, title: string, pathLooksPersonal: bool, hiddenPatientFields: list<string>, attachedMedia: int, patientPage: bool} $visPreview */
/** @var bool $visAckMissing */

$ve = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$visNow = Visibility::normal($visNow);
$visChosen = Visibility::normal($visChosen);
// Unlisted asks for the acknowledgement too: a private patient page (D16 amended 2026-12-17)
$visAckUnlisted = $visNow === 'private' && ($visPreview['patientPage'] ?? false);
?>
<fieldset class="wk-vispick"<?= $visAckUnlisted ? ' data-ack-unlisted' : '' ?>>
<legend class="wk-vh"><?= $ve(t('details.visibility')) ?></legend>
<div class="wk-vispick-opts">
<?php foreach (Visibility::LEVELS as $level): ?>
<label class="wk-vispick-opt wk-vispick-opt-<?= $level ?>">
<input type="radio" name="<?= $ve($visName) ?>" value="<?= $level ?>"<?= $level === $visChosen ? ' checked' : '' ?>>
<i class="ph <?= Visibility::icon($level) ?>" aria-hidden="true"></i>
<span class="wk-vispick-t"><b><?= $ve(Visibility::label($level)) ?><?php if ($level === $visNow): ?> <small class="wk-vispick-now"><?= $ve(t('vis.now')) ?></small><?php endif; ?></b><small><?= $ve(Visibility::explain($level)) ?></small></span>
</label>
<?php endforeach; ?>
</div>
<?php if ($visNow !== 'public'): ?>
<div class="wk-vispick-public">
<?php if ($visAckMissing): ?><?php $noticeKind = 'error'; $noticeText = t($visChosen === 'unlisted' ? 'vis.err_ack_unlisted' : 'vis.err_ack'); include __DIR__ . '/notice.php'; ?><?php endif; ?>
<p class="wk-vispick-for-public"><?= $ve(t('vis.confirm_intro')) ?></p>
<?php if ($visAckUnlisted): ?><p class="wk-vispick-for-unlisted"><?= $ve(t('vis.confirm_intro_unlisted')) ?></p><?php endif; ?>
<dl class="wk-kv">
<dt><?= $ve(t('vis.shown_path')) ?></dt><dd class="wk-mono"><?= $ve($visPreview['path']) ?></dd>
<dt><?= $ve(t('vis.shown_title')) ?></dt><dd><?= $ve($visPreview['title']) ?></dd>
<dt><?= $ve(t('vis.shown_body')) ?></dt><dd><?= $ve(t('vis.shown_body_all')) ?></dd>
<?php if ($visPreview['attachedMedia'] > 0): ?>
<dt><?= $ve(t('vis.shown_media')) ?></dt><dd><?= $ve(t('vis.shown_media_n', [$visPreview['attachedMedia']])) ?></dd>
<?php endif; ?>
<?php if ($visPreview['hiddenPatientFields'] !== []): ?>
<dt><?= $ve(t('vis.hidden')) ?></dt><dd class="wk-mono"><?= $ve(implode(', ', $visPreview['hiddenPatientFields'])) ?></dd>
<?php endif; ?>
</dl>
<?php if ($visPreview['pathLooksPersonal']): ?>
<div class="wk-notice wk-notice-warn" role="alert"><i class="ph ph-warning" aria-hidden="true"></i><div><?= $ve(t('vis.personal_path')) ?></div></div>
<?php endif; ?>
<label class="radio"><input type="checkbox" name="acknowledge" value="1"><span class="dot"></span><span class="wk-vispick-for-public"><?= $ve(t('vis.acknowledge')) ?></span><?php if ($visAckUnlisted): ?><span class="wk-vispick-for-unlisted"><?= $ve(t('vis.acknowledge_unlisted')) ?></span><?php endif; ?></label>
</div>
<?php endif; ?>
</fieldset>
