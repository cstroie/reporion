<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Support;

use Normalizer;

/**
 * D11: patient_key = sha256(cnp) when known, else a weak fallback hash of
 * the diacritic-folded name plus birth year plus sex. Never the name itself
 * only these hashes are allowed into the index or the audit log.
 *
 * keyed() (amended 2026-12-17): what the index stores and matches is that
 * hash wrapped in an HMAC under a key derived from the instance's session
 * secret, `k1:<hex>`, so a copied index.sqlite cannot be matched against a
 * list of CNPs (a CNP has few enough values to try them all). Wrapping the
 * plain hash, not the CNP, keeps the `patient.key` overrides already written
 * into reports (a plain hash) matching their source; nothing on disk changes.
 * A new session secret means `index:rebuild`.
 */
final class PatientKey
{
    public static function strong(?string $cnp): ?string
    {
        $cnp = trim((string) $cnp);

        return $cnp === '' ? null : hash('sha256', $cnp);
    }

    public static function weak(string $name, ?int $born, ?string $sex): string
    {
        $bornPart = $born !== null ? (string) $born : '';
        $sexPart = $sex !== null ? mb_strtolower($sex) : '';

        return hash('sha256', self::normalizeName($name) . '|' . $bornPart . '|' . $sexPart);
    }

    public const KEYED = 'k1:';

    /**
     * A frontmatter `patient` block's two plain keys, as the index row has
     * them (before keyed()): the strong one is the `patient.key` override
     * when set (a confirmed merge), else sha256 of the CNP
     *
     * @param array<mixed> $patient
     *
     * @return array{strong: ?string, weak: ?string}
     */
    public static function ofPatient(array $patient): array
    {
        return [
            'strong' => isset($patient['key']) && $patient['key'] !== ''
                ? (string) $patient['key']
                : self::strong(isset($patient['cnp']) ? (string) $patient['cnp'] : null),
            'weak' => isset($patient['name']) && $patient['name'] !== ''
                ? self::weak((string) $patient['name'], isset($patient['born']) ? (int) $patient['born'] : null, isset($patient['sex']) ? (string) $patient['sex'] : null)
                : null,
        ];
    }

    /**
     * $hash (strong(), weak() or a `patient.key` override) as the index holds
     * it; idempotent: a value already keyed is returned as it is. With no
     * secret the plain hash (tests, an instance without one).
     */
    public static function keyed(string $hash, string $secret): string
    {
        if ($secret === '' || $hash === '' || str_starts_with($hash, self::KEYED)) {
            return $hash;
        }

        return self::KEYED . hash_hmac('sha256', $hash, hash_hkdf('sha256', $secret, 32, 'reporion:patient-key'));
    }

    private static function normalizeName(string $name): string
    {
        $folded = Normalizer::normalize($name, Normalizer::FORM_D) ?: $name;
        $stripped = preg_replace('/\p{Mn}+/u', '', $folded) ?? $folded;
        $lower = mb_strtolower($stripped);

        return preg_replace('/\s+/', ' ', trim($lower)) ?? $lower;
    }
}
