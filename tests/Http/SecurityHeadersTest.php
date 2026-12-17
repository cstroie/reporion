<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use PHPUnit\Framework\TestCase;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\SecurityHeaders;

/** Every response carries the security headers; a header already set is kept (S5) */
final class SecurityHeadersTest extends TestCase
{
    public function testThePolicyHeadersAreAdded(): void
    {
        $response = SecurityHeaders::apply(Response::html('x'), new Request('GET', '/'));

        self::assertSame(SecurityHeaders::CSP, $response->headers['Content-Security-Policy']);
        self::assertSame(SecurityHeaders::PERMISSIONS, $response->headers['Permissions-Policy']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        self::assertSame('same-origin', $response->headers['Referrer-Policy']);
        self::assertArrayNotHasKey('Strict-Transport-Security', $response->headers, 'no HSTS over plain http');
    }

    public function testHstsOnlyOverHttps(): void
    {
        $response = SecurityHeaders::apply(Response::html('x'), new Request('GET', '/', secure: true));

        self::assertSame(SecurityHeaders::HSTS, $response->headers['Strict-Transport-Security']);
    }

    public function testAPdfGetsNoContentPolicy(): void
    {
        $pdf = new Response(200, '%PDF', ['Content-Type' => 'application/pdf']);

        $response = SecurityHeaders::apply($pdf, new Request('GET', '/'));

        self::assertArrayNotHasKey('Content-Security-Policy', $response->headers);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
    }

    public function testAResponsesOwnPolicyIsKept(): void
    {
        $own = Response::html('x')->withHeader('Content-Security-Policy', "sandbox; default-src 'none'");

        $response = SecurityHeaders::apply($own, new Request('GET', '/'));

        self::assertSame("sandbox; default-src 'none'", $response->headers['Content-Security-Policy']);
    }
}
