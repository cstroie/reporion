<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * GET /profile (Controller\ProfileController): content only, in the app
 * shell. From design/mockup/WikiProfile.dc.html, what D35 keeps and
 * phase 13 adds: the account's own signature details and API tokens; D69
 * adds a link to two-step sign-in (/profile/2fa).
 *
 * Variables in scope: Reporion\Auth\User $account; ?string $error; bool $saved;
 * ?string $notice, $signatureError, $tokenError, $newToken (shown once);
 * list<string> $scopes; int $minLength; string $basePath; bool $mfaEnabled, $mfaAvailable; list<array{…}> $access (AccessSummary::rows(),
 * what counts only)
 */

declare(strict_types=1);

/** @var Reporion\Auth\User $account */
/** @var ?string $error */
/** @var bool $saved */
/** @var int $minLength */
/** @var string $basePath */
/** @var ?string $notice */
/** @var ?string $signatureError */
/** @var ?string $tokenError */
/** @var ?string $newToken */
/** @var list<string> $scopes */
/** @var list<array{namespace: string, role: string, source: string, dropped: bool}> $access */
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
$b = $e($basePath);
?>
<div class="wk-doc">
<header class="wk-doc-head">
<?= \Reporion\Http\Breadcrumb::render([['label' => t('profile.title'), 'icon' => 'user-circle']]) ?>
<div class="wk-doc-titlerow"><h1 class="wk-doc-title"><?= $e($account->shortName()) ?></h1></div>
<div class="wk-badges">
<span class="wk-mono wk-dim"><?= $e($account->username) ?><?= $account->title !== '' ? ' · ' . $e(\Reporion\Support\SignatureTitle::inline($account->title)) : '' ?></span>
<?php if ($account->isOwner): ?><span class="tag tag-accent" title="<?= $e(t('admin.users.owner')) ?>"><i class="ph ph-crown-simple" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('admin.users.owner')) ?></span></span><?php endif; ?>
<?php if ($account->isRadiologist()): ?><span class="tag tag-signed" title="<?= $e(t('admin.users.radiologist_tag')) ?>"><i class="ph ph-radioactive" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('admin.users.radiologist_tag')) ?></span></span><?php elseif (!$account->isOwner): ?><span class="tag tag-outline" title="<?= $e(t('admin.users.writer_tag')) ?>"><i class="ph ph-pencil-simple" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('admin.users.writer_tag')) ?></span></span><?php endif; ?>
<?php foreach ($account->groups as $g): ?><span class="tag tag-neutral wk-mono">@<?= $e($g) ?></span><?php endforeach; ?>
</div>
</header>

<div class="wk-panel" id="access">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('profile.access')) ?></h2><p class="wk-dim"><?= $e(t('profile.owner_edits')) ?></p></hgroup></header>
<div class="wk-kv wk-mb-3">
<span><?= $e(t('profile.signs_as')) ?></span><b><?= $e($account->signatureName()) ?><?= $account->title !== '' ? ' · ' . $e(\Reporion\Support\SignatureTitle::inline($account->title)) : '' ?></b>
<span><?= $e(t('profile.may_sign')) ?></span><b><?= $e(t($account->isRadiologist() ? 'profile.may_sign_yes' : 'profile.may_sign_no')) ?></b>
<span><?= $e(t('profile.reports')) ?></span><b><?= $e(t($account->isRadiologist() ? 'profile.reports_yes' : ($account->isOwner ? 'profile.reports_read' : 'profile.reports_no'))) ?></b>
</div>
<?php if ($account->isOwner): ?>
<p class="wk-dim wk-text-sm wk-m0"><?= $e(t('profile.reach_owner')) ?></p>
<?php elseif ($access !== []): ?>
<table class="table table-cards">
<thead><tr><th><?= $e(t('admin.users.col_ns')) ?></th><th><?= $e(t('admin.users.col_role')) ?></th><th><?= $e(t('admin.users.col_via')) ?></th></tr></thead>
<tbody>
<?php foreach ($access as $row): ?>
<tr>
<td class="wk-mono wk-card-head"><a href="<?= $b ?>/<?= $e($row['namespace']) ?>:"><?= $e($row['namespace']) ?></a></td>
<td data-label="<?= $e(t('admin.users.col_role')) ?>"><span class="tag <?= $row['role'] === 'editor' ? 'tag-accent' : 'tag-neutral' ?>"><?= $e(t('admin.users.role.' . $row['role'])) ?></span></td>
<td class="wk-mono wk-dim" data-label="<?= $e(t('admin.users.col_via')) ?>"><?= $e(str_starts_with($row['source'], '@') ? $row['source'] : t('admin.users.via.' . $row['source'])) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
</div>

<?php if ($notice !== null): ?>
<?php $noticeKind = 'ok'; $noticeText = $notice; include __DIR__ . '/partials/notice.php'; ?>
<?php endif; ?>

<div class="wk-two wk-panels">
<div class="wk-panel" id="signature">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('profile.signature')) ?></h2><p class="wk-dim"><?= $e(t('profile.signature_help')) ?></p></hgroup></header>
<?php if ($signatureError !== null): ?><?php $noticeKind = 'error'; $noticeText = $signatureError; include __DIR__ . '/partials/notice.php'; ?><?php endif; ?>
<form class="wk-form" action="<?= $b ?>/profile/signature" method="post">
<div class="field"><label for="full_name"><?= $e(t('profile.full_name')) ?>
<input class="input" type="text" id="full_name" name="full_name" value="<?= $e($account->fullName) ?>" maxlength="120" placeholder="<?= $e(t('profile.full_name_hint')) ?>"><small><?= $e(t('profile.full_name_help')) ?></small></label></div>
<div class="field"><label for="display_name"><?= $e(t('profile.display_name')) ?>
<input class="input" type="text" id="display_name" name="display_name" value="<?= $e($account->displayName) ?>" maxlength="120" placeholder="<?= $e(t('profile.display_name_hint')) ?>"><small><?= $e(t('profile.display_name_help')) ?></small></label></div>
<div class="field"><label for="title"><?= $e(t('profile.sig_title')) ?>
<input class="input" type="text" id="title" name="title" value="<?= $e($account->title) ?>" maxlength="120" placeholder="<?= $e(t('profile.sig_title_hint')) ?>">
<small><?= $e(t('profile.sig_title_help')) ?></small></label></div>
<div class="field"><label for="stamp"><?= $e(t('profile.sig_stamp')) ?>
<input class="input" type="text" id="stamp" name="stamp" value="<?= $e($account->stamp) ?>" maxlength="40"><small><?= $e(t('profile.sig_stamp_help')) ?></small></label></div>
<footer><button class="btn btn-primary" type="submit"><i class="ph ph-check"></i><?= $e(t('profile.signature_save')) ?></button></footer>
</form>
</div>

<div class="wk-bricks">
<?php if ($mfaAvailable ?? false): ?>
<?php $mfaOn = $mfaEnabled ?? false; $mfaSec = $account->security ?? []; ?>
<div class="wk-panel" id="mfa">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('profile.mfa')) ?></h2><p class="wk-dim"><?= $e(t($mfaOn ? 'profile.mfa_on' : 'profile.mfa_off')) ?></p></hgroup>
<?php if ($mfaOn): ?><span class="tag tag-signed"><i class="ph ph-shield-check" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('mfa.on')) ?></span></span>
<?php else: ?><span class="tag tag-outline"><i class="ph ph-shield-slash" aria-hidden="true"></i><span class="tag-word"> <?= $e(t('mfa.off')) ?></span></span><?php endif; ?></header>
<?php if ($mfaOn): ?>
<div class="wk-kv wk-mb-3">
<span><?= $e(t('profile.mfa_since')) ?></span><b class="wk-mono"><?= $e(is_string($mfaSec['enabled'] ?? null) ? substr($mfaSec['enabled'], 0, 10) : '–') ?></b>
<span><?= $e(t('mfa.recovery')) ?></span><b><?= $e(t('profile.mfa_codes_left', [\count($mfaSec['recovery'] ?? [])])) ?></b>
<span><?= $e(t('mfa.devices')) ?></span><b><?= (int) \count($mfaSec['devices'] ?? []) ?></b>
</div>
<?php endif; ?>
<footer class="wk-actions"><a class="btn <?= $mfaOn ? 'btn-secondary' : 'btn-primary' ?>" href="<?= $b ?>/profile/2fa"><i class="ph <?= $mfaOn ? 'ph-gear-six' : 'ph-qr-code' ?>" aria-hidden="true"></i><?= $e(t($mfaOn ? 'profile.mfa_manage' : 'mfa.setup_start')) ?></a></footer>
</div>
<?php endif; ?>

<div class="wk-panel">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= htmlspecialchars(t('profile.password'), ENT_QUOTES) ?></h2></hgroup></header>
<?php if ($saved): ?>
<?php $noticeKind = 'ok'; $noticeText = t('profile.saved'); include __DIR__ . '/partials/notice.php'; ?>
<?php endif; ?>
<form class="wk-form" action="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>/profile/password" method="post">
<div class="field"><label for="current"><?= htmlspecialchars(t('profile.current'), ENT_QUOTES) ?>
<input class="input" type="password" id="current" name="current" autocomplete="current-password" required<?= ($errorField ?? null) === 'current' ? ' aria-invalid="true" aria-describedby="pw-error"' : '' ?>><?php if (($errorField ?? null) === 'current' && $error !== null): ?><small id="pw-error" class="wk-field-error"><?= htmlspecialchars($error, ENT_QUOTES) ?></small><?php endif; ?></label></div>
<div class="field"><label for="new"><?= htmlspecialchars(t('profile.new'), ENT_QUOTES) ?>
<input class="input" type="password" id="new" name="new" autocomplete="new-password" minlength="<?= $minLength ?>" required<?= ($errorField ?? null) === 'new' ? ' aria-invalid="true" aria-describedby="pw-error"' : '' ?>><small><?= htmlspecialchars(t('profile.new_help', [$minLength]), ENT_QUOTES) ?></small><?php if (($errorField ?? null) === 'new' && $error !== null): ?><small id="pw-error" class="wk-field-error"><?= htmlspecialchars($error, ENT_QUOTES) ?></small><?php endif; ?></label></div>
<div class="field"><label for="repeat"><?= htmlspecialchars(t('profile.repeat'), ENT_QUOTES) ?>
<input class="input" type="password" id="repeat" name="repeat" autocomplete="new-password" minlength="<?= $minLength ?>" required<?= ($errorField ?? null) === 'repeat' ? ' aria-invalid="true" aria-describedby="pw-error"' : '' ?>><?php if (($errorField ?? null) === 'repeat' && $error !== null): ?><small id="pw-error" class="wk-field-error"><?= htmlspecialchars($error, ENT_QUOTES) ?></small><?php endif; ?></label></div>
<footer><p><?= htmlspecialchars(t('profile.sessions_note'), ENT_QUOTES) ?></p><button class="btn btn-primary" type="submit"><i class="ph ph-lock-key"></i><?= htmlspecialchars(t('profile.change'), ENT_QUOTES) ?></button></footer>
</form>
</div>
</div>
</div>

<div class="wk-panel" id="tokens">
<header class="wk-panel-h"><hgroup><h2 class="wk-eyebrow"><?= $e(t('profile.tokens')) ?></h2><p class="wk-dim"><?= $e(t('profile.tokens_help')) ?></p></hgroup><span class="wk-mono wk-dim wk-text-sm">Authorization: Bearer rpn_…</span></header>
<?php if ($newToken !== null): ?>
<div class="wk-notice wk-notice-info" role="status"><i class="ph ph-key"></i><div>
<b><?= $e(t('profile.token_new')) ?></b>
<div class="wk-mono wk-token" id="new-token"><?= $e($newToken) ?></div>
</div></div>
<?php endif; ?>
<?php if ($account->tokens !== []): ?>
<table class="table table-cards">
<thead><tr><th><?= $e(t('profile.token_name')) ?></th><th><?= $e(t('profile.token_scope')) ?></th><th><?= $e(t('profile.token_created')) ?></th><th><?= $e(t('profile.token_used')) ?></th><th></th></tr></thead>
<tbody>
<?php foreach ($account->tokens as $token): ?>
<tr>
<td class="wk-card-head"><?= $e($token['name']) ?> <span class="wk-mono wk-dim"><?= $e($token['id']) ?></span></td>
<td data-label="<?= $e(t('profile.token_scope')) ?>"><span class="tag <?= $token['scope'] === 'write' ? 'tag-accent' : 'tag-neutral' ?>"><?= $e(t('profile.scope.' . $token['scope'])) ?></span><?php if (isset($token['namespaces'])): ?> <span class="wk-mono wk-dim wk-text-sm"><?= $e(implode(', ', $token['namespaces'])) ?></span><?php endif; ?></td>
<td class="wk-dim" data-label="<?= $e(t('profile.token_created')) ?>"><?= $e(\Reporion\Support\MetaText::when($token['created'])) ?><?php if (isset($token['expires'])): ?><br><span class="wk-text-sm"><?= $e(t(strtotime($token['expires']) < time() ? 'profile.token_expired' : 'profile.token_expires', [\Reporion\Support\MetaText::date(substr($token['expires'], 0, 10), \Reporion\Support\MetaText::DATE)])) ?></span><?php endif; ?></td>
<td class="wk-dim" data-label="<?= $e(t('profile.token_used')) ?>"><?= $token['last_used'] !== null ? $e(\Reporion\Support\MetaText::date($token['last_used'], \Reporion\Support\MetaText::DATE)) : 'n/a' ?><?php if (isset($token['last_addr'])): ?><br><span class="wk-mono wk-text-sm"><?= $e($token['last_addr']) ?></span><?php endif; ?></td>
<td class="wk-right"><form action="<?= $b ?>/profile/tokens/<?= $e($token['id']) ?>/revoke" method="post" data-confirm="<?= $e(t('profile.token_revoke_prompt')) ?>" data-confirm-label="<?= $e(t('profile.token_revoke')) ?>"><button class="btn btn-secondary btn-danger btn-sm" type="submit"><i class="ph ph-prohibit" aria-hidden="true"></i><?= $e(t('profile.token_revoke')) ?></button></form></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php else: ?>
<p class="wk-empty"><?= $e(t('profile.no_tokens')) ?></p>
<?php endif; ?>
<form class="wk-form" action="<?= $b ?>/profile/tokens" method="post" class="wk-mt-4">
<div class="wk-form-grid wk-mt-flush">
<div class="field"><label for="token-name"><?= $e(t('profile.token_name')) ?>
<input class="input" type="text" id="token-name" name="name" maxlength="80" required placeholder="<?= $e(t('profile.token_name_hint')) ?>"<?= $tokenError !== null ? ' aria-invalid="true" aria-describedby="token-error"' : '' ?>><?php if ($tokenError !== null): ?><small id="token-error" class="wk-field-error"><?= $e($tokenError) ?></small><?php endif; ?></label></div>
<div class="field"><label for="token-scope"><?= $e(t('profile.token_scope')) ?>
<select class="input" id="token-scope" name="scope"><?php foreach ($scopes as $scope): ?><option value="<?= $e($scope) ?>"><?= $e(t('profile.scope.' . $scope)) ?></option><?php endforeach; ?></select></label></div>
<div class="field"><label for="token-lifetime"><?= $e(t('profile.token_lifetime')) ?>
<select class="input" id="token-lifetime" name="days"><?php foreach (\Reporion\Auth\ApiTokens::LIFETIMES as $days): ?><option value="<?= $e((string) ($days ?? 'never')) ?>"<?= $days === 90 ? ' selected' : '' ?>><?= $e($days === null ? t('profile.token_never') : t('profile.token_days', [(string) $days])) ?></option><?php endforeach; ?></select></label></div>
<div class="field"><label for="token-namespaces"><?= $e(t('profile.token_namespaces')) ?>
<input class="input wk-mono" type="text" id="token-namespaces" name="namespaces" maxlength="1000" placeholder="<?= $e(t('profile.token_namespaces_hint')) ?>">
<small><?= $e(t('profile.token_namespaces_help')) ?></small></label></div>
</div>
<footer><button class="btn btn-secondary" type="submit"><i class="ph ph-key"></i><?= $e(t('profile.token_create')) ?></button></footer>
</form>
</div>

</div>
