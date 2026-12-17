<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Http;

/**
 * Cross-site request refusal (CSRF, docs/compliance-analysis.md S1): a state-changing request
 * (POST, PUT, PATCH, DELETE) whose Origin, or else Referer, names another site than this one is
 * refused before routing. "This site" is the request's own Host, and `site.base_url` when set
 * (a proxy may rewrite Host). A request with neither header (a script, curl, a privacy setting)
 * passes: browsers send Origin on every cross-site POST, and the session cookie is SameSite=Lax
 * besides. `Origin: null` (a sandboxed frame, a data: page) is refused.
 *
 * Exempt: what other sites legitimately call: /oauth/register and /oauth/token (D56, a
 * client's server), /mcp (bearer only, never a cookie), and any request carrying a bearer
 * token and no session cookie (an API script cannot be ridden by a page).
 */
final class SameOrigin
{
    private const UNSAFE = ['POST', 'PUT', 'PATCH', 'DELETE'];
    private const EXEMPT = ['/oauth/register', '/oauth/token', '/mcp'];

    public static function allows(Request $request, string $baseUrl = '', string $sessionCookie = 'reporion'): bool
    {
        if (!\in_array($request->method, self::UNSAFE, true) || \in_array($request->path, self::EXEMPT, true)) {
            return true;
        }
        if ($request->authorization !== '' && $request->cookie($sessionCookie) === null) {
            return true;
        }
        $claimed = $request->origin !== '' ? $request->origin : $request->referer;
        if ($claimed === '') {
            return true;
        }
        $from = self::authority($claimed);
        if ($from === null) {
            return false; // "null", or not a URL
        }
        $own = array_filter([strtolower(trim($request->host)), self::authority($baseUrl)]);
        if ($own === []) {
            return true; // nothing to compare with (a test request, a CLI)
        }

        return \in_array($from, $own, true);
    }

    /** host[:port] of a URL, lower-cased; the default port of its scheme dropped */
    private static function authority(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!\is_array($parts) || !isset($parts['host'], $parts['scheme'])) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $default = ['http' => 80, 'https' => 443][strtolower($parts['scheme'])] ?? null;

        return strtolower($parts['host']) . ($port !== null && $port !== $default ? ':' . $port : '');
    }
}
