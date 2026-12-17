<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Http;

use InvalidArgumentException;
use Reporion\Audit\AuditLog;
use Reporion\Auth\ApiTokens;
use Reporion\Auth\User;
use Reporion\Auth\UserStoreInterface;
use Reporion\Exception\InvalidTokenException;
use Reporion\Exception\SessionSecretMissingException;

/**
 * D35: multiple accounts, a signed session cookie carrying a username (not
 * a bare owner flag). D69 (amends D35): an account may have two-factor
 * sign-in; until its second step passes, the password step gets only a
 * short *pending* cookie (`{name}_mfa`, never a session), and a trusted
 * browser carries a device cookie (`{name}_device`, Auth\TwoFactor). A
 * session cookie issued (`iat`) before the account's `sessions_after` is
 * refused: sign-out everywhere, password change, two-factor off or reset.
 * The cookie is only ever a *claim*: the
 * account record in UserStoreInterface is what's actually trusted, so
 * every resolution re-reads it, which is also what makes a role change or
 * a disabled account (`User::$active`) take effect on the very next
 * request rather than only after the cookie itself expires.
 *
 * principal() is the one place that turns a request into a User; every
 * other authorization question (isOwner(), and later canRead()/canWrite()
 * once ACL enforcement lands) is a pure function of what principal()
 * returns. Pure logic otherwise (no header() calls), so it is testable
 * without a real request.
 */
final class Session
{
    public function __construct(
        private readonly string $secret,
        private readonly string $cookieName,
        private readonly int $lifetimeSeconds,
        private readonly UserStoreInterface $users,
        private readonly ?ApiTokens $tokens = null,
        // Bad bearer tokens are counted per address and audited (D56 hardening)
        private readonly ?Throttle $throttle = null,
        private readonly ?AuditLog $audit = null,
        // A remembered sign-in (the notes app, D55): a persistent cookie, renewed while in use
        private readonly int $rememberSeconds = 2592000,
    ) {
    }

    private const TOKEN_FAILURES = 20;
    private const TOKEN_WINDOW = 900;
    private ?Request $failedRequest = null;

    public function cookieName(): string
    {
        return $this->cookieName;
    }

    /**
     * The bearer token a request carries (`Authorization: Bearer …`): '' when there is no
     * Authorization header; null when it is there but not a bearer token.
     */
    private static function bearer(Request $request): ?string
    {
        if ($request->authorization !== '') {
            return preg_match('/^Bearer[ \t]+(\S+)$/i', trim($request->authorization), $m) === 1 ? $m[1] : null;
        }

        return '';
    }

    /**
     * Resolves the signed-in account, or null for anonymous: including
     * for a validly-signed cookie whose account was since deleted or
     * deactivated (User::$active), so disabling an account takes effect
     * immediately rather than only once its cookie expires.
     */
    public function principal(Request $request): ?User
    {
        // /mcp (D56) is a bearer token's only: a cookie never drives it, so no page can post to it as you
        $user = $request->path === '/mcp' ? null : $this->cookiePrincipal($request);
        if ($user !== null) {
            return $user;
        }

        // An API bearer token (roadmap phase 13), on the API and exports only
        // never on a screen, so a token cannot drive a form. A token that
        // cannot be used throws: it is never quietly an anonymous caller.
        $bearer = self::bearer($request);
        if ($this->tokens !== null && $bearer !== '' && self::tokenRoute($request->path)) {
            if ($bearer === null) {
                throw new InvalidTokenException();
            }

            $key = 'bearer:' . $request->remoteAddr;
            if ($this->throttle !== null && $this->throttle->count($key, self::TOKEN_WINDOW) >= self::TOKEN_FAILURES) {
                throw new InvalidTokenException(throttled: true);
            }
            try {
                // /mcp is read only (D56, phase 1): its POST carries a question, so a read token may use it
                return $this->tokens->authenticate($bearer, $request->path === '/mcp' ? 'GET' : $request->method, $request->remoteAddr);
            } catch (InvalidTokenException $e) {
                // A read token writing is the right token used wrongly, not a guess; and a request
                // asked again (the error page resolves the caller once more) is counted once
                if (!$e->scope && $this->failedRequest !== $request) {
                    $this->failedRequest = $request;
                    $this->throttle?->hit($key, self::TOKEN_WINDOW);
                    $this->audit?->record('auth.token_failed', 'anonymous', $request, outcome: 'refused');
                }

                throw $e;
            }
        }

        return null;
    }

    /**
     * Whether the bearer token of $request is a write token (D56, phase 4): /mcp lets a read token
     * in, and offers its write tools only to a write one
     */
    public function tokenWrites(Request $request): bool
    {
        $bearer = self::bearer($request);
        if ($this->tokens === null || $bearer === null || $bearer === '') {
            return false;
        }
        try {
            $this->tokens->authenticate($bearer, 'POST', $request->remoteAddr);

            return true;
        } catch (InvalidTokenException) {
            return false;
        }
    }

    /** The routes a bearer token is good for: the JSON API, the exports and the MCP server (D56) */
    public static function tokenRoute(string $path): bool
    {
        return str_starts_with($path, '/api/v1/') || str_starts_with($path, '/export/') || $path === '/mcp';
    }

    private function cookiePrincipal(Request $request): ?User
    {
        $cookie = $request->cookie($this->cookieName);
        if ($cookie === null) {
            return null;
        }

        // Signature and expiry are checked first, and only a payload that
        // passes both is ever handed to the user store: the username in
        // an unsigned or expired cookie is attacker-controlled and must
        // never reach find().
        $username = $this->verifiedUsername($cookie);
        if ($username === null) {
            return null;
        }

        try {
            $user = $this->users->find($username);
        } catch (InvalidArgumentException) {
            // A cookie this app issued always carries a username that
            // passed FlatFileUserStore's validation at account-creation
            // time: reaching this catch means the record's format
            // changed underneath an existing cookie, not an attack.
            return null;
        }

        if ($user === null || !$user->active) {
            return null;
        }
        // The account's session epoch (D69): a cookie from before it is over
        $after = $user->security['sessions_after'] ?? null;
        $iat = $this->verifiedPayload($cookie)['iat'] ?? 0;

        return \is_int($after) && (!\is_int($iat) || $iat < $after) ? null : $user;
    }

    public function isOwner(Request $request): bool
    {
        return $this->principal($request)?->isOwner ?? false;
    }

    /**
     * The signed cookie value to set after a successful login.
     */
    public function issue(string $username, bool $remember = false): string
    {
        // An empty key is a key everyone knows: refuse to sign rather than
        // hand out a cookie anyone could have minted.
        if (!$this->hasSecret()) {
            throw new SessionSecretMissingException();
        }

        $claims = $remember
            ? ['username' => $username, 'exp' => time() + $this->rememberSeconds, 'iat' => time(), 'rem' => true]
            : ['username' => $username, 'exp' => time() + $this->lifetimeSeconds, 'iat' => time()];

        return $this->sign($claims);
    }

    /** @param array<string, mixed> $claims */
    private function sign(array $claims): string
    {
        $payload = (string) json_encode($claims, JSON_THROW_ON_ERROR);
        $encodedPayload = self::base64UrlEncode($payload);
        $signature = self::base64UrlEncode(hash_hmac('sha256', $encodedPayload, $this->secret, true));

        return $encodedPayload . '.' . $signature;
    }

    /** Seconds a password step stays good for its second step (D69) */
    public const PENDING_SECONDS = 300;

    /**
     * Set-Cookie for the password step of a two-factor account (D69): a signed, 5-minute claim
     * naming the account, under its own cookie name and with `stage: mfa`, so it can never be
     * taken for a session. $remember is carried to the session the second step issues.
     */
    public function pendingCookieHeader(string $username, bool $secure = false, bool $remember = false): string
    {
        if (!$this->hasSecret()) {
            throw new SessionSecretMissingException();
        }
        $value = rawurlencode($this->sign(['username' => $username, 'exp' => time() + self::PENDING_SECONDS, 'iat' => time(), 'stage' => 'mfa', 'rem' => $remember]));

        return "{$this->cookieName}_mfa={$value}; Path=/; Max-Age=" . self::PENDING_SECONDS . '; HttpOnly; SameSite=Lax' . ($secure ? '; Secure' : '');
    }

    public function clearPendingCookieHeader(bool $secure = false): string
    {
        return "{$this->cookieName}_mfa=; Max-Age=0; Path=/; HttpOnly; SameSite=Lax" . ($secure ? '; Secure' : '');
    }

    /**
     * The account a request's pending cookie names, with whether it asked to be remembered, or
     * null: unsigned, expired, not a pending claim, or the account gone or deactivated
     *
     * @return ?array{user: User, remember: bool}
     */
    public function pending(Request $request): ?array
    {
        $cookie = $request->cookie($this->cookieName . '_mfa');
        $payload = $cookie !== null ? $this->verifiedPayload($cookie, 'mfa') : null;
        if ($payload === null) {
            return null;
        }
        try {
            $user = $this->users->find($payload['username']);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $user !== null && $user->active ? ['user' => $user, 'remember' => ($payload['rem'] ?? false) === true] : null;
    }

    /** The trusted-device cookie of a request (D69), as sent; Auth\TwoFactor checks it */
    public function deviceCookie(Request $request): ?string
    {
        return $request->cookie($this->cookieName . '_device');
    }

    /** Set-Cookie for a trusted device: fixed lifetime, never renewed by use */
    public function deviceCookieHeader(string $value, int $maxAge, bool $secure = false): string
    {
        return "{$this->cookieName}_device=" . rawurlencode($value) . "; Path=/; Max-Age={$maxAge}; HttpOnly; SameSite=Lax" . ($secure ? '; Secure' : '');
    }

    /**
     * Set-Cookie header value for a successful login: HttpOnly + SameSite=Lax
     * (D35). No Max-Age or Expires: a browser session cookie, dropped when the
     * browser closes; the token's signed `exp` still ends it after the lifetime.
     * A remembered sign-in (the notes app) instead persists for
     * `auth.remember_lifetime` (Max-Age): an installed app's process is
     * killed often, and a session cookie would go with it.
     *
     * Secure when the request arrived over HTTPS (Request::$secure. HTTPS
     * or X-Forwarded-Proto from the TLS proxy), never from config: a wrong
     * config value must not lock plain-http users out of signing in.
     */
    public function loginCookieHeader(string $username, bool $secure = false, bool $remember = false): string
    {
        $value = rawurlencode($this->issue($username, $remember));

        return "{$this->cookieName}={$value}; Path=/; HttpOnly; SameSite=Lax"
            . ($remember ? '; Max-Age=' . $this->rememberSeconds : '')
            . ($secure ? '; Secure' : '');
    }

    /**
     * A fresh remembered cookie when the request's own is a remembered one
     * past half its life (sliding renewal), else null: an app in use stays
     * signed in. Only the signed `rem` claim decides, never the client.
     */
    public function renewCookieHeader(Request $request): ?string
    {
        $cookie = $request->cookie($this->cookieName);
        $payload = $cookie !== null ? $this->verifiedPayload($cookie) : null;
        if ($payload === null || ($payload['rem'] ?? false) !== true || $payload['exp'] - time() > intdiv($this->rememberSeconds, 2)) {
            return null;
        }
        // Only a cookie still good for its account is renewed: a fresh `iat` must never revive
        // one its account's sessions_after (D69) or deactivation has ended
        if ($this->cookiePrincipal($request) === null) {
            return null;
        }

        return $this->loginCookieHeader($payload['username'], $request->secure, true);
    }

    /**
     * Set-Cookie header value that clears the session cookie (logout).
     */
    public function logoutCookieHeader(bool $secure = false): string
    {
        return "{$this->cookieName}=; Max-Age=0; Path=/; HttpOnly; SameSite=Lax" . ($secure ? '; Secure' : '');
    }

    private function verifiedUsername(string $cookie): ?string
    {
        return $this->verifiedPayload($cookie)['username'] ?? null;
    }

    /**
     * A signed, unexpired payload of the kind asked for: a session (no `stage`) by default, a
     * pending second step for $stage 'mfa'. One kind is never accepted as the other.
     *
     * @return array{username: string, exp: int, iat?: mixed, rem?: mixed, stage?: mixed}|null
     */
    private function verifiedPayload(string $cookie, ?string $stage = null): ?array
    {
        $parts = explode('.', $cookie, 2);
        if (\count($parts) !== 2) {
            return null;
        }
        [$encodedPayload, $signature] = $parts;
        if (!$this->hasSecret()) {
            return null;
        }

        $expected = self::base64UrlEncode(hash_hmac('sha256', $encodedPayload, $this->secret, true));
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $decoded = self::base64UrlDecode($encodedPayload);
        $payload = $decoded !== null ? json_decode($decoded, true) : null;
        if (!\is_array($payload) || !\is_string($payload['username'] ?? null) || $payload['username'] === '') {
            return null;
        }

        $exp = $payload['exp'] ?? 0;
        if (!\is_int($exp) || $exp <= time()) {
            return null;
        }
        if (($payload['stage'] ?? null) !== $stage) {
            return null;
        }

        return $payload;
    }

    private function hasSecret(): bool
    {
        return trim($this->secret) !== '';
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded !== false ? $decoded : null;
    }
}
