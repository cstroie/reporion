<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * GET /profile/2fa (Controller\TwoFactorController, D69): content only, in the app shell.
 * Two-factor sign-in for the signed-in account: set up (QR code + the key as text, confirmed
 * by one code), recovery codes (shown once), turning it off, trusted browsers, and signing
 * out everywhere. The QR code is drawn in the browser by assets/qrcode.js from the otpauth
 * URI: the secret goes to no other server; without JavaScript the key is typed in.
 *
 * Variables in scope: Reporion\Auth\User $account; bool $enabled; string $since; int $recoveryLeft;
 * ?string $pendingSecret, $otpauth; list<array{id: string, label: string, created: string,
 * last_used: ?string, expires: int}> $devices; ?string $currentDevice; ?list<string> $codes;
 * ?string $error, $notice; bool $required; string $basePath
 */

declare(strict_types=1);

/** @var Reporion\Auth\User $account */
/** @var bool $enabled */
/** @var string $since */
/** @var int $recoveryLeft */
/** @var ?string $pendingSecret */
/** @var ?string $otpauth */
/** @var list<array{id: string, label: string, created: string, last_used: ?string, expires: int}> $devices */
/** @var ?string $currentDevice */
/** @var ?list<string> $codes */
/** @var ?string $error */
/** @var ?string $notice */
/** @var bool $required */
/** @var string $basePath */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$b = $e($basePath);
$day = static fn (string $ts): string => $ts !== '' ? substr($ts, 0, 10) : '–';
$codeField = static fn (string $id) => '<div class="field"><label for="' . $id . '">' . htmlspecialchars(t('auth.mfa_code'), ENT_QUOTES)
    . '<input class="input" type="text" id="' . $id . '" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="16" required></label></div>';
?>
<div class="wk-doc">
<header class="wk-doc-head">
<?= \Reporion\Http\Breadcrumb::render([['label' => t('profile.title'), 'icon' => 'user-circle', 'href' => $basePath . '/profile'], ['label' => t('mfa.title'), 'icon' => 'shield-check']]) ?>
<div class="wk-doc-titlerow"><h1 class="wk-doc-title"><?= $e(t('mfa.title')) ?></h1></div>
<div class="wk-badges">
<?php if ($enabled): ?><span class="tag tag-signed"><i class="ph ph-shield-check" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('mfa.on')) ?></span></span><span class="wk-dim wk-text-sm"><?= $e(t('mfa.since', [$day($since)])) ?></span>
<?php else: ?><span class="tag tag-outline"><i class="ph ph-shield-slash" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('mfa.off')) ?></span></span><?php endif; ?>
</div>
</header>

<?php if ($notice !== null): ?><?php $noticeKind = 'ok'; $noticeText = $notice; include __DIR__ . '/partials/notice.php'; ?><?php endif; ?>
<?php if ($error !== null): ?><?php $noticeKind = 'error'; $noticeText = $error; include __DIR__ . '/partials/notice.php'; ?><?php endif; ?>
<?php if ($required && !$enabled): ?><?php $noticeKind = 'warn'; $noticeText = t('mfa.required'); include __DIR__ . '/partials/notice.php'; ?><?php endif; ?>

<?php if ($codes !== null): ?>
<div class="wk-panel" id="recovery-codes">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('mfa.codes_title')) ?></h2><p class="wk-dim"><?= $e(t('mfa.codes_help')) ?></p></hgroup></header>
<ul class="wk-mono wk-mfa-codes">
<?php foreach ($codes as $code): ?><li><?= $e($code) ?></li><?php endforeach; ?>
</ul>
</div>
<?php endif; ?>

<?php if (!$enabled): ?>
<div class="wk-panel" id="setup">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('mfa.setup')) ?></h2><p class="wk-dim"><?= $e(t('mfa.setup_help')) ?></p></hgroup></header>
<?php if ($pendingSecret === null): ?>
<form class="wk-form" action="<?= $b ?>/profile/2fa/setup" method="post">
<footer><button class="btn btn-primary" type="submit"><i class="ph ph-qr-code" aria-hidden="true"></i><?= $e(t('mfa.setup_start')) ?></button></footer>
</form>
<?php else: ?>
<ol class="wk-mfa-steps">
<li><span class="wk-mfa-n" aria-hidden="true">1</span><div class="wk-mfa-body"><b><?= $e(t('mfa.step_scan')) ?></b>
<div class="wk-mfa-scan">
<div class="wk-mfa-qr" data-otpauth="<?= $e((string) $otpauth) ?>" data-failed="<?= $e(t('mfa.qr_failed')) ?>" aria-label="<?= $e(t('mfa.qr_label')) ?>"></div>
<div class="wk-mfa-key">
<span class="wk-dim wk-text-sm"><?= $e(t('mfa.step_key')) ?></span>
<code class="wk-mono wk-mfa-secret" id="mfa-secret"><?= $e(trim(chunk_split($pendingSecret, 4, ' '))) ?></code>
<span class="wk-mfa-keytools">
<button class="btn btn-secondary btn-sm" type="button" data-copy-target="mfa-secret" data-copied="<?= $e(t('mfa.copied')) ?>" hidden><i class="ph ph-copy" aria-hidden="true"></i><span><?= $e(t('mfa.copy')) ?></span></button>
<a class="btn btn-secondary btn-sm" href="<?= $e((string) $otpauth) ?>"><i class="ph ph-device-mobile" aria-hidden="true"></i><?= $e(t('mfa.open_app')) ?></a>
</span>
</div>
</div></div></li>
<li><span class="wk-mfa-n" aria-hidden="true">2</span><div class="wk-mfa-body"><b><?= $e(t('mfa.step_confirm')) ?></b>
<form class="wk-form" action="<?= $b ?>/profile/2fa/confirm" method="post">
<div class="field"><label for="confirm-code"><?= $e(t('auth.mfa_code')) ?>
<input class="input wk-code-input" type="text" id="confirm-code" name="code" inputmode="numeric" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="16" placeholder="000 000" required></label></div>
<footer><button class="btn btn-primary" type="submit"><i class="ph ph-shield-check" aria-hidden="true"></i><?= $e(t('mfa.turn_on')) ?></button></footer>
</form></div></li>
</ol>
<script src="<?= $e(\Reporion\Support\Asset::url($basePath, 'qrcode.js')) ?>" defer></script>
<script src="<?= $e(\Reporion\Support\Asset::url($basePath, 'js/totp-qr.js')) ?>" defer></script>
<?php endif; ?>
</div>
<?php else: ?>
<div class="wk-panel" id="recovery">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('mfa.recovery')) ?></h2><p class="wk-dim"><?= $e(t('mfa.recovery_left', [$recoveryLeft])) ?></p></hgroup></header>
<form class="wk-form" action="<?= $b ?>/profile/2fa/recovery" method="post">
<?= $codeField('recovery-code') ?>
<footer><button class="btn btn-secondary" type="submit"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i><?= $e(t('mfa.recovery_new')) ?></button></footer>
</form>
</div>

<div class="wk-panel" id="devices">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('mfa.devices')) ?></h2><p class="wk-dim"><?= $e(t('mfa.devices_help')) ?></p></hgroup></header>
<?php if ($devices !== []): ?>
<table class="table table-cards">
<thead><tr><th><?= $e(t('mfa.col_device')) ?></th><th><?= $e(t('mfa.col_last')) ?></th><th><?= $e(t('mfa.col_until')) ?></th><th></th></tr></thead>
<tbody>
<?php foreach ($devices as $device): ?>
<tr>
<td class="wk-card-head"><?= $e($device['label'] !== '' ? $device['label'] : t('mfa.device_unknown')) ?><?= $device['id'] === $currentDevice ? ' <span class="tag tag-neutral">' . $e(t('mfa.this_device')) . '</span>' : '' ?></td>
<td data-label="<?= $e(t('mfa.col_last')) ?>"><?= $e($day((string) $device['last_used'])) ?></td>
<td data-label="<?= $e(t('mfa.col_until')) ?>"><?= $e(date('Y-m-d', $device['expires'])) ?></td>
<td class="wk-right"><form action="<?= $b ?>/profile/2fa/devices/<?= $e($device['id']) ?>/revoke" method="post"><button class="btn btn-secondary btn-danger btn-sm" type="submit"><i class="ph ph-prohibit" aria-hidden="true"></i><?= $e(t('mfa.revoke')) ?></button></form></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<form class="wk-form" action="<?= $b ?>/profile/2fa/devices/all/revoke" method="post"><footer><button class="btn btn-secondary btn-danger" type="submit"><i class="ph ph-prohibit" aria-hidden="true"></i><?= $e(t('mfa.revoke_all')) ?></button></footer></form>
<?php else: ?>
<p class="wk-empty"><?= $e(t('mfa.no_devices')) ?></p>
<?php endif; ?>
</div>

<div class="wk-panel" id="disable">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('mfa.disable')) ?></h2><p class="wk-dim"><?= $e(t('mfa.disable_help')) ?></p></hgroup></header>
<form class="wk-form" action="<?= $b ?>/profile/2fa/disable" method="post" data-confirm="<?= $e(t('mfa.disable_prompt')) ?>" data-confirm-label="<?= $e(t('mfa.disable')) ?>">
<div class="field"><label for="disable-password"><?= $e(t('auth.password')) ?>
<input class="input" type="password" id="disable-password" name="password" autocomplete="current-password" required></label></div>
<?= $codeField('disable-code') ?>
<footer><button class="btn btn-secondary btn-danger" type="submit"><i class="ph ph-shield-slash" aria-hidden="true"></i><?= $e(t('mfa.disable')) ?></button></footer>
</form>
</div>
<?php endif; ?>

<div class="wk-panel" id="sessions">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('mfa.sessions')) ?></h2><p class="wk-dim"><?= $e(t('mfa.sessions_help')) ?></p></hgroup></header>
<form class="wk-form" action="<?= $b ?>/profile/sessions/end" method="post"><footer><button class="btn btn-secondary" type="submit"><i class="ph ph-sign-out" aria-hidden="true"></i><?= $e(t('mfa.sessions_end')) ?></button></footer></form>
</div>
</div>
