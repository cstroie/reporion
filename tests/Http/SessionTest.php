<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use PHPUnit\Framework\TestCase;
use Reporion\Auth\User;
use Reporion\Exception\SessionSecretMissingException;
use Reporion\Http\Request;
use Reporion\Http\Session;

final class SessionTest extends TestCase
{
    public function testAnIssuedCookieResolvesToItsPrincipal(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', false, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users);
        $cookie = $session->issue('alice');

        $request = new Request('GET', '/x', cookies: ['reporion' => $cookie]);

        self::assertSame('alice', $session->principal($request)?->username);
    }

    public function testAnOwnerAccountIsRecognisedAsOwner(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('root', 'x', true, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users);
        $cookie = $session->issue('root');

        self::assertTrue($session->isOwner(new Request('GET', '/x', cookies: ['reporion' => $cookie])));
    }

    public function testANonOwnerAccountIsNotRecognisedAsOwner(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', false, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users);
        $cookie = $session->issue('alice');

        self::assertFalse($session->isOwner(new Request('GET', '/x', cookies: ['reporion' => $cookie])));
    }

    public function testNoCookieIsAnonymous(): void
    {
        $session = new Session('secret', 'reporion', 3600, new InMemoryUserStore());

        self::assertNull($session->principal(new Request('GET', '/x')));
        self::assertFalse($session->isOwner(new Request('GET', '/x')));
    }

    public function testTamperedCookieIsRejected(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', true, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users);
        $cookie = $session->issue('alice');
        $tampered = substr($cookie, 0, -1) . (str_ends_with($cookie, 'A') ? 'B' : 'A');

        $request = new Request('GET', '/x', cookies: ['reporion' => $tampered]);

        self::assertNull($session->principal($request));
    }

    public function testCookieSignedWithADifferentSecretIsRejected(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', true, [], true, 'now', 'now'));
        $cookie = (new Session('secret-one', 'reporion', 3600, $users))->issue('alice');
        $session = new Session('secret-two', 'reporion', 3600, $users);

        self::assertNull($session->principal(new Request('GET', '/x', cookies: ['reporion' => $cookie])));
    }

    /**
     * An empty session_secret (the conf/local.php.example default) is a key
     * everyone knows: a cookie forged with it must not sign anyone in, and
     * none is ever issued.
     */
    public function testAnEmptySecretVerifiesNoCookieAndIssuesNone(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', true, [], true, 'now', 'now'));
        $payload = rtrim(strtr(base64_encode((string) json_encode(['username' => 'alice', 'exp' => time() + 3600])), '+/', '-_'), '=');
        $forged = $payload . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, '', true)), '+/', '-_'), '=');

        foreach (['', '  '] as $secret) {
            $session = new Session($secret, 'reporion', 3600, $users);
            self::assertNull($session->principal(new Request('GET', '/x', cookies: ['reporion' => $forged])));

            try {
                $session->issue('alice');
                self::fail('issue() signed a cookie with an empty secret');
            } catch (SessionSecretMissingException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testExpiredCookieIsRejected(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', true, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', -1, $users);
        $cookie = $session->issue('alice');

        self::assertNull($session->principal(new Request('GET', '/x', cookies: ['reporion' => $cookie])));
    }

    /**
     * A deleted account must stop authenticating immediately, even though
     * its cookie is still validly signed and unexpired: otherwise
     * removing someone's access does nothing until their 30-day cookie
     * happens to expire on its own.
     */
    public function testCookieForAnUnknownUsernameIsRejected(): void
    {
        $session = new Session('secret', 'reporion', 3600, new InMemoryUserStore());
        $cookie = $session->issue('nobody');

        self::assertNull($session->principal(new Request('GET', '/x', cookies: ['reporion' => $cookie])));
    }

    /**
     * Same durability requirement (D35) as the unknown-username case, but
     * for an account that still exists and was explicitly deactivated
     * rather than deleted.
     */
    public function testCookieForADeactivatedAccountIsRejected(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', false, [], false, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users);
        $cookie = $session->issue('alice');

        self::assertNull($session->principal(new Request('GET', '/x', cookies: ['reporion' => $cookie])));
    }

    public function testLoginCookieHeaderIsHttpOnlyAndSameSiteLax(): void
    {
        $header = (new Session('secret', 'reporion', 3600, new InMemoryUserStore()))->loginCookieHeader('alice');

        self::assertStringContainsString('reporion=', $header);
        self::assertStringContainsString('HttpOnly', $header);
        self::assertStringContainsString('SameSite=Lax', $header);
        self::assertStringNotContainsString('Max-Age', $header);
        self::assertStringNotContainsString('Expires', $header);
    }

    public function testLoginCookieHeaderValueIsRecognisedOnceParsedBack(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', false, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users);
        $header = $session->loginCookieHeader('alice');

        // Same parsing shape $_COOKIE would produce: "name=value; attr; attr".
        [$pair] = explode(';', $header, 2);
        [, $value] = explode('=', $pair, 2);

        $request = new Request('GET', '/x', cookies: ['reporion' => rawurldecode($value)]);

        self::assertSame('alice', $session->principal($request)?->username);
    }

    public function testLogoutCookieHeaderClearsIt(): void
    {
        $header = (new Session('secret', 'reporion', 3600, new InMemoryUserStore()))->logoutCookieHeader();

        self::assertStringContainsString('reporion=;', $header);
        self::assertStringContainsString('Max-Age=0', $header);
    }

    public function testARememberedSignInIsAPersistentCookie(): void
    {
        $session = new Session('secret', 'reporion', 3600, new InMemoryUserStore(), rememberSeconds: 2592000);

        self::assertStringContainsString('; Max-Age=2592000', $session->loginCookieHeader('alice', true, true));
        self::assertStringNotContainsString('Max-Age', $session->loginCookieHeader('alice', true));
    }

    public function testARememberedCookieOutlivesTheSessionLifetime(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', false, [], true, 'now', 'now'));
        $session = new Session('secret', 'reporion', 3600, $users, rememberSeconds: 2592000);
        $payload = json_decode((string) base64_decode(strtr(explode('.', $session->issue('alice', true))[0], '-_', '+/')), true);

        self::assertTrue($payload['rem']);
        self::assertGreaterThan(time() + 2592000 - 60, $payload['exp']);
    }

    public function testARememberedCookiePastHalfItsLifeIsRenewed(): void
    {
        $users = new InMemoryUserStore();
        $users->put(new User('alice', 'x', false, [], true, 'now', 'now'));
        $short = new Session('secret', 'reporion', 3600, $users, rememberSeconds: 100);
        $long = new Session('secret', 'reporion', 3600, $users, rememberSeconds: 1000);

        $fresh = new Request('GET', '/x', cookies: ['reporion' => $long->issue('alice', true)]);
        self::assertNull($long->renewCookieHeader($fresh));

        $aging = new Request('GET', '/x', cookies: ['reporion' => $short->issue('alice', true)]);
        self::assertStringContainsString('; Max-Age=1000', (string) $long->renewCookieHeader($aging));

        $plain = new Request('GET', '/x', cookies: ['reporion' => $short->issue('alice')]);
        self::assertNull($long->renewCookieHeader($plain));
    }
}
