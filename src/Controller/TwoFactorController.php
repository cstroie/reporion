<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Controller;

use Reporion\Audit\AuditLog;
use Reporion\Auth\Totp;
use Reporion\Auth\TwoFactor;
use Reporion\Auth\User;
use Reporion\Exception\PageNotFoundException;
use Reporion\Http\ChromeVars;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\Session;
use Reporion\Http\Throttle;
use Reporion\Http\View;
use Reporion\Index\IndexInterface;

/**
 * GET /profile/2fa and its forms (D69): the signed-in account's own two-factor sign-in.
 *
 * - set up: a new secret, shown as a QR code and as text, confirmed by one code from it; the
 *   recovery codes are then shown once
 * - new recovery codes, and turning it off: each needs a current code (turning off also the
 *   password), so a session left open on someone's desk cannot do either
 * - trusted browsers: listed, revoked one by one or all at once
 * - sign out everywhere: every other session of the account ended, this one issued again
 *
 * Whoever is signed in acts only on their own account; an owner's reset is Admin → Users.
 */
final class TwoFactorController
{
    public function __construct(
        private readonly TwoFactor $twoFactor,
        private readonly Session $session,
        private readonly IndexInterface $index,
        private readonly AuditLog $audit,
        private readonly string $issuer = 'Reporion',
        // Whom `auth.require_2fa` asks to set it up (off|owners|radiologists|all): only the notice here
        private readonly string $required = 'off',
        // Wrong codes here count with the sign-in's own (per account): a session left open is no brute-force oracle
        private readonly ?Throttle $throttle = null,
    ) {
    }

    /** Whether the `auth.require_2fa` policy covers this account */
    public static function requiredFor(string $policy, User $user): bool
    {
        return match ($policy) {
            'all' => true,
            'owners' => $user->isOwner,
            'radiologists' => $user->isOwner || $user->isRadiologist(),
            default => false,
        };
    }

    public function show(Request $request, ?User $principal): Response
    {
        $user = $this->require($principal);

        return $this->render($request, $user, notice: match ($request->query['done'] ?? null) {
            'off' => t('mfa.notice_off'),
            'revoked' => t('mfa.notice_revoked'),
            'sessions' => t('mfa.notice_sessions'),
            default => null,
        });
    }

    /** POST /profile/2fa/setup: a new pending secret (an earlier unconfirmed one is replaced) */
    public function setup(Request $request, ?User $principal): Response
    {
        $user = $this->require($principal);
        if ($this->twoFactor->isEnabled($user)) {
            return Response::redirect($request->basePath . '/profile/2fa');
        }
        $this->twoFactor->startEnrollment($user);

        return Response::redirect($request->basePath . '/profile/2fa#setup');
    }

    /** POST /profile/2fa/confirm { code }: two-factor sign-in on, recovery codes shown once */
    public function confirm(Request $request, ?User $principal): Response
    {
        $user = $this->require($principal);
        parse_str($request->body, $fields);
        $done = $this->twoFactor->confirmEnrollment($user, \is_string($fields['code'] ?? null) ? $fields['code'] : '');
        if ($done === null) {
            return $this->render($request, $user, error: t('mfa.err_code'), status: 422);
        }
        $this->audit->record('auth.mfa_enroll', $user->username, $request);

        return $this->render($request, $done['user'], codes: $done['codes'], notice: t('mfa.notice_on'));
    }

    /** POST /profile/2fa/recovery { code }: a new set of recovery codes, the old ones void */
    public function recovery(Request $request, ?User $principal): Response
    {
        $user = $this->require($principal);
        parse_str($request->body, $fields);
        $checked = $this->checkCode($request, $user, $fields);
        if ($checked === null) {
            return $this->render($request, $user, error: t('mfa.err_code'), status: 422);
        }
        $new = $this->twoFactor->regenerateRecovery($checked);
        $this->audit->record('auth.mfa_recovery_new', $user->username, $request);

        return $this->render($request, $new['user'], codes: $new['codes']);
    }

    /** POST /profile/2fa/disable { password, code }: off, devices and other sessions gone */
    public function disable(Request $request, ?User $principal): Response
    {
        $user = $this->require($principal);
        parse_str($request->body, $fields);
        $password = \is_string($fields['password'] ?? null) ? $fields['password'] : '';
        $checked = password_verify($password, $user->passwordHash) ? $this->checkCode($request, $user, $fields) : null;
        if ($checked === null) {
            $this->audit->record('auth.mfa_disable', $user->username, $request, outcome: 'denied');

            return $this->render($request, $user, error: t('mfa.err_disable'), status: 422);
        }
        $this->twoFactor->disable($checked);
        $this->audit->record('auth.mfa_disable', $user->username, $request);

        return $this->reissued($request, $user, '/profile/2fa?done=off');
    }

    /** POST /profile/2fa/devices/{id}/revoke, or every one for $id 'all' */
    public function revokeDevice(Request $request, string $id, ?User $principal): Response
    {
        $user = $this->require($principal);
        $this->twoFactor->revokeDevices($user, $id === 'all' ? null : $id);
        $this->audit->record('auth.device_revoke', $user->username, $request, extra: ['device' => $id]);

        return Response::redirect($request->basePath . '/profile/2fa?done=revoked');
    }

    /** POST /profile/sessions/end: every session of the account ended but this one */
    public function endSessions(Request $request, ?User $principal): Response
    {
        $user = $this->require($principal);
        $this->twoFactor->endSessions($user);
        $this->audit->record('auth.sessions_revoked', $user->username, $request);

        return $this->reissued($request, $user, '/profile/2fa?done=sessions');
    }

    /** A redirect carrying a fresh session cookie, issued after the account's new sessions_after */
    private function reissued(Request $request, User $user, string $to): Response
    {
        return Response::redirect($request->basePath . $to)
            ->withCookie($this->session->loginCookieHeader($user->username, $request->secure));
    }

    /** @param array<array-key, mixed> $fields */
    private function checkCode(Request $request, User $user, array $fields): ?User
    {
        $key = 'mfa-user:' . $user->username;
        if ($this->throttle !== null && $this->throttle->count($key, AuthController::WINDOW) >= AuthController::MFA_FAILURES) {
            $this->audit->record('auth.throttled', $user->username, $request, outcome: 'refused', extra: ['step' => 'profile']);

            return null;
        }
        $passed = $this->twoFactor->verify($user, \is_string($fields['code'] ?? null) ? $fields['code'] : '');
        if ($passed === null) {
            $this->throttle?->hit($key, AuthController::WINDOW);
            $this->audit->record('login.mfa_fail', $user->username, $request, outcome: 'denied', extra: ['step' => 'profile']);

            return null;
        }
        $this->throttle?->clear($key);

        return $passed['user'];
    }

    private function require(?User $principal): User
    {
        if ($principal === null || $principal->tokenNamespaces !== null) {
            throw new PageNotFoundException();
        }

        return $principal;
    }

    /** @param ?list<string> $codes recovery codes to show, once */
    private function render(Request $request, User $user, ?string $error = null, ?string $notice = null, ?array $codes = null, int $status = 200): Response
    {
        $pending = $this->twoFactor->isEnabled($user) ? null : $this->twoFactor->pendingSecret($user);

        return Response::html(View::page(\dirname(__DIR__, 2) . '/templates/profile-2fa.php', [
            'account' => $user,
            'enabled' => $this->twoFactor->isEnabled($user),
            'since' => \is_string($user->security['enabled'] ?? null) ? $user->security['enabled'] : '',
            'recoveryLeft' => $this->twoFactor->recoveryLeft($user),
            'pendingSecret' => $pending,
            'otpauth' => $pending !== null ? Totp::uri($this->issuer, $user->username, $pending) : null,
            'devices' => $user->security['devices'] ?? [],
            'currentDevice' => self::deviceId($this->session->deviceCookie($request)),
            'codes' => $codes,
            'error' => $error,
            'notice' => $notice,
            'required' => self::requiredFor($this->required, $user),
            'basePath' => $request->basePath,
        ] + ChromeVars::shell($request, $user, $this->index, ''), t('mfa.title')), $status);
    }

    private static function deviceId(?string $cookie): ?string
    {
        return $cookie !== null && preg_match('/^([0-9a-f]{16})\./', $cookie, $m) === 1 ? $m[1] : null;
    }
}
