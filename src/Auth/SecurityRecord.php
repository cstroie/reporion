<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Auth;

/**
 * The `security` field of an account record (D69), each key typed; a malformed part is dropped,
 * never a reason to refuse the whole account. An expired trusted device is dropped too, so the
 * list cleans itself on the next save.
 *
 * - `secret`, `pending`: the TOTP secret in use and one being enrolled, encrypted (Auth\TwoFactor)
 * - `enabled`: when two-factor sign-in was turned on; `last_step`: the last TOTP step accepted
 * - `recovery`: sha256 of each unused recovery code
 * - `devices`: trusted devices, `{id, hash, label, created, last_used, expires}` (hash: sha256 of
 *   the device cookie's secret, `expires`: a Unix time)
 * - `sessions_after`: a Unix time; a session cookie issued before it is refused (Http\Session)
 */
final class SecurityRecord
{
    /** @return array<string, mixed> */
    public static function clean(mixed $raw): array
    {
        $raw = \is_array($raw) ? $raw : [];
        $out = [];
        foreach (['secret', 'pending', 'enabled'] as $key) {
            if (\is_string($raw[$key] ?? null) && $raw[$key] !== '') {
                $out[$key] = $raw[$key];
            }
        }
        foreach (['last_step', 'sessions_after'] as $key) {
            if (\is_int($raw[$key] ?? null) && $raw[$key] > 0) {
                $out[$key] = $raw[$key];
            }
        }
        $recovery = [];
        foreach (\is_array($raw['recovery'] ?? null) ? $raw['recovery'] : [] as $hash) {
            if (\is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1) {
                $recovery[] = $hash;
            }
        }
        if ($recovery !== []) {
            $out['recovery'] = array_values(array_unique($recovery));
        }
        $devices = [];
        $now = time();
        foreach (\is_array($raw['devices'] ?? null) ? $raw['devices'] : [] as $d) {
            if (!\is_array($d) || !\is_string($d['id'] ?? null) || preg_match('/^[0-9a-f]{16}$/', $d['id']) !== 1
                || !\is_string($d['hash'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $d['hash']) !== 1
                || !\is_int($d['expires'] ?? null) || $d['expires'] <= $now) {
                continue;
            }
            $devices[] = [
                'id' => $d['id'],
                'hash' => $d['hash'],
                'label' => \is_string($d['label'] ?? null) ? mb_substr($d['label'], 0, 80) : '',
                'created' => \is_string($d['created'] ?? null) ? $d['created'] : '',
                'last_used' => \is_string($d['last_used'] ?? null) ? $d['last_used'] : null,
                'expires' => $d['expires'],
            ];
        }
        if ($devices !== []) {
            $out['devices'] = $devices;
        }

        return $out;
    }
}
