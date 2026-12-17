<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Auth;

use DateTimeImmutable;
use FilesystemIterator;
use InvalidArgumentException;
use Reporion\Exception\UserAlreadyExistsException;
use Reporion\Exception\UserNotFoundException;
use Reporion\Storage\AtomicWriter;
use RuntimeException;

/**
 * `data/users/{username}.json`, one file per account (D36): the same
 * "disk is authoritative" shape as a page, minus revisions: an account has
 * no history requirement, so a single atomic overwrite (AtomicWriter::put(),
 * the same temp+fsync+rename primitive Storage\FileTree uses for
 * current.md) is enough. No journal: unlike a page write, one account
 * record is one file, so there is no multi-file sequence a crash could
 * leave half-done.
 */
final class FlatFileUserStore implements UserStoreInterface
{
    private readonly GroupStoreInterface $groups;

    /** @var ?array<string, Group> the groups, read once per store (one request) */
    private ?array $groupCache = null;

    public function __construct(
        private readonly string $dataRoot,
        ?GroupStoreInterface $groups = null,
    ) {
        $this->groups = $groups ?? new FlatFileGroupStore($dataRoot);
    }

    public function find(string $username): ?User
    {
        $this->assertValidUsername($username);
        $file = $this->userPath($username);

        if (!is_file($file)) {
            return null;
        }

        return $this->decode($this->readFile($file), $file);
    }

    public function all(): iterable
    {
        $usersRoot = $this->dataRoot . '/users';
        if (!is_dir($usersRoot)) {
            return;
        }

        $iterator = new FilesystemIterator($usersRoot, FilesystemIterator::SKIP_DOTS);
        $names = [];
        foreach ($iterator as $item) {
            if ($item->isFile() && str_ends_with($item->getFilename(), '.json')) {
                $names[] = $item->getFilename();
            }
        }
        sort($names);

        foreach ($names as $name) {
            $file = $usersRoot . '/' . $name;
            yield $this->decode($this->readFile($file), $file);
        }
    }

    public function create(string $username, string $passwordHash, bool $isOwner, array $grants = [], string $displayName = '', string $title = ''): User
    {
        $this->assertValidUsername($username);
        if (is_file($this->userPath($username))) {
            throw new UserAlreadyExistsException();
        }

        $now = self::now();
        $user = new User($username, $passwordHash, $isOwner, $grants, true, $now, $now, trim($displayName), trim($title));
        $this->write($user);

        return $user;
    }

    public function save(User $user): User
    {
        // A token-narrowed principal (D56) holds computed grants, never the account's own
        if ($user->tokenNamespaces !== null) {
            throw new \LogicException('A token-narrowed account is never saved');
        }
        $this->assertValidUsername($user->username);
        if (!is_file($this->userPath($user->username))) {
            throw new UserNotFoundException();
        }

        $updated = new User(
            $user->username,
            $user->passwordHash,
            $user->isOwner,
            $user->grants,
            $user->active,
            $user->createdAt,
            self::now(),
            trim($user->displayName),
            trim($user->title),
            $user->tokens,
            Pins::clean($user->pins),
            $user->radiologist,
            self::cleanGroups($user->groups),
            stamp: trim($user->stamp),
            views: SavedViews::clean($user->views),
            fullName: trim($user->fullName),
            marks: LibraryMarks::clean($user->marks),
            security: SecurityRecord::clean($user->security),
        );
        $this->write($updated);

        return $this->resolve($updated);
    }

    /** $user with its groups resolved (D47): each record it names that exists */
    private function resolve(User $user): User
    {
        if ($user->groups === []) {
            return $user;
        }
        if ($this->groupCache === null) {
            $this->groupCache = [];
            foreach ($this->groups->all() as $group) {
                $this->groupCache[$group->name] = $group;
            }
        }

        return $user->withGroups(array_values(array_intersect_key($this->groupCache, array_flip($user->groups))));
    }

    /**
     * Group names as stored: valid, unique, in the order given
     *
     * @return list<string>
     */
    private static function cleanGroups(mixed $raw): array
    {
        $names = [];
        foreach (\is_array($raw) ? $raw : [] as $name) {
            if (\is_string($name) && Group::isValidName($name) && !\in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function write(User $user): void
    {
        $usersRoot = $this->dataRoot . '/users';
        if (!is_dir($usersRoot) && !mkdir($usersRoot, 0775, true) && !is_dir($usersRoot)) {
            throw new RuntimeException('Cannot create users directory');
        }

        $json = json_encode([
            'username' => $user->username,
            'password_hash' => $user->passwordHash,
            'is_owner' => $user->isOwner,
            'grants' => array_map(
                static fn (Grant $grant): array => ['namespace' => $grant->namespace, 'role' => $grant->role->value],
                $user->grants
            ),
            'active' => $user->active,
            'created' => $user->createdAt,
            'updated' => $user->updatedAt,
            'display_name' => $user->displayName,
            'full_name' => $user->fullName,
            'title' => $user->title,
            'tokens' => $user->tokens,
            'pins' => $user->pins,
            'radiologist' => $user->radiologist,
            'groups' => $user->groups,
            'stamp' => $user->stamp,
            'views' => $user->views,
            'marks' => (object) $user->marks,
            'security' => (object) $user->security,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        AtomicWriter::put($this->userPath($user->username), $json . "\n");
        // Password hash, API tokens and the two-factor record: the web server's user and group only
        @chmod($this->userPath($user->username), 0640);
    }

    /**
     * A distinct failure from "corrupt JSON" (decode()): file_get_contents()
     * returning false on an is_file()-confirmed path means a *read* failed
     * (permissions is exactly what bit this project twice already on the
     * live box: costin vs www-data ownership). Casting that false to an
     * empty string would make decode() report "corrupt record" for a file
     * that is perfectly fine, sending whoever investigates down the wrong
     * path entirely.
     */
    private function readFile(string $file): string
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('User record unreadable');
        }

        return $contents;
    }

    private function decode(string $raw, string $sourceFile): User
    {
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            throw new RuntimeException('Corrupt user record: ' . basename($sourceFile));
        }

        $grants = [];
        foreach ((array) ($decoded['grants'] ?? []) as $grantData) {
            if (!\is_array($grantData) || !isset($grantData['namespace'], $grantData['role'])) {
                throw new RuntimeException('Corrupt user record: ' . basename($sourceFile));
            }
            $role = GrantRole::tryFrom((string) $grantData['role']);
            if ($role === null) {
                throw new RuntimeException('Corrupt user record: ' . basename($sourceFile));
            }
            $grants[] = new Grant((string) $grantData['namespace'], $role);
        }

        return $this->resolve(new User(
            (string) $decoded['username'],
            (string) $decoded['password_hash'],
            (bool) $decoded['is_owner'],
            $grants,
            (bool) $decoded['active'],
            (string) $decoded['created'],
            (string) $decoded['updated'],
            \is_string($decoded['display_name'] ?? null) ? $decoded['display_name'] : '',
            \is_string($decoded['title'] ?? null) ? $decoded['title'] : '',
            self::tokens($decoded['tokens'] ?? []),
            Pins::clean($decoded['pins'] ?? []),
            ($decoded['radiologist'] ?? false) === true,
            self::cleanGroups($decoded['groups'] ?? []),
            stamp: \is_string($decoded['stamp'] ?? null) ? $decoded['stamp'] : '',
            views: SavedViews::clean($decoded['views'] ?? []),
            fullName: \is_string($decoded['full_name'] ?? null) ? $decoded['full_name'] : '',
            marks: LibraryMarks::clean($decoded['marks'] ?? []),
            security: SecurityRecord::clean($decoded['security'] ?? []),
        ));
    }

    /**
     * The API tokens of a record, each field typed; a malformed entry is
     * dropped (it can no longer authenticate), never a reason to refuse
     * the whole account.
     *
     * @return list<array{id: string, name: string, scope: string, created: string, last_used: ?string, hash: string}>
     */
    private static function tokens(mixed $raw): array
    {
        $tokens = [];
        foreach (\is_array($raw) ? $raw : [] as $t) {
            if (!\is_array($t) || !\is_string($t['id'] ?? null) || !\is_string($t['hash'] ?? null) || !\in_array($t['scope'] ?? null, ['read', 'write'], true)) {
                continue;
            }
            $tokens[] = [
                'id' => $t['id'],
                'name' => \is_string($t['name'] ?? null) ? $t['name'] : '',
                'scope' => $t['scope'],
                'created' => \is_string($t['created'] ?? null) ? $t['created'] : '',
                'last_used' => \is_string($t['last_used'] ?? null) ? $t['last_used'] : null,
                'hash' => $t['hash'],
            ];
            // The namespaces a token is limited to (D56); absent: the whole account
            $ns = \is_array($t['namespaces'] ?? null) ? array_values(array_filter($t['namespaces'], 'is_string')) : null;
            if ($ns !== null && $ns !== []) {
                $tokens[\array_key_last($tokens)]['namespaces'] = $ns;
            }
            // When it stops working, and the address it was last used from (hardening)
            foreach (['expires', 'last_addr'] as $key) {
                if (\is_string($t[$key] ?? null) && $t[$key] !== '') {
                    $tokens[\array_key_last($tokens)][$key] = $t[$key];
                }
            }
        }

        return $tokens;
    }

    private function userPath(string $username): string
    {
        return $this->dataRoot . '/users/' . $username . '.json';
    }

    /**
     * Username becomes a filename directly, so this is the only thing
     * standing between a bad username and path traversal: matches
     * Storage\FileTree::assertValidPath()'s strictness for the same reason.
     */
    private function assertValidUsername(string $username): void
    {
        if (preg_match('/^[a-z0-9](?:[a-z0-9_.-]{0,62}[a-z0-9])?$/', $username) !== 1) {
            throw new InvalidArgumentException('Invalid username');
        }
    }

    private static function now(): string
    {
        return (new DateTimeImmutable('now'))->format('Y-m-d\TH:i:sP');
    }
}
