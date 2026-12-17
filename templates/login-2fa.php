<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * GET/POST /login/2fa (D69): the second step of a sign-in, for an account
 * with two-factor sign-in whose password step is pending. A code from the
 * authenticator app or a recovery code, and "trust this browser for 30
 * days". The authenticator-code field of design/mockup/WikiAuth.dc.html,
 * on a page of its own.
 *
 * Variables in scope: ?string $error (a lang key), string $basePath, string $next
 */

declare(strict_types=1);

/** @var ?string $error */
/** @var string $basePath */
/** @var string $next */
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(t('auth.mfa_title'), ENT_QUOTES) ?>: <?= htmlspecialchars(t('app.name'), ENT_QUOTES) ?></title>
<?php include __DIR__ . '/partials/site-icon.php'; ?>
<?php include __DIR__ . '/partials/head-assets.php'; ?>
</head>
<body class="wk">
<div class="wk-auth wk-login">
<div class="wk-auth-brand">
<div class="wk-auth-mark"><?php $markClass = 'wk-auth-mark-svg'; include __DIR__ . '/partials/brand-mark.php'; ?></div>
<h1 class="wk-auth-h"><?php $scriptClass = 'wk-auth-script'; include __DIR__ . '/partials/brand-name.php'; ?></h1>
<p class="wk-auth-p"><?= htmlspecialchars(t('auth.mfa_lead'), ENT_QUOTES) ?></p>
</div>
<div class="wk-auth-form">
<form class="card elev-md wk-auth-card" action="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>/login/2fa" method="post">
<?php if ($next !== '/'): ?><input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>"><?php endif; ?>
<div class="wk-auth-step">
<span class="wk-auth-badge" aria-hidden="true"><i class="ph ph-shield-check"></i></span>
<div><span class="card-kicker"><?= htmlspecialchars(t('auth.mfa_title'), ENT_QUOTES) ?></span>
<p class="wk-auth-lead"><?= htmlspecialchars(t('auth.mfa_lead'), ENT_QUOTES) ?></p></div>
</div>
<div class="field">
<label for="code"><?= htmlspecialchars(t('auth.mfa_code'), ENT_QUOTES) ?>
<input class="input wk-code-input" type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" maxlength="16" placeholder="000 000" required autofocus<?= $error !== null ? ' aria-invalid="true" aria-describedby="mfa-error"' : '' ?>>
<?php if ($error !== null): ?><small id="mfa-error" class="wk-field-error"><?= htmlspecialchars(t($error), ENT_QUOTES) ?></small><?php endif; ?></label>
<small class="wk-dim wk-text-sm"><i class="ph ph-lifebuoy" aria-hidden="true"></i> <?= htmlspecialchars(t('auth.mfa_recovery_hint'), ENT_QUOTES) ?></small>
</div>
<div class="field">
<label class="radio"><input type="checkbox" name="trust" value="1"><span class="dot" aria-hidden="true"></span><span><?= htmlspecialchars(t('auth.mfa_trust'), ENT_QUOTES) ?></span></label>
</div>
<button class="btn btn-primary btn-block" type="submit"><i class="ph ph-shield-check" aria-hidden="true"></i><?= htmlspecialchars(t('auth.mfa_submit'), ENT_QUOTES) ?></button>
<p class="wk-auth-alt"><a href="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>/login"><?= htmlspecialchars(t('auth.mfa_restart'), ENT_QUOTES) ?></a></p>
</form>
</div>
</div>
</body>
</html>
