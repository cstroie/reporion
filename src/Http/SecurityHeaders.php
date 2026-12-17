<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Http;

/**
 * Security headers on every response the app sends (docs/compliance-analysis.md S5), added by
 * Kernel::handle() so they hold behind any web server, not only the lighttpd configuration
 * of docs/deploy-lighttpd.md:
 *
 * - `Content-Security-Policy`: no plugins (`object-src 'none'`), no `<base>` from elsewhere,
 *   framed only by this site (the print preview frames its own sheet). Scripts are not
 *   restricted yet: several templates still carry an inline script.
 * - `Permissions-Policy`: no camera, microphone, geolocation, payment or USB; nothing uses them.
 * - `Strict-Transport-Security` (a year, this host only) on a request that came over https.
 * - `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
 *
 * The content policy goes on HTML pages only: on a PDF itself `object-src 'none'` would stop the
 * browser's own PDF viewer. A header the response already set is left as it is (a library
 * original's sandbox policy, the OAuth consent page's `frame-ancestors 'none'`).
 */
final class SecurityHeaders
{
    public const CSP = "object-src 'none'; base-uri 'self'; frame-ancestors 'self'";
    public const PERMISSIONS = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';
    public const HSTS = 'max-age=31536000';

    public static function apply(Response $response, Request $request): Response
    {
        $present = array_change_key_case($response->headers, CASE_LOWER);
        $headers = [
            'Permissions-Policy' => self::PERMISSIONS,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
        ];
        if (str_starts_with(strtolower($present['content-type'] ?? ''), 'text/html')) {
            $headers['Content-Security-Policy'] = self::CSP;
        }
        if ($request->secure) {
            $headers['Strict-Transport-Security'] = self::HSTS;
        }
        foreach ($headers as $name => $value) {
            if (!isset($present[strtolower($name)])) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}
