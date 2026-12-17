<?php
/**
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * GET/POST /login (docs/architecture-api.md §2): "a form. Nothing else."
 * D35: multiple accounts, username + password. Adapted from
 * design/mockup/WikiAuth.dc.html; that mockup's authenticator-code field
 * is the second step's own page since D69 (templates/login-2fa.php), and
 * its SSO/guest button stays dropped (see docs/BUILD_LOG.md). The username
 * field, dropped in the earlier single-owner port, is back.
 *
 * Variables in scope: bool $error, string $basePath
 */

declare(strict_types=1);

/** @var bool $error */
/** @var string $basePath */
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(t('nav.signin'), ENT_QUOTES) ?>: <?= htmlspecialchars(t('app.name'), ENT_QUOTES) ?></title>
<?php include __DIR__ . '/partials/site-icon.php'; ?>
<?php include __DIR__ . '/partials/head-assets.php'; ?>
</head>
<body class="wk">
<div class="wk-auth wk-login">
<div class="wk-auth-brand">
<div class="wk-auth-mark"><?php $markClass = 'wk-auth-mark-svg'; include __DIR__ . '/partials/brand-mark.php'; ?></div>
<h1 class="wk-auth-h"><?php $scriptClass = 'wk-auth-script'; include __DIR__ . '/partials/brand-name.php'; ?></h1>
<p class="wk-auth-p"><?= htmlspecialchars(t('auth.tagline'), ENT_QUOTES) ?></p>
</div>
<div class="wk-auth-form">
<form class="card elev-md wk-auth-card" action="<?= htmlspecialchars($basePath, ENT_QUOTES) ?>
<?php if (($next ?? '/') !== '/'): ?><input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>"><?php endif; ?>/login" method="post">
<span class="card-kicker"><?= htmlspecialchars(t('nav.signin'), ENT_QUOTES) ?></span>
<div class="field">
<label for="username"><?= htmlspecialchars(t('auth.username'), ENT_QUOTES) ?>
<input class="input" type="text" id="username" name="username" autocomplete="username" required autofocus<?= $error ? ' aria-invalid="true"' : '' ?>></label>
</div>
<div class="field">
<label for="password"><?= htmlspecialchars(t('auth.password'), ENT_QUOTES) ?>
<input class="input" type="password" id="password" name="password" autocomplete="current-password" required<?= $error ? ' aria-invalid="true" aria-describedby="login-error"' : '' ?>>
<?php if ($error): ?><small id="login-error" class="wk-field-error"><?= htmlspecialchars(t(($throttled ?? false) ? 'auth.throttled' : 'auth.invalid'), ENT_QUOTES) ?></small><?php endif; ?></label>
</div>
<button class="btn btn-primary btn-block" type="submit"><i class="ph ph-sign-in" aria-hidden="true"></i><?= htmlspecialchars(t('auth.submit'), ENT_QUOTES) ?></button>
</form>
</div>
</div>
</body>
</html>
