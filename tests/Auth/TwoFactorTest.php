<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Auth;

use PHPUnit\Framework\TestCase;
use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\SecurityRecord;
use Reporion\Auth\Totp;
use Reporion\Auth\TwoFactor;
use Reporion\Auth\User;

final class TwoFactorTest extends TestCase
{
    private string $dataRoot;
    private FlatFileUserStore $users;
    private int $now;
    private TwoFactor $twoFactor;

    protected function setUp(): void
    {
        $this->dataRoot = sys_get_temp_dir() . '/reporion-2fa-test-' . bin2hex(random_bytes(6));
        mkdir($this->dataRoot, 0775, true);
        $this->users = new FlatFileUserStore($this->dataRoot);
        $this->users->create('ana', password_hash('correct horse', PASSWORD_ARGON2ID), false);
        $this->now = time();
        $this->twoFactor = new TwoFactor($this->users, 'test-session-secret', fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dataRoot . '/users/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dataRoot . '/users');
        @rmdir($this->dataRoot);
    }

    private function ana(): User
    {
        $user = $this->users->find('ana');
        self::assertNotNull($user);

        return $user;
    }

    /** @return list<string> the recovery codes */
    private function enroll(): array
    {
        $secret = $this->twoFactor->startEnrollment($this->ana())['secret'];
        $done = $this->twoFactor->confirmEnrollment($this->ana(), Totp::code($secret, Totp::step($this->now)));
        self::assertNotNull($done);

        return $done['codes'];
    }

    private function secret(): string
    {
        // the test knows the pending secret only during enrollment: read it back the same way
        $ref = new \ReflectionMethod(TwoFactor::class, 'decrypt');
        $ref->setAccessible(true);

        return (string) $ref->invoke($this->twoFactor, $this->ana()->security['secret']);
    }

    public function testEnrollmentNeedsACodeFromThePendingSecret(): void
    {
        $secret = $this->twoFactor->startEnrollment($this->ana())['secret'];

        self::assertFalse($this->twoFactor->isEnabled($this->ana()));
        self::assertSame($secret, $this->twoFactor->pendingSecret($this->ana()));
        self::assertNull($this->twoFactor->confirmEnrollment($this->ana(), '000000' === Totp::code($secret, Totp::step($this->now)) ? '111111' : '000000'));

        $done = $this->twoFactor->confirmEnrollment($this->ana(), Totp::code($secret, Totp::step($this->now)));
        self::assertNotNull($done);
        self::assertCount(TwoFactor::RECOVERY_CODES, $done['codes']);
        self::assertTrue($this->twoFactor->isEnabled($this->ana()));
        self::assertArrayNotHasKey('pending', $this->ana()->security);
    }

    public function testTheSecretIsNotStoredInClear(): void
    {
        $secret = $this->twoFactor->startEnrollment($this->ana())['secret'];
        $this->twoFactor->confirmEnrollment($this->ana(), Totp::code($secret, Totp::step($this->now)));

        $raw = (string) file_get_contents($this->dataRoot . '/users/ana.json');
        self::assertStringNotContainsString($secret, $raw);
        self::assertStringContainsString('"security"', $raw);
    }

    public function testAnotherSessionSecretCannotOpenIt(): void
    {
        $this->enroll();
        $other = new TwoFactor($this->users, 'another-secret', fn (): int => $this->now);

        self::assertNull($other->verify($this->ana(), Totp::code($this->secret(), Totp::step($this->now) + 1)));
    }

    public function testACodeSignsInOnceAndNotAgain(): void
    {
        $this->enroll();
        $this->now += 60;
        $code = Totp::code($this->secret(), Totp::step($this->now));

        self::assertSame('totp', $this->twoFactor->verify($this->ana(), $code)['method'] ?? null);
        self::assertNull($this->twoFactor->verify($this->ana(), $code));
    }

    public function testARecoveryCodeWorksOnce(): void
    {
        $codes = $this->enroll();

        self::assertSame('recovery', $this->twoFactor->verify($this->ana(), strtoupper($codes[3]))['method'] ?? null);
        self::assertNull($this->twoFactor->verify($this->ana(), $codes[3]));
        self::assertSame(TwoFactor::RECOVERY_CODES - 1, $this->twoFactor->recoveryLeft($this->ana()));
    }

    public function testRegeneratingVoidsTheOldRecoveryCodes(): void
    {
        $old = $this->enroll();
        $new = $this->twoFactor->regenerateRecovery($this->ana())['codes'];

        self::assertNull($this->twoFactor->verify($this->ana(), $old[0]));
        self::assertNotNull($this->twoFactor->verify($this->ana(), $new[0]));
    }

    public function testATrustedDeviceIsRecognisedUntilRevoked(): void
    {
        $this->enroll();
        $trusted = $this->twoFactor->trustDevice($this->ana(), 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0');

        self::assertSame($trusted['id'], $this->twoFactor->trustedDevice($this->ana(), $trusted['cookie']));
        self::assertSame('Firefox · Linux', $this->ana()->security['devices'][0]['label']);
        self::assertNull($this->twoFactor->trustedDevice($this->ana(), $trusted['id'] . '.' . str_repeat('A', 43)));
        self::assertNull($this->twoFactor->trustedDevice($this->ana(), 'garbage'));

        $this->twoFactor->revokeDevices($this->ana(), $trusted['id']);
        self::assertNull($this->twoFactor->trustedDevice($this->ana(), $trusted['cookie']));
    }

    public function testATrustedDeviceExpiresAfterThirtyDays(): void
    {
        $this->enroll();
        $trusted = $this->twoFactor->trustDevice($this->ana(), 'curl');
        $this->now += TwoFactor::DEVICE_LIFETIME + 1;

        self::assertNull($this->twoFactor->trustedDevice($this->ana(), $trusted['cookie']));
    }

    public function testDisablingClearsEverythingAndEndsSessions(): void
    {
        $this->enroll();
        $this->twoFactor->trustDevice($this->ana(), 'curl');
        $user = $this->twoFactor->disable($this->ana());

        self::assertFalse($this->twoFactor->isEnabled($user));
        self::assertSame(['sessions_after'], array_keys($this->ana()->security));
    }

    public function testCleanDropsMalformedAndExpiredParts(): void
    {
        $clean = SecurityRecord::clean([
            'secret' => 'v1:x',
            'last_step' => 'nope',
            'recovery' => ['short', str_repeat('a', 64)],
            'devices' => [
                ['id' => '0123456789abcdef', 'hash' => str_repeat('b', 64), 'expires' => time() - 1],
                ['id' => '0123456789abcdef', 'hash' => str_repeat('b', 64), 'expires' => time() + 99, 'label' => 'x'],
                ['id' => '../etc', 'hash' => str_repeat('b', 64), 'expires' => time() + 99],
            ],
            'other' => 'dropped',
        ]);

        self::assertSame(['secret', 'recovery', 'devices'], array_keys($clean));
        self::assertCount(1, $clean['recovery']);
        self::assertCount(1, $clean['devices']);
    }
}
