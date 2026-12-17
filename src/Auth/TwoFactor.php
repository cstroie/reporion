<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Auth;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use SodiumException;

/**
 * Two-factor sign-in (D69, amends D35): a TOTP secret per account (Auth\Totp), one-time recovery
 * codes, trusted devices that skip the code for 30 days, and the account's session epoch.
 *
 * The secret is kept encrypted in the account record (sodium secretbox, a key derived from the
 * session secret), so a copied `data/users/*.json` alone gives no codes. Recovery codes and
 * device secrets are kept only as sha256: each is random (≥ 50 bits) and good once or until
 * revoked, and every attempt is throttled by the caller.
 *
 * Every method returns the account as saved; none decides who may call it (the controllers do).
 */
final class TwoFactor
{
    public const RECOVERY_CODES = 10;
    public const DEVICE_LIFETIME = 2592000; // 30 days, fixed: a trusted device is not renewed by use

    private readonly Closure $clock;

    public function __construct(
        private readonly UserStoreInterface $users,
        private readonly string $sessionSecret,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function isEnabled(User $user): bool
    {
        return isset($user->security['secret']);
    }

    /** How many unused recovery codes the account has */
    public function recoveryLeft(User $user): int
    {
        return \count($user->security['recovery'] ?? []);
    }

    /**
     * A new secret to scan, kept as the account's `pending` one until a code from it confirms it
     *
     * @return array{user: User, secret: string}
     */
    public function startEnrollment(User $user): array
    {
        $secret = Totp::newSecret();

        return ['user' => $this->save($user, ['pending' => $this->encrypt($secret)]), 'secret' => $secret];
    }

    /** The secret being enrolled, to show again (the QR code) until it is confirmed */
    public function pendingSecret(User $user): ?string
    {
        return isset($user->security['pending']) ? $this->decrypt($user->security['pending']) : null;
    }

    /**
     * Turns two-factor sign-in on when $code matches the pending secret; returns the recovery
     * codes, shown once, or null for a wrong code
     *
     * @return ?array{user: User, codes: list<string>}
     */
    public function confirmEnrollment(User $user, string $code): ?array
    {
        $secret = $this->pendingSecret($user);
        $step = $secret !== null ? Totp::verify($secret, $code, ($this->clock)()) : null;
        if ($step === null) {
            return null;
        }
        [$codes, $hashes] = self::recoveryCodes();
        $user = $this->save($user, [
            'pending' => null,
            'secret' => $this->encrypt($secret),
            'enabled' => self::now(($this->clock)()),
            'last_step' => $step,
            'recovery' => $hashes,
        ]);

        return ['user' => $user, 'codes' => $codes];
    }

    /**
     * The second step of a sign-in: a TOTP code (good once) or an unused recovery code (spent).
     * Returns how it passed, or null.
     *
     * @return ?array{user: User, method: 'totp'|'recovery'}
     */
    public function verify(User $user, string $code): ?array
    {
        $encrypted = $user->security['secret'] ?? null;
        if (!\is_string($encrypted)) {
            return null;
        }
        $secret = $this->decrypt($encrypted);
        $step = $secret !== null ? Totp::verify($secret, $code, ($this->clock)(), $user->security['last_step'] ?? null) : null;
        if ($step !== null) {
            return ['user' => $this->save($user, ['last_step' => $step]), 'method' => 'totp'];
        }

        $hash = self::recoveryHash($code);
        $left = $user->security['recovery'] ?? [];
        foreach ($left as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($left[$i]);

                return ['user' => $this->save($user, ['recovery' => array_values($left)]), 'method' => 'recovery'];
            }
        }

        return null;
    }

    /**
     * A fresh set of recovery codes, the old ones void
     *
     * @return array{user: User, codes: list<string>}
     */
    public function regenerateRecovery(User $user): array
    {
        [$codes, $hashes] = self::recoveryCodes();

        return ['user' => $this->save($user, ['recovery' => $hashes]), 'codes' => $codes];
    }

    /**
     * Two-factor sign-in off: secret, recovery codes and trusted devices gone, and every session
     * of the account ended (the caller issues the current one again)
     */
    public function disable(User $user): User
    {
        return $this->save($user, [
            'secret' => null, 'pending' => null, 'enabled' => null, 'last_step' => null,
            'recovery' => null, 'devices' => null, 'sessions_after' => ($this->clock)(),
        ]);
    }

    /**
     * This browser trusted for DEVICE_LIFETIME: returns the device cookie's value
     * (`{id}.{secret}`), never stored itself
     *
     * @return array{user: User, cookie: string, id: string}
     */
    public function trustDevice(User $user, string $userAgent): array
    {
        $id = bin2hex(random_bytes(8));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = ($this->clock)();
        $devices = $user->security['devices'] ?? [];
        $devices[] = [
            'id' => $id,
            'hash' => hash('sha256', $secret),
            'label' => self::deviceLabel($userAgent),
            'created' => self::now($now),
            'last_used' => self::now($now),
            'expires' => $now + self::DEVICE_LIFETIME,
        ];

        return ['user' => $this->save($user, ['devices' => $devices]), 'cookie' => $id . '.' . $secret, 'id' => $id];
    }

    /**
     * The id of the trusted device a device cookie names for this account (not expired, not
     * revoked), or null. Its `last_used` is updated.
     */
    public function trustedDevice(User $user, ?string $cookie): ?string
    {
        if ($cookie === null || preg_match('/^([0-9a-f]{16})\.([A-Za-z0-9_-]{43})$/', $cookie, $m) !== 1) {
            return null;
        }
        $now = ($this->clock)();
        $devices = $user->security['devices'] ?? [];
        foreach ($devices as $i => $device) {
            if ($device['id'] === $m[1] && hash_equals($device['hash'], hash('sha256', $m[2])) && $device['expires'] > $now) {
                $devices[$i]['last_used'] = self::now($now);
                $this->save($user, ['devices' => $devices]);

                return $device['id'];
            }
        }

        return null;
    }

    /** One trusted device revoked, or all of them when $id is null */
    public function revokeDevices(User $user, ?string $id = null): User
    {
        $devices = $id === null ? [] : array_values(array_filter(
            $user->security['devices'] ?? [],
            static fn (array $d): bool => $d['id'] !== $id,
        ));

        return $this->save($user, ['devices' => $devices]);
    }

    /** Every session cookie of the account issued before now refused (sign out everywhere) */
    public function endSessions(User $user): User
    {
        return $this->save($user, ['sessions_after' => ($this->clock)()]);
    }

    /** A short, readable name for a browser: "Firefox on Windows", never the whole user agent */
    public static function deviceLabel(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'Chromium/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => '',
        };

        return $os !== '' ? $browser . ' · ' . $os : $browser;
    }

    /** What a typed recovery code is compared as: lower case, no spaces or dashes */
    public static function recoveryHash(string $code): string
    {
        return hash('sha256', strtolower((string) preg_replace('/[\s-]+/', '', $code)));
    }

    /** @return array{0: list<string>, 1: list<string>} the codes as shown, and their hashes */
    private static function recoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789'; // no 0/o, 1/l/i
        $codes = [];
        $hashes = [];
        for ($n = 0; $n < self::RECOVERY_CODES; $n++) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
            }
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
            $hashes[] = self::recoveryHash($code);
        }

        return [$codes, $hashes];
    }

    /** @param array<string, mixed> $changes a null value removes the key */
    private function save(User $user, array $changes): User
    {
        $security = $user->security;
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($security[$key]);
            } else {
                $security[$key] = $value;
            }
        }

        return $this->users->save($user->with(security: SecurityRecord::clean($security)));
    }

    private function key(): string
    {
        if (trim($this->sessionSecret) === '') {
            throw new RuntimeException('No session secret: two-factor secrets cannot be encrypted');
        }

        return hash_hkdf('sha256', $this->sessionSecret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'reporion:totp-secret');
    }

    private function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    /** Null when the value cannot be opened (another session secret): fails closed */
    private function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        try {
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());
        } catch (SodiumException) {
            return null;
        }

        return $plain === false ? null : $plain;
    }

    private static function now(int $time): string
    {
        return (new DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i:sP');
    }
}
