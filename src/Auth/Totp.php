<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Auth;

use InvalidArgumentException;

/**
 * RFC 6238 time-based one-time passwords (D69): HMAC-SHA1, 6 digits, a 30 s step, the code of
 * the step before and after accepted too (a phone clock a little off). What Google
 * Authenticator, Aegis, FreeOTP and the rest scan from an `otpauth://` URI. Pure functions, no
 * state: the account's last accepted step (replay) is the caller's (Auth\TwoFactor).
 */
final class Totp
{
    public const DIGITS = 6;
    public const PERIOD = 30;
    /** Steps accepted either side of now */
    public const DRIFT = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A fresh secret: 20 random bytes (160 bits, RFC 4226's recommendation), base32 */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** The time step a Unix time falls in */
    public static function step(int $time): int
    {
        return intdiv($time, self::PERIOD);
    }

    /** The code for one time step of a base32 secret */
    public static function code(string $secret, int $step, string $algo = 'sha1', int $digits = self::DIGITS): string
    {
        $key = self::base32Decode($secret);
        $counter = pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF);
        $hash = hash_hmac($algo, $counter, $key, true);
        $offset = \ord($hash[\strlen($hash) - 1]) & 0x0F;
        $binary = ((\ord($hash[$offset]) & 0x7F) << 24)
            | (\ord($hash[$offset + 1]) << 16)
            | (\ord($hash[$offset + 2]) << 8)
            | \ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The step a code matches within the drift window around $time, later than $lastStep (a
     * code is good once), or null. Every candidate is compared (constant work), with hash_equals.
     */
    public static function verify(string $secret, string $code, int $time, ?int $lastStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{' . self::DIGITS . '}$/', $code) !== 1) {
            return null;
        }

        $now = self::step($time);
        $matched = null;
        for ($step = $now - self::DRIFT; $step <= $now + self::DRIFT; $step++) {
            if (hash_equals(self::code($secret, $step), $code) && ($lastStep === null || $step > $lastStep)) {
                $matched ??= $step;
            }
        }

        return $matched;
    }

    /** The `otpauth://` URI an authenticator app scans */
    public static function uri(string $issuer, string $account, string $secret): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);

        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(\ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $bytes === '' ? '' : $out;
    }

    /** Lenient on what people type: case, spaces, dashes and `=` padding are ignored */
    public static function base32Decode(string $text): string
    {
        $text = strtoupper((string) preg_replace('/[\s=-]+/', '', $text));
        if ($text === '' || strspn($text, self::ALPHABET) !== \strlen($text)) {
            throw new InvalidArgumentException('Invalid base32 secret');
        }
        $bits = '';
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (\strlen($chunk) === 8) {
                $out .= \chr((int) bindec($chunk));
            }
        }

        return $out;
    }
}
