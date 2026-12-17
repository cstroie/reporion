<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use PHPUnit\Framework\TestCase;
use Reporion\Http\Request;
use Reporion\Http\SameOrigin;

final class SameOriginTest extends TestCase
{
    private static function post(string $path = '/profile/password', string $origin = '', string $referer = '', string $host = 'wiki.example.ro', string $authorization = '', array $cookies = ['reporion' => 'x']): Request
    {
        return new Request('POST', $path, cookies: $cookies, host: $host, origin: $origin, referer: $referer, authorization: $authorization);
    }

    public function testSafeMethodsAlwaysPass(): void
    {
        self::assertTrue(SameOrigin::allows(new Request('GET', '/x', host: 'wiki.example.ro', origin: 'https://evil.example')));
    }

    public function testSameOriginPassesAndAnotherSiteIsRefused(): void
    {
        self::assertTrue(SameOrigin::allows(self::post(origin: 'https://wiki.example.ro')));
        self::assertTrue(SameOrigin::allows(self::post(origin: 'https://WIKI.example.ro:443')));
        self::assertFalse(SameOrigin::allows(self::post(origin: 'https://evil.example')));
        self::assertFalse(SameOrigin::allows(self::post(origin: 'https://wiki.example.ro.evil.example')));
        self::assertFalse(SameOrigin::allows(self::post(origin: 'https://wiki.example.ro:8443')));
        self::assertFalse(SameOrigin::allows(self::post(origin: 'null')));
    }

    public function testRefererIsUsedWithoutOrigin(): void
    {
        self::assertTrue(SameOrigin::allows(self::post(referer: 'https://wiki.example.ro/reporion/profile')));
        self::assertFalse(SameOrigin::allows(self::post(referer: 'https://evil.example/page')));
    }

    public function testNeitherHeaderPasses(): void
    {
        self::assertTrue(SameOrigin::allows(self::post()));
    }

    public function testTheBaseUrlCountsAsThisSite(): void
    {
        self::assertTrue(SameOrigin::allows(self::post(origin: 'https://public.example.ro', host: '127.0.0.1:8080'), 'https://public.example.ro/reporion'));
    }

    public function testBearerOnlyRequestsAndOAuthEndpointsAreExempt(): void
    {
        self::assertTrue(SameOrigin::allows(self::post('/api/v1/pages', origin: 'https://evil.example', authorization: 'Bearer rpn_x', cookies: [])));
        // a bearer header beside the session cookie is still a browser: checked
        self::assertFalse(SameOrigin::allows(self::post('/api/v1/pages', origin: 'https://evil.example', authorization: 'Bearer rpn_x')));
        self::assertTrue(SameOrigin::allows(self::post('/oauth/token', origin: 'https://claude.ai')));
    }
}
