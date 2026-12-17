<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\Totp;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Kernel;

/**
 * D69: /profile/2fa, the account's own two-step sign-in, and the session epoch it and a
 * password change move.
 */
final class TwoFactorProfileTest extends HttpTestCase
{
    private string $cookie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        $this->cookie = $this->sessionFrom($this->handle(new Request('POST', '/login', body: 'username=owner&password=correct-horse')));
    }

    private function handle(Request $request): Response
    {
        return Kernel::boot($this->config)->handle($request);
    }

    private function sessionFrom(Response $response): string
    {
        foreach ($response->cookies() as $line) {
            if (str_starts_with($line, 'reporion=')) {
                return rawurldecode(explode(';', substr($line, 9), 2)[0]);
            }
        }
        self::fail('no session cookie');
    }

    private function post(string $path, string $body = '', ?string $cookie = null): Response
    {
        return $this->handle(new Request('POST', $path, cookies: ['reporion' => $cookie ?? $this->cookie], body: $body));
    }

    private function get(string $path, ?string $cookie = null): Response
    {
        return $this->handle(new Request('GET', $path, cookies: ['reporion' => $cookie ?? $this->cookie]));
    }

    /** Sets up two-step sign-in through the screens; returns the secret */
    private function enroll(): string
    {
        self::assertSame(302, $this->post('/profile/2fa/setup')->status);
        $page = $this->get('/profile/2fa');
        self::assertSame(1, preg_match('/data-otpauth="otpauth:\/\/totp\/[^"]*secret=([A-Z2-7]+)/', $page->body, $m));
        $secret = $m[1];
        // the previous step: the current one stays unused for what follows
        $done = $this->post('/profile/2fa/confirm', 'code=' . Totp::code($secret, Totp::step(time()) - 1));
        self::assertSame(200, $done->status);
        self::assertStringContainsString('id="recovery-codes"', $done->body);

        return $secret;
    }

    public function testTheProfileLinksToTwoStepSignIn(): void
    {
        $profile = $this->get('/profile');

        self::assertStringContainsString('href="/profile/2fa"', $profile->body);
        self::assertStringContainsString('the password alone', $profile->body);
    }

    public function testAnonymousCallersGetNothing(): void
    {
        self::assertSame(404, $this->handle(new Request('GET', '/profile/2fa'))->status);
        self::assertSame(404, $this->handle(new Request('POST', '/profile/2fa/setup'))->status);
    }

    public function testSettingUpShowsAQrCodeAndNeedsACode(): void
    {
        $this->post('/profile/2fa/setup');
        $page = $this->get('/profile/2fa');
        self::assertStringContainsString('data-otpauth="otpauth://totp/', $page->body);
        self::assertStringContainsString('qrcode.js', $page->body);

        $wrong = $this->post('/profile/2fa/confirm', 'code=000000');
        self::assertSame(422, $wrong->status);

        $this->enroll();
        $user = (new FlatFileUserStore($this->dataRoot))->find('owner');
        self::assertArrayHasKey('secret', $user?->security ?? []);
        // the secret is shown no more
        self::assertStringNotContainsString('data-otpauth', $this->get('/profile/2fa')->body);
    }

    public function testTurningOffNeedsThePasswordAndACode(): void
    {
        $secret = $this->enroll();
        $code = Totp::code($secret, Totp::step(time()));
        sleep(1); // this session issued in an earlier second than the turn-off

        self::assertSame(422, $this->post('/profile/2fa/disable', 'password=wrong&code=' . $code)->status);
        $off = $this->post('/profile/2fa/disable', 'password=correct-horse&code=' . $code);
        self::assertSame('/profile/2fa?done=off', $off->headers['Location']);

        // other sessions ended (this one, issued before), the new cookie works
        self::assertSame(404, $this->get('/profile/2fa')->status);
        self::assertSame(200, $this->get('/profile/2fa', $this->sessionFrom($off))->status);
        self::assertArrayNotHasKey('secret', (new FlatFileUserStore($this->dataRoot))->find('owner')?->security ?? []);
    }

    public function testNewRecoveryCodesNeedACode(): void
    {
        $secret = $this->enroll();

        self::assertSame(422, $this->post('/profile/2fa/recovery', 'code=000000')->status);
        $new = $this->post('/profile/2fa/recovery', 'code=' . Totp::code($secret, Totp::step(time())));
        self::assertSame(200, $new->status);
        self::assertSame(10, preg_match_all('/<li>[a-z2-9]{5}-[a-z2-9]{5}<\/li>/', $new->body));
    }

    public function testSigningOutEverywhereEndsOtherSessions(): void
    {
        sleep(1); // a session issued in an earlier second than the sign-out
        $other = $this->sessionFrom($this->handle(new Request('POST', '/login', body: 'username=owner&password=correct-horse')));
        sleep(1);
        $end = $this->post('/profile/sessions/end');

        self::assertSame(404, $this->get('/profile', $other)->status);
        self::assertSame(200, $this->get('/profile', $this->sessionFrom($end))->status);
    }

    public function testChangingThePasswordEndsOtherSessions(): void
    {
        sleep(1);
        $change = $this->post('/profile/password', 'current=correct-horse&new=a-new-long-password&repeat=a-new-long-password');

        self::assertSame(302, $change->status);
        self::assertSame(404, $this->get('/profile')->status);
        self::assertSame(200, $this->get('/profile', $this->sessionFrom($change))->status);
    }
}
