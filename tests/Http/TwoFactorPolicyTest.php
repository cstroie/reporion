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

/** D69: `auth.require_2fa`, and an owner's reset of someone's two-step sign-in */
final class TwoFactorPolicyTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        (new FlatFileUserStore($this->dataRoot))->create('ana', password_hash('ana-password', PASSWORD_ARGON2ID), false);
    }

    private function handle(Request $request): Response
    {
        return Kernel::boot($this->config)->handle($request);
    }

    private function signIn(string $user, string $password): string
    {
        foreach ($this->handle(new Request('POST', '/login', body: "username={$user}&password={$password}"))->cookies() as $line) {
            if (str_starts_with($line, 'reporion=')) {
                return rawurldecode(explode(';', substr($line, 9), 2)[0]);
            }
        }
        self::fail('no session');
    }

    private function enable(string $username): void
    {
        $users = new FlatFileUserStore($this->dataRoot);
        $twoFactor = new TwoFactor($users, 'test-secret');
        $user = $users->find($username);
        self::assertNotNull($user);
        $secret = $twoFactor->startEnrollment($user)['secret'];
        $user = $users->find($username);
        self::assertNotNull($user);
        self::assertNotNull($twoFactor->confirmEnrollment($user, Totp::code($secret, Totp::step(time()))));
    }

    public function testOffByDefault(): void
    {
        $cookie = $this->signIn('owner', 'correct-horse');

        self::assertSame(200, $this->handle(new Request('GET', '/profile', cookies: ['reporion' => $cookie]))->status);
    }

    public function testACoveredAccountWithoutItReachesOnlyTheSetUp(): void
    {
        $this->config['auth']['require_2fa'] = 'owners';
        $owner = $this->signIn('owner', 'correct-horse');

        self::assertSame('/profile/2fa', $this->handle(new Request('GET', '/profile', cookies: ['reporion' => $owner]))->headers['Location'] ?? null);
        self::assertSame(200, $this->handle(new Request('GET', '/profile/2fa', cookies: ['reporion' => $owner]))->status);
        self::assertStringContainsString('asks your account', $this->handle(new Request('GET', '/profile/2fa', cookies: ['reporion' => $owner]))->body);
        $api = $this->handle(new Request('GET', '/api/v1/pages', cookies: ['reporion' => $owner]));
        self::assertSame(403, $api->status);
        self::assertStringContainsString('mfa_setup_required', $api->body);

        // an account the policy does not cover is not held up
        $ana = $this->signIn('ana', 'ana-password');
        self::assertSame(200, $this->handle(new Request('GET', '/profile', cookies: ['reporion' => $ana]))->status);

        // once set up, through
        $this->enable('owner');
        self::assertSame(200, $this->handle(new Request('GET', '/profile', cookies: ['reporion' => $owner]))->status);
    }

    public function testAllCoversEveryAccount(): void
    {
        $this->config['auth']['require_2fa'] = 'all';
        $ana = $this->signIn('ana', 'ana-password');

        self::assertSame('/profile/2fa', $this->handle(new Request('GET', '/', cookies: ['reporion' => $ana]))->headers['Location'] ?? null);
    }

    public function testAnOwnerResetsSomeonesTwoStepSignIn(): void
    {
        $this->enable('ana');
        $owner = $this->signIn('owner', 'correct-horse');
        $page = $this->handle(new Request('GET', '/admin/users/ana', cookies: ['reporion' => $owner]));
        self::assertStringContainsString('/admin/users/ana/2fa-reset', $page->body);
        self::assertStringContainsString('2FA', $this->handle(new Request('GET', '/admin/users', cookies: ['reporion' => $owner]))->body);

        $reset = $this->handle(new Request('POST', '/admin/users/ana/2fa-reset', cookies: ['reporion' => $owner]));
        self::assertSame('/admin/users/ana?mfa=reset', $reset->headers['Location']);
        self::assertArrayNotHasKey('secret', (new FlatFileUserStore($this->dataRoot))->find('ana')?->security ?? []);
    }

    public function testOnlyAnOwnerMayReset(): void
    {
        $this->enable('owner');
        $users = new FlatFileUserStore($this->dataRoot);
        $session = new \Reporion\Http\Session('test-secret', 'reporion', 3600, $users);
        $ana = $session->issue('ana');

        self::assertSame(404, $this->handle(new Request('POST', '/admin/users/owner/2fa-reset', cookies: ['reporion' => $ana]))->status);
        self::assertArrayHasKey('secret', $users->find('owner')?->security ?? []);
    }

    public function testAnApiTokenIsNotHeld(): void
    {
        $this->config['auth']['require_2fa'] = 'all';
        $users = new FlatFileUserStore($this->dataRoot);
        $owner = $users->find('owner');
        self::assertNotNull($owner);
        [, $token] = (new \Reporion\Auth\ApiTokens($users))->create($owner, 'script', 'read');

        $response = $this->handle(new Request('GET', '/api/v1/pages', authorization: 'Bearer ' . $token));
        self::assertSame(200, $response->status);
    }
}
