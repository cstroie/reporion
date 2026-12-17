<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Reporion\Audit\AuditLog;
use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\Totp;
use Reporion\Auth\TwoFactor;
use Reporion\Cli\Output;
use Reporion\Cli\UserTwoFactorResetCommand;

final class UserTwoFactorResetCommandTest extends TestCase
{
    private string $dataRoot;

    protected function setUp(): void
    {
        $this->dataRoot = sys_get_temp_dir() . '/reporion-cli-2fa-' . bin2hex(random_bytes(6));
        mkdir($this->dataRoot, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dataRoot));
    }

    /** @return array{int, string} */
    private function run2(array $args, FlatFileUserStore $users, TwoFactor $twoFactor): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $code = (new UserTwoFactorResetCommand($users, $twoFactor, new AuditLog($this->dataRoot . '/audit')))->run($args, new Output($out, $err));
        rewind($out);
        rewind($err);

        return [$code, stream_get_contents($out) . stream_get_contents($err)];
    }

    public function testResetsAnAccountAndAuditsIt(): void
    {
        $users = new FlatFileUserStore($this->dataRoot);
        $users->create('root', password_hash('x', PASSWORD_ARGON2ID), true);
        $twoFactor = new TwoFactor($users, 'secret');
        $secret = $twoFactor->startEnrollment($users->find('root') ?? self::fail())['secret'];
        $twoFactor->confirmEnrollment($users->find('root') ?? self::fail(), Totp::code($secret, Totp::step(time())));

        [$code, $out] = $this->run2(['--username=root', '--actor=admin'], $users, $twoFactor);

        self::assertSame(0, $code);
        self::assertStringStartsWith('Resetting two-step sign-in for root', $out);
        self::assertFalse($twoFactor->isEnabled($users->find('root') ?? self::fail()));
        $audit = (string) file_get_contents((string) (glob($this->dataRoot . '/audit/*.ndjson')[0] ?? ''));
        self::assertStringContainsString('"auth.mfa_reset"', $audit);
        self::assertStringContainsString('"actor":"admin"', $audit);
    }

    public function testRefusesAnUnknownAccountOrNoUsername(): void
    {
        $users = new FlatFileUserStore($this->dataRoot);
        $twoFactor = new TwoFactor($users, 'secret');

        self::assertSame(1, $this->run2(['--username=nobody'], $users, $twoFactor)[0]);
        self::assertSame(1, $this->run2([], $users, $twoFactor)[0]);
    }
}
