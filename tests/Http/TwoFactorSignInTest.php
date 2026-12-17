<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\Totp;
use Reporion\Auth\TwoFactor;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Kernel;

/**
 * D69: sign-in of an account with two-factor sign-in, end to end through the Kernel: the
 * password step alone never gives a session, on the form or on the notes app's JSON sign-in.
 */
final class TwoFactorSignInTest extends HttpTestCase
{
    private string $secret;
    /** @var list<string> */
    private array $recovery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        $users = new FlatFileUserStore($this->dataRoot);
        $twoFactor = new TwoFactor($users, 'test-secret');
        $owner = $users->find('owner');
        self::assertNotNull($owner);
        $this->secret = $twoFactor->startEnrollment($owner)['secret'];
        $owner = $users->find('owner');
        self::assertNotNull($owner);
        // enrolled with the previous step, so the current one is still unused for the tests
        $done = $twoFactor->confirmEnrollment($owner, Totp::code($this->secret, Totp::step(time()) - 1));
        self::assertNotNull($done);
        $this->recovery = $done['codes'];
    }

    private function handle(Request $request): Response
    {
        return Kernel::boot($this->config)->handle($request);
    }

    /** @return array<string, string> cookie name => value, of every Set-Cookie of $response */
    private static function cookies(Response $response): array
    {
        $out = [];
        foreach ($response->cookies() as $line) {
            [$pair] = explode(';', $line, 2);
            [$name, $value] = explode('=', $pair, 2);
            $out[$name] = rawurldecode($value);
        }

        return $out;
    }

    private function passwordStep(array $cookies = []): Response
    {
        return $this->handle(new Request('POST', '/login', cookies: $cookies, body: 'username=owner&password=correct-horse&next=%2Fprofile', remoteAddr: '10.0.0.1'));
    }

    private function signedIn(string $session): bool
    {
        return $this->handle(new Request('GET', '/profile', cookies: ['reporion' => $session]))->status === 200;
    }

    public function testThePasswordAloneGivesOnlyAPendingStep(): void
    {
        $response = $this->passwordStep();
        $cookies = self::cookies($response);

        self::assertSame(302, $response->status);
        self::assertSame('/login/2fa?next=%2Fprofile', $response->headers['Location']);
        self::assertArrayNotHasKey('reporion', $cookies);
        self::assertArrayHasKey('reporion_mfa', $cookies);
        // the pending cookie used as a session is nobody
        self::assertFalse($this->signedIn($cookies['reporion_mfa']));
    }

    public function testTheSecondStepFormNeedsAPendingPasswordStep(): void
    {
        self::assertSame('/login', $this->handle(new Request('GET', '/login/2fa'))->headers['Location']);

        $pending = self::cookies($this->passwordStep())['reporion_mfa'];
        $form = $this->handle(new Request('GET', '/login/2fa', query: ['next' => '/profile'], cookies: ['reporion_mfa' => $pending]));
        self::assertSame(200, $form->status);
        self::assertStringContainsString('autocomplete="one-time-code"', $form->body);
        self::assertStringContainsString('name="trust"', $form->body);
    }

    public function testACorrectCodeSignsIn(): void
    {
        $pending = self::cookies($this->passwordStep())['reporion_mfa'];
        $code = Totp::code($this->secret, Totp::step(time()));
        $response = $this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . $code . '&next=%2Fprofile'));
        $cookies = self::cookies($response);

        self::assertSame(302, $response->status);
        self::assertSame('/profile', $response->headers['Location']);
        self::assertTrue($this->signedIn($cookies['reporion']));
        self::assertSame('', $cookies['reporion_mfa']); // cleared
        self::assertArrayNotHasKey('reporion_device', $cookies);

        // the same code is good once
        $again = $this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . $code));
        self::assertSame(401, $again->status);
    }

    public function testWrongCodesAreThrottledPerAccount(): void
    {
        $pending = self::cookies($this->passwordStep())['reporion_mfa'];
        for ($i = 0; $i < 5; $i++) {
            // from changing addresses: the account's count still adds up
            $wrong = $this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=000000', remoteAddr: '10.0.1.' . $i));
            self::assertContains($wrong->status, [401]);
        }
        $code = Totp::code($this->secret, Totp::step(time()));
        $blocked = $this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . $code, remoteAddr: '10.0.2.1'));

        self::assertSame(429, $blocked->status);
        self::assertArrayNotHasKey('reporion', self::cookies($blocked));
    }

    public function testARecoveryCodeSignsInOnce(): void
    {
        $pending = self::cookies($this->passwordStep())['reporion_mfa'];
        $first = $this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . rawurlencode($this->recovery[0])));
        self::assertTrue($this->signedIn(self::cookies($first)['reporion']));

        $second = $this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . rawurlencode($this->recovery[0])));
        self::assertSame(401, $second->status);
    }

    public function testATrustedBrowserSkipsTheCodeForThirtyDays(): void
    {
        $pending = self::cookies($this->passwordStep())['reporion_mfa'];
        $code = Totp::code($this->secret, Totp::step(time()));
        $cookies = self::cookies($this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . $code . '&trust=1', userAgent: 'Mozilla/5.0 Firefox/140.0')));

        self::assertArrayHasKey('reporion_device', $cookies);
        // without the device cookie: the pending step only
        self::assertArrayNotHasKey('reporion', self::cookies($this->passwordStep()));

        // next sign-in from this browser: straight to a session
        $again = $this->passwordStep(['reporion_device' => $cookies['reporion_device']]);
        self::assertSame('/profile', $again->headers['Location']);
        self::assertTrue($this->signedIn(self::cookies($again)['reporion']));

        // the device cookie alone, without the password, is nothing
        self::assertFalse($this->signedIn($cookies['reporion_device']));
    }

    public function testARevokedDeviceAsksForTheCodeAgain(): void
    {
        $pending = self::cookies($this->passwordStep())['reporion_mfa'];
        $code = Totp::code($this->secret, Totp::step(time()));
        $device = self::cookies($this->handle(new Request('POST', '/login/2fa', cookies: ['reporion_mfa' => $pending], body: 'code=' . $code . '&trust=1')))['reporion_device'];

        $users = new FlatFileUserStore($this->dataRoot);
        $owner = $users->find('owner');
        self::assertNotNull($owner);
        (new TwoFactor($users, 'test-secret'))->revokeDevices($owner);

        $again = $this->passwordStep(['reporion_device' => $device]);
        self::assertStringStartsWith('/login/2fa', $again->headers['Location']);
    }

    public function testTheNotesAppSignInCannotSkipTheSecondStep(): void
    {
        $response = $this->handle(new Request('POST', '/api/v1/session', body: '{"username":"owner","password":"correct-horse","remember":true}'));
        $cookies = self::cookies($response);

        self::assertSame(401, $response->status);
        self::assertStringContainsString('mfa_required', $response->body);
        self::assertArrayNotHasKey('reporion', $cookies);

        $wrong = $this->handle(new Request('POST', '/api/v1/session/2fa', cookies: ['reporion_mfa' => $cookies['reporion_mfa']], body: '{"code":"000000"}'));
        self::assertSame(401, $wrong->status);
        self::assertStringContainsString('invalid_code', $wrong->body);

        $code = Totp::code($this->secret, Totp::step(time()));
        $ok = $this->handle(new Request('POST', '/api/v1/session/2fa', cookies: ['reporion_mfa' => $cookies['reporion_mfa']], body: '{"code":"' . $code . '"}'));
        self::assertSame(200, $ok->status);
        self::assertStringContainsString('"username":"owner"', $ok->body);
        // remembered, as the first step asked
        self::assertStringContainsString('Max-Age=', $ok->cookies()[0]);
        self::assertTrue($this->signedIn(self::cookies($ok)['reporion']));
    }

    public function testTheNotesAppSecondStepWithoutAPasswordStepIsRefused(): void
    {
        $response = $this->handle(new Request('POST', '/api/v1/session/2fa', body: '{"code":"123456"}'));

        self::assertSame(401, $response->status);
        self::assertStringContainsString('not_signed_in', $response->body);
    }

    public function testAnAccountWithoutTwoFactorSignsInAsBefore(): void
    {
        $this->createOwner('plain', 'correct-horse-2');
        $response = $this->handle(new Request('POST', '/login', body: 'username=plain&password=correct-horse-2'));

        self::assertSame('/', $response->headers['Location']);
        self::assertArrayHasKey('reporion', self::cookies($response));
    }
}
