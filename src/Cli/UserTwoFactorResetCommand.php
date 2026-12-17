<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Cli;

use InvalidArgumentException;
use Reporion\Audit\AuditLog;
use Reporion\Auth\TwoFactor;
use Reporion\Auth\UserStoreInterface;

/**
 * bin/reporion user:2fa-reset: two-step sign-in turned off for one account (D69), from the
 * server's shell: the way back in for an owner who lost the phone and the recovery codes, when
 * no other owner can use Admin → Users. Trusted browsers are forgotten and the account's
 * sessions end, as with the owner's reset.
 *
 *   bin/reporion user:2fa-reset --username=<u> [--actor=<u>]
 */
final class UserTwoFactorResetCommand implements CommandInterface
{
    public function __construct(
        private readonly UserStoreInterface $users,
        private readonly TwoFactor $twoFactor,
        private readonly ?AuditLog $audit = null,
    ) {
    }

    public static function help(): CommandHelp
    {
        return new CommandHelp(
            summary: 'Turns off two-step sign-in for one account (D69): the way back in after a lost phone with no recovery code left.',
            usage: '--username=<username> [--actor=<username>]',
            options: [
                '--username=<username>' => 'the account (required)',
                '--actor=<username>' => 'who did it, for the audit log (default: cli)',
            ],
            details: 'Also forgets the account\'s trusted browsers and ends its sessions. The account sets two-step sign-in up again on its profile.',
        );
    }

    public function run(array $args, Output $output): int
    {
        $options = [];
        foreach ($args as $arg) {
            if (preg_match('/^--(username|actor)=(.*)$/', $arg, $m) === 1) {
                $options[$m[1]] = $m[2];
            }
        }
        $username = $options['username'] ?? '';
        $actor = ($options['actor'] ?? '') !== '' ? $options['actor'] : 'cli';
        if ($username === '') {
            $output->error('Usage: bin/reporion user:2fa-reset --username=<u> [--actor=<u>]');

            return 1;
        }
        $output->line("Resetting two-step sign-in for {$username}");

        try {
            $user = $this->users->find($username);
        } catch (InvalidArgumentException) {
            $user = null;
        }
        if ($user === null) {
            $output->error("No account named {$username}");

            return 1;
        }
        if (!$this->twoFactor->isEnabled($user)) {
            $output->line('Two-step sign-in was not on; nothing changed');

            return 0;
        }
        $this->twoFactor->disable($user);
        $this->audit?->record('auth.mfa_reset', $actor, extra: ['account' => $username, 'via' => 'cli']);
        $output->line('Done: off, trusted browsers forgotten, sessions ended');

        return 0;
    }
}
