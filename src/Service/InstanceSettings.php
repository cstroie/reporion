<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Service;

use DateTimeZone;
use InvalidArgumentException;
use Reporion\Service\Ai\AiConfig;
use Reporion\Service\Ai\TierSettings;
use Reporion\Service\Backup\RsyncConfig;
use Reporion\Storage\AtomicWriter;
use Reporion\Support\Devices;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * This instance's settings: what an owner tunes from the admin screens,
 * kept in data/settings.yaml (decided 2026-09-26): on disk with the data it
 * describes, backed up with it, human-readable, never PHP. conf/local.php
 * keeps only what is needed before data/ can be found (paths) and secrets
 * (the session key); any setting it still carries is the fallback until
 * the first save from the admin screens.
 *
 * The file mirrors the config keys the code already reads (site.*, sites,
 * feeds, export, pages, media), so applyTo() overlays it onto the config
 * and nothing downstream changes.
 */
final class InstanceSettings
{
    public const FILE = 'settings.yaml';

    /** The scalar settings: dotted key → type */
    public const FIELDS = [
        'site.title' => 'text',
        'site.tagline' => 'text',
        'site.base_url' => 'url',
        'site.home_page' => 'path',
        'site.timezone' => 'timezone',
        'site.icon' => 'icon',
        'feeds.namespaces' => 'namespaces',
        'export.allow_draft_export' => 'bool',
        'export.allow_public_export' => 'bool',
        'export.pseudonymise_public' => 'bool',
        'mcp.reports' => 'bool',
        'mcp.access' => 'mcp_access',
        'mcp.write_anywhere' => 'bool',
        // The value of the X-Access-Token header the web server may require in front of /mcp: PHP never checks it, it only keeps it so Admin can show the rule
        'mcp.gate' => 'gate',
        'pages.trash_purge_days' => 'days',
        'media.max_bytes' => 'bytes',
        // Save keeps the editor open at the new revision; Cancel reads Close (2026-10-10)
        'editor.save_stays_open' => 'bool',
        // Library lookups (docs/library.md, phase 4): a DOI or PMID sent to CrossRef and PubMed to complete a record; off unless an owner turns it on
        'library.lookup' => 'bool',
        // Web clip (docs/library.md, phase 7): the server fetches a web page by the address a writer types; off unless an owner turns it on
        'library.web_clip' => 'bool',
        // Add by search (D60): PubMed asked by the words a writer types (the one lookup that sends what was typed); off unless an owner turns it on
        'library.search' => 'bool',
        // Find full text (D60): the e-mail address Unpaywall asks every caller to give, sent with a DOI; blank: the feature is off
        'library.unpaywall_email' => 'email',
        // OpenAlex's API key (2026-11-04): Find full text tries OpenAlex's own copy of a PDF with it; blank: not
        'library.openalex_key' => 'api_key',
        // The library's language for a notebook or source with no `language` of its own: the assistant's answers, the References heading
        'library.language' => 'library_language',
        // What one assistant request about the library may hold (docs/library.md, phase 5): the model's context, in tokens
        'library.context_tokens' => 'context_tokens',
        // Owner-only debug panels in a page's footer (the new-report form's raw findscu exchange); off unless an owner turns them on
        'debug.panels' => 'bool',
        'reports.modality_namespaces' => 'modality_map',
        // Where a template's References picker looks (phase 25; default radiology)
        'references.namespaces' => 'namespaces',
        // The AI assistant (phase 15), edited in Admin → AI: whether it is
        // on, which of the servers (`ai.servers`, below) is in use, and the
        // prompt profile in use with the namespaces it serves. Servers carry
        // their API keys (the owner's choice, 2026-09-27): never shown back,
        // and the file is 0640
        'ai.enabled' => 'bool',
        'ai.server' => 'slot',
        'ai.prompt_profile' => 'profile_name',
        'ai.namespaces' => 'namespaces',
        // The profile for every other page; blank: no Assistant there (2026-10-08)
        'ai.fallback_profile' => 'profile_name_or_none',
        // A profile per namespace (D47), over the main one's where more specific: `namespace = profile` lines
        'ai.profile_map' => 'profile_map',
        // A server per namespace (2026-11-01), over the server in use where more specific: `namespace = slot` lines
        'ai.server_map' => 'server_map',
        // Only outside AI servers stated to keep data in the EU are called (2026-12-17, EgressGuard)
        'ai.eu_only' => 'bool',
        // Similar reports (phase 34e): the one embedding model: a server and its model name
        'ai.embed_server' => 'slot_or_none',
        'ai.embed_model' => 'model',
        // Below it a report is not listed (Embedder::minScore(); blank: its default)
        'ai.embed_min_score' => 'unit_or_none',
        // A conclusion this many reports share is a stock one (Embedder::commonMin(); blank: its default)
        'ai.embed_common_min' => 'count_or_none',
        // The audio overview (docs/library.md, phase 8): a server's OpenAI-compatible /audio/speech, its model, and the two voices of the script
        'ai.speech_server' => 'slot_or_none',
        'ai.speech_model' => 'model',
        'ai.speech_voices' => 'voices',
        // The language the audio overview's script is written in, the voices' own (2026-11-01; '' the notebook's)
        'ai.speech_language' => 'language_or_none',
        // The sample rate of a server's raw `pcm` (2026-11-02; blank: 24000, OpenAI's and Kokoro's): the WAV header written round it
        'ai.speech_rate' => 'rate_or_none',
        // The periodic rsync backup (D49), edited in Admin → Data → Backup: whether the schedule is on, where the snapshots go,
        // how often and how long they are kept. The ssh key is a path to a file, never the key itself
        'backup.enabled' => 'bool',
        'backup.transport' => 'transport',
        'backup.module' => 'rsync_module',
        'backup.password_file' => 'key_path',
        'backup.host' => 'rsync_host',
        'backup.port' => 'port',
        'backup.user' => 'rsync_user',
        'backup.remote_dir' => 'remote_dir',
        'backup.ssh_key' => 'key_path',
        'backup.bwlimit' => 'kbps',
        'backup.include_conf' => 'bool',
        'backup.keep' => 'keep',
        'backup.interval_hours' => 'hours',
    ];

    /** Text fields of each entry under `sites` (letterhead and devices, per site code); `letterhead` (bool) says whether it is printed */
    public const SITE_FIELDS = ['name', 'dept', 'address', 'phone', 'accession_code'];

    public function __construct(private readonly string $dataRoot)
    {
    }

    /**
     * What data/settings.yaml holds: empty when there is none yet or it
     * does not parse (the config fallbacks then apply; never a broken site).
     *
     * @return array<string, mixed>
     */
    public function load(): array
    {
        try {
            return $this->stored();
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /**
     * What a save starts from: load(), but a file that does not parse is
     * refused rather than read as empty: writing over it would drop every
     * setting it holds (AI servers and their keys, sites, plugins).
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException with a message for the form
     */
    private function stored(): array
    {
        $file = $this->file();
        if (!is_file($file)) {
            return [];
        }
        try {
            $data = Yaml::parse((string) file_get_contents($file));
        } catch (ParseException) {
            throw new InvalidArgumentException(t('admin.settings.err_unreadable'));
        }

        return \is_array($data) ? $data : [];
    }

    /**
     * $config with the stored settings laid over it: each known field, and
     * `sites` as a whole.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function applyTo(array $config): array
    {
        $settings = $this->load();
        foreach (array_keys(self::FIELDS) as $key) {
            [$section, $field] = explode('.', $key, 2);
            if (\is_array($settings[$section] ?? null) && \array_key_exists($field, $settings[$section])) {
                $config[$section][$field] = $settings[$section][$field];
            }
        }
        if (\is_array($settings['sites'] ?? null)) {
            $config['sites'] = $settings['sites'];
        }
        // OAuth return addresses an owner allows (D56 hardening): settings.yaml only, https only (Kernel filters)
        if (\is_array($settings['mcp']['redirect_uris'] ?? null)) {
            $config['mcp']['redirect_uris'] = $settings['mcp']['redirect_uris'];
        }
        // Reverse proxies whose X-Forwarded-For is believed (Support\ClientAddress): settings.yaml only
        if (\is_array($settings['site']['trusted_proxies'] ?? null)) {
            $config['site']['trusted_proxies'] = $settings['site']['trusted_proxies'];
        }
        $config['ai'] = \is_array($config['ai'] ?? null) ? $config['ai'] : [];
        $stored = \is_array($settings['ai'] ?? null) ? $settings['ai'] : [];
        if (\is_array($stored['servers'] ?? null)) {
            $config['ai']['servers'] = $stored['servers'];
        }
        // Plugins (Admin → Integrations): which are enabled, and each one's settings
        $plugins = \is_array($settings['plugins'] ?? null) ? $settings['plugins'] : [];
        if (\is_array($plugins['enabled'] ?? null)) {
            $config['plugins']['enabled'] = array_values(array_filter($plugins['enabled'], 'is_string'));
        }
        if (\is_array($plugins['settings'] ?? null)) {
            $config['plugins']['settings'] = $plugins['settings'];
        }

        return $config;
    }

    /**
     * Which plugins are enabled (Admin → Integrations). Ids only; the loader
     * skips one that is not installed.
     *
     * @param list<string> $ids
     */
    public function savePluginsEnabled(array $ids): void
    {
        foreach ($ids as $id) {
            if (!\is_string($id) || preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $id) !== 1) {
                throw new InvalidArgumentException('Invalid plugin id');
            }
        }
        $settings = $this->stored();
        $settings['plugins']['enabled'] = array_values(array_unique($ids));
        $this->write($settings);
    }

    /**
     * One plugin's settings, already validated against its manifest
     * (Plugin\Manifest::valid()). They may hold a secret: the file is 0640.
     *
     * @param array<string, mixed> $values
     */
    public function savePluginSettings(string $id, array $values): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $id) !== 1) {
            throw new InvalidArgumentException('Invalid plugin id');
        }
        $settings = $this->stored();
        $settings['plugins']['settings'][$id] = $values;
        $this->write($settings);
    }

    /**
     * The value every field has now: stored, else the config fallback
     * for the admin form.
     *
     * @param array<string, mixed> $config the effective config (after applyTo())
     *
     * @return array<string, mixed>
     */
    public static function current(array $config): array
    {
        $values = [];
        foreach (array_keys(self::FIELDS) as $key) {
            [$section, $field] = explode('.', $key, 2);
            $values[$key] = $config[$section][$field] ?? null;
        }
        $values['sites'] = \is_array($config['sites'] ?? null) ? $config['sites'] : [];

        return $values;
    }

    /**
     * Validates $changes (dotted key → raw value, and `ai.servers`) and writes
     * them over what is stored. Unknown keys are refused. The sites are not
     * here: addSite(), saveSite() and removeSite() write one at a time.
     *
     * @param array<string, mixed> $changes
     *
     * @return list<string> the keys whose value changed
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public function save(array $changes): array
    {
        $settings = $this->stored();
        $changed = [];
        foreach ($changes as $key => $raw) {
            if ($key === 'ai.servers') {
                $ai = \is_array($settings['ai'] ?? null) ? $settings['ai'] : [];
                $value = self::validServers($raw, AiConfig::servers($ai));
                if (($ai['servers'] ?? null) !== $value) {
                    $changed[] = 'ai.servers';
                }
                $settings['ai']['servers'] = $value;
                continue;
            }
            $type = self::FIELDS[$key] ?? throw new InvalidArgumentException('Unknown setting');
            $value = self::valid($key, $type, $raw);
            [$section, $field] = explode('.', $key, 2);
            if (!\is_array($settings[$section] ?? null) || !\array_key_exists($field, $settings[$section]) || $settings[$section][$field] !== $value) {
                $changed[] = $key;
            }
            $settings[$section][$field] = $value;
        }

        if (($changes['site.icon'] ?? null) === '') {
            foreach (glob($this->dataRoot . '/site/icon.*') ?: [] as $old) {
                @unlink($old);
            }
        }
        if ($changed !== []) {
            $this->write($settings);
        }

        return $changed;
    }

    /**
     * Links a PACS scanner name (the `pacs_device` of a linked study) to a
     * device of $site: a new device ($create, $code free, $name given) or an
     * existing one. One scanner name is one device: it leaves any other
     * device of the site it was linked to.
     *
     * @param array<string, mixed> $effectiveSites the config's `sites` (after applyTo()), the
     *                                             starting point while the file holds none
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public function linkPacsDevice(array $effectiveSites, string $site, string $code, string $name, string $pacsName, bool $create): void
    {
        $settings = $this->stored();
        $sites = \is_array($settings['sites'] ?? null) ? $settings['sites'] : $effectiveSites;
        if (!\is_array($sites[$site] ?? null)) {
            throw new InvalidArgumentException(t('admin.settings.err.site_code', [$site]));
        }
        // The name, and the serial number when the scanner has one: either finds the device afterwards
        $keys = Devices::keysFor($pacsName);
        $code = trim($code);
        $name = mb_substr(trim((string) preg_replace('/[\s|]+/u', ' ', $name)), 0, 200);
        if ($keys === []) {
            throw new InvalidArgumentException(t('devices.err.no_scanner'));
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $code) !== 1) {
            throw new InvalidArgumentException(t('admin.settings.err.device', [$code]));
        }
        $entries = Devices::entries($sites[$site]);
        // A code is one device whatever its case: an existing one is named as it is stored
        foreach (array_keys($entries) as $known) {
            if (strcasecmp((string) $known, $code) === 0) {
                $code = (string) $known;
            }
        }
        if ($create && (isset($entries[$code]) || $name === '')) {
            throw new InvalidArgumentException(t($name === '' ? 'devices.err.no_name' : 'devices.err.taken', [$code]));
        }
        if (!$create && !isset($entries[$code])) {
            throw new InvalidArgumentException(t('admin.settings.err.device', [$code]));
        }
        foreach ($entries as $other => $entry) {
            $entries[$other]['pacs'] = array_values(array_filter($entry['pacs'], static fn (string $k): bool => !\in_array(mb_strtolower($k), array_map('mb_strtolower', $keys), true)));
        }
        $entries[$code] ??= ['name' => $name, 'pacs' => [], 'inst' => []];
        array_push($entries[$code]['pacs'], ...$keys);
        $sites[$site]['devices'] = array_map(Devices::dump(...), $entries);
        $settings['sites'] = $sites;
        $this->write($settings);
    }

    /**
     * Stores an uploaded site icon (PNG, ICO, GIF or WebP: no SVG, which
     * can carry script) as data/site/icon.{ext} and records it.
     *
     * @throws InvalidArgumentException for anything else
     */
    public function saveIcon(string $bytes): string
    {
        $ext = self::iconType($bytes) ?? throw new InvalidArgumentException(t('admin.settings.err_icon'));
        $settings = $this->stored();
        $dir = $this->dataRoot . '/site';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the site directory');
        }
        foreach (glob($dir . '/icon.*') ?: [] as $old) {
            @unlink($old);
        }
        $name = 'icon.' . $ext;
        AtomicWriter::put($dir . '/' . $name, $bytes);
        $settings['site']['icon'] = $name . '?v=' . substr(hash('sha256', $bytes), 0, 10);
        $this->write($settings);

        return $name;
    }

    /**
     * The stored icon file and its content type, or null.
     *
     * @return ?array{file: string, type: string}
     */
    public function icon(): ?array
    {
        $name = (string) ($this->load()['site']['icon'] ?? '');
        $name = (string) strtok($name, '?');
        if (preg_match('/^icon\.(png|ico|gif|webp)$/', $name, $m) !== 1 || !is_file($this->dataRoot . '/site/' . $name)) {
            return null;
        }
        $types = ['png' => 'image/png', 'ico' => 'image/x-icon', 'gif' => 'image/gif', 'webp' => 'image/webp'];

        return ['file' => $this->dataRoot . '/site/' . $name, 'type' => $types[$m[1]]];
    }

    private static function iconType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x00\x00\x01\x00")) {
            return 'ico';
        }
        $info = @getimagesizefromstring($bytes);

        return \is_array($info) ? ([IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2]] ?? null) : null;
    }

    private static function valid(string $key, string $type, mixed $raw): mixed
    {
        $text = \is_string($raw) ? trim($raw) : '';
        $fail = static function () use ($key): never {
            throw new InvalidArgumentException(t('admin.settings.err.' . $key));
        };

        return match ($type) {
            'text' => $key === 'site.title' && ($text === '' || mb_strlen($text) > 80) ? $fail() : mb_substr($text, 0, 240),
            'url' => $text === '' || preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~i', $text) === 1 ? rtrim($text, '/') : $fail(),
            'path' => preg_match('/^[a-z0-9][a-z0-9_.-]*(:[a-z0-9][a-z0-9_.-]*)*$/', $text) === 1 ? $text : $fail(),
            'timezone' => self::isTimezone($text) ? $text : $fail(),
            'bool' => \in_array($raw, [true, '1', 'on', 'yes'], true),
            'email' => $text === '' || (mb_strlen($text) <= 120 && filter_var($text, FILTER_VALIDATE_EMAIL) !== false) ? $text : $fail(),
            'api_key' => $text === '' || preg_match('/^[A-Za-z0-9_-]{8,128}$/', $text) === 1 ? $text : $fail(),
            'library_language' => $text === '' ? 'ro' : (isset(\Reporion\Service\Ai\Context::LANGUAGES[$text]) ? $text : $fail()),
            'context_tokens' => $text === '' ? 32000 : (ctype_digit($text) && (int) $text >= 4000 && (int) $text <= 2_000_000 ? (int) $text : $fail()),
            'days' => ctype_digit($text) && (int) $text >= 1 && (int) $text <= 3650 ? (int) $text : $fail(),
            'bytes' => ctype_digit($text) && (int) $text >= 1 && (int) $text <= 512 ? (int) $text * 1024 * 1024 : $fail(),
            'namespaces' => self::validNamespaces($raw, $fail),
            'modality_map' => self::validModalityMap($raw, $fail),
            'profile_map' => self::validProfileMap($raw, $fail),
            'server_map' => self::validServerMap($raw, $fail),
            'model' => $text === '' || preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,159}$~', $text) === 1 ? $text : $fail(),
            'temperature' => is_numeric($text) && (float) $text >= 0 && (float) $text <= 2 ? (float) $text : $fail(),
            'unit' => is_numeric($text) && (float) $text >= 0 && (float) $text <= 1 ? (float) $text : $fail(),
            'count_or_none' => $text === '' ? null : (ctype_digit($text) && (int) $text <= 10000 ? (int) $text : $fail()),
            'rate_or_none' => $text === '' ? null : (ctype_digit($text) && (int) $text >= 8000 && (int) $text <= 96000 ? (int) $text : $fail()),
            'unit_or_none' => $text === '' ? null : (is_numeric($text) && (float) $text >= 0 && (float) $text <= 1 ? (float) $text : $fail()),
            'tokens' => ctype_digit($text) && (int) $text >= 0 && (int) $text <= 200000 ? (int) $text : $fail(),
            'top_k' => ctype_digit($text) && (int) $text >= 1 && (int) $text <= 1000 ? (int) $text : $fail(),
            'api' => \in_array($text, AiConfig::APIS, true) ? $text : $fail(),
            'region' => \in_array($text, AiConfig::REGIONS, true) ? $text : $fail(),
            'effort' => \in_array($text, AiConfig::EFFORTS, true) ? $text : $fail(),
            'num_ctx' => ctype_digit($text) && (int) $text >= 512 && (int) $text <= 2000000 ? (int) $text : $fail(),
            'extra_json' => self::validExtra($text, $fail),
            'model_filter' => $text === '' || (mb_strlen($text) <= 200 && AiConfig::filterPattern($text) !== null) ? $text : $fail(),
            'seconds' => ctype_digit($text) && (int) $text >= 5 && (int) $text <= 600 ? (int) $text : $fail(),
            'never' => $fail(),
            'slot' => ctype_digit($text) && (int) $text >= 1 && (int) $text <= AiConfig::SLOTS ? (int) $text : $fail(),
            'language_or_none' => $text === '' || \array_key_exists($text, \Reporion\Service\Ai\Context::LANGUAGES) ? $text : $fail(),
            'slot_or_none' => $text === '' ? null : (ctype_digit($text) && (int) $text >= 1 && (int) $text <= AiConfig::SLOTS ? (int) $text : $fail()),
            // Two voice names, comma-separated (the first host, the second); blank: the server's default twice
            'voices' => $text === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}(\s*,\s*[A-Za-z0-9][A-Za-z0-9._-]{0,39})?$/', $text) === 1 ? $text : $fail(),
            'profile_name' => preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $text) === 1 ? $text : $fail(),
            'profile_name_or_none' => $text === '' || preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $text) === 1 ? $text : $fail(),
            // A bearer token: printable, no spaces, as a server hands it out
            'secret' => $text === '' || preg_match('/^[\x21-\x7e]{1,512}$/', $text) === 1 ? $text : $fail(),
            'rsync_host' => $text === '' || RsyncConfig::validHost($text) ? $text : $fail(),
            'transport' => $text === '' ? 'ssh' : (\in_array($text, RsyncConfig::TRANSPORTS, true) ? $text : $fail()),
            'rsync_module' => $text === '' || RsyncConfig::validModule($text) ? $text : $fail(),
            'rsync_user' => $text === '' || RsyncConfig::validUser($text) ? $text : $fail(),
            'remote_dir' => $text === '' || RsyncConfig::validRemoteDir($text) ? $text : $fail(),
            'key_path' => RsyncConfig::validKeyPath($text) ? $text : $fail(),
            'port' => $text === '' ? RsyncConfig::DEFAULT_PORT : (ctype_digit($text) && RsyncConfig::validPort((int) $text) ? (int) $text : $fail()),
            'kbps' => $text === '' ? 0 : (ctype_digit($text) && RsyncConfig::validBwlimit((int) $text) ? (int) $text : $fail()),
            'hours' => ctype_digit($text) && RsyncConfig::validHours((int) $text) ? (int) $text : $fail(),
            'keep' => isset(RsyncConfig::KEEP[$text]) ? $text : $fail(),
            'gate' => $text === '' || preg_match('/^[A-Za-z0-9_-]{16,128}$/', $text) === 1 ? $text : $fail(),
            'mcp_access' => $text === '' ? 'local' : (\in_array($text, \Reporion\Controller\McpController::ACCESS, true) ? $text : $fail()),
            // Set by saveIcon(); a form can only clear it
            'icon' => $text === '' ? '' : $fail(),
            default => $fail(),
        };
    }

    /**
     * @return list<string>
     */
    private static function validNamespaces(mixed $raw, callable $fail): array
    {
        $list = \is_array($raw) ? $raw : preg_split('/[\s,]+/', \is_string($raw) ? $raw : '', -1, PREG_SPLIT_NO_EMPTY);
        $namespaces = [];
        foreach ($list ?: [] as $ns) {
            $ns = trim((string) $ns);
            if (preg_match('/^[a-z0-9][a-z0-9_-]*(:[a-z0-9][a-z0-9_-]*)*$/', $ns) !== 1) {
                $fail();
            }
            $namespaces[] = $ns;
        }

        return array_values(array_unique($namespaces));
    }

    /**
     * "MR = mri" lines (or a map) as modality code → namespace segment.
     *
     * @return array<string, string>
     */
    /**
     * `namespace = profile` lines (or the stored map) → `{namespace: profile}` (ai.profile_map, D47)
     *
     * @return array<string, string>
     */
    private static function validProfileMap(mixed $raw, callable $fail): array
    {
        $map = [];
        $lines = \is_array($raw) ? array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($raw), $raw) : preg_split('/\R/', \is_string($raw) ? $raw : '');
        foreach ($lines ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$ns, $profile] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
            $ns = trim($ns, ':');
            if (preg_match('/^[a-z0-9][a-z0-9_.-]*(:[a-z0-9][a-z0-9_.-]*)*$/', $ns) !== 1 || preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $profile) !== 1) {
                $fail();
            }
            $map[$ns] = $profile;
        }

        return $map;
    }

    /**
     * `namespace = slot` lines (or the stored map) → `{namespace: slot}` (ai.server_map, 2026-11-01)
     *
     * @return array<string, int>
     */
    private static function validServerMap(mixed $raw, callable $fail): array
    {
        $map = [];
        $lines = \is_array($raw) ? array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($raw), $raw) : preg_split('/\R/', \is_string($raw) ? $raw : '');
        foreach ($lines ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$ns, $slot] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
            $ns = trim($ns, ':');
            if (preg_match('/^[a-z0-9][a-z0-9_.-]*(:[a-z0-9][a-z0-9_.-]*)*$/', $ns) !== 1 || !ctype_digit($slot) || (int) $slot < 1 || (int) $slot > AiConfig::SLOTS) {
                $fail();
            }
            $map[$ns] = (int) $slot;
        }

        return $map;
    }

    private static function validModalityMap(mixed $raw, callable $fail): array
    {
        $map = [];
        $lines = \is_array($raw) ? array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($raw), $raw) : preg_split('/\R/', \is_string($raw) ? $raw : '');
        foreach ($lines ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$modality, $ns] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
            if (preg_match('/^[A-Z][A-Za-z0-9]{0,15}$/', $modality) !== 1 || preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $ns) !== 1) {
                $fail();
            }
            $map[$modality] = $ns;
        }

        return $map;
    }

    /**
     * The six AI server slots from the form (servers[i][name|endpoint|
     * api_key|remove_api_key|timeout|external_ack], and per alias
     * servers[i][tiers][lite|normal|expert][model|temperature|top_p|top_k|
     * min_p|max_tokens|effort|num_ctx|extra]: phase 33a), servers[i][api] (2026-11-19). A blank key keeps the slot's stored one; the box
     * clears it: the key is never shown, so never sent back.
     *
     * @param list<array<string, mixed>> $stored the slots as stored now
     *
     * @return list<array<string, mixed>>
     */
    private static function validServers(mixed $rows, array $stored): array
    {
        // Keyed by slot (`servers[{i}]` in the form): a row left out leaves its slot blank, never shifts the rest
        $rows = \is_array($rows) ? $rows : [];
        $servers = [];
        for ($i = 0; $i < AiConfig::SLOTS; ++$i) {
            $row = \is_array($rows[$i] ?? null) ? $rows[$i] : [];
            $in = static fn (string $key, string $type, mixed $raw): mixed => self::slotValue($i + 1, $key, $type, $raw);
            $key = \is_string($stored[$i]['api_key'] ?? null) ? $stored[$i]['api_key'] : '';
            if (($row['remove_api_key'] ?? '') === '1') {
                $key = '';
            } elseif (\is_string($row['api_key'] ?? null) && trim($row['api_key']) !== '') {
                $key = $in('ai.api_key', 'secret', $row['api_key']);
            }
            $tiers = [];
            foreach (AiConfig::TIERS as $tier) {
                $cells = \is_array($row['tiers'][$tier] ?? null) ? $row['tiers'][$tier] : [];
                $at = static fn (string $key, string $type, mixed $raw): mixed => self::slotValue($i + 1, $key, $type, $raw, $tier);
                // A blank field is kept blank: not sent, the server decides
                $opt = static fn (string $field, string $key, string $type): mixed => self::blank($cells[$field] ?? '') ? '' : $at($key, $type, $cells[$field]);
                $tiers[$tier] = [
                    'model' => $at('ai.model', 'model', $cells['model'] ?? ''),
                    'temperature' => $opt('temperature', 'ai.temperature', 'temperature'),
                    'top_p' => $opt('top_p', 'ai.top_p', 'unit'),
                    'top_k' => $opt('top_k', 'ai.top_k', 'top_k'),
                    'min_p' => $opt('min_p', 'ai.min_p', 'unit'),
                    'max_tokens' => $opt('max_tokens', 'ai.max_tokens', 'tokens'),
                    'effort' => $opt('effort', 'ai.effort', 'effort'),
                    'num_ctx' => $opt('num_ctx', 'ai.num_ctx', 'num_ctx'),
                    'extra' => self::blank($cells['extra'] ?? '') ? [] : $at('ai.extra', 'extra_json', $cells['extra']),
                ];
            }
            $servers[] = [
                'name' => mb_substr(trim(\is_string($row['name'] ?? null) ? $row['name'] : ''), 0, 40),
                'endpoint' => $in('ai.endpoint', 'url', $row['endpoint'] ?? ''),
                // The protocol it speaks (2026-11-19): auto reads it from the address
                'api' => $in('ai.api', 'api', self::blank($row['api'] ?? '') ? 'auto' : $row['api']),
                'api_key' => $key,
                'timeout' => $in('ai.timeout', 'seconds', ($row['timeout'] ?? '') === '' ? '120' : $row['timeout']),
                'external_ack' => $in('ai.external_ack', 'bool', $row['external_ack'] ?? ''),
                // Where it keeps and processes data, as the owner states it (2026-12-17): '' not stated, eu, non_eu
                'region' => $in('ai.region', 'region', $row['region'] ?? ''),
                // Where a request goes when this server cannot answer (phase 34f): another slot, or none
                'fallback' => self::blank($row['fallback'] ?? '') ? '' : ((string) $row['fallback'] === (string) ($i + 1) ? $in('ai.fallback', 'never', '') : $in('ai.fallback', 'slot', $row['fallback'])),
                // Which models its listings show (phase 33c)
                'model_filter' => $in('ai.model_filter', 'model_filter', $row['model_filter'] ?? ''),
                // Per alias (phase 33a): its model and the parameters it sends
                'tiers' => $tiers,
            ];
        }

        return $servers;
    }

    private static function blank(mixed $raw): bool
    {
        return $raw === null || (\is_string($raw) && trim($raw) === '');
    }

    /** One server field, its message naming the slot (and the alias) */
    private static function slotValue(int $slot, string $key, string $type, mixed $raw, string $tier = ''): mixed
    {
        try {
            return self::valid($key, $type, $raw);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('Server ' . $slot . ($tier !== '' ? ', ' . $tier : '') . ': ' . $e->getMessage());
        }
    }

    /**
     * An alias's `extra`: a JSON object of request fields, ≤ 2 KB, plain
     * keys, none of the request's own (TierSettings::RESERVED)
     *
     * @return array<string, mixed>
     */
    private static function validExtra(string $text, \Closure $fail): array
    {
        if (\strlen($text) > 2048) {
            $fail();
        }
        try {
            $value = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $fail();
        }
        if (!\is_array($value) || ($value !== [] && array_is_list($value))) {
            $fail();
        }
        foreach (array_keys($value) as $key) {
            if (!\is_string($key) || preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $key) !== 1 || \in_array($key, TierSettings::RESERVED, true)) {
                $fail();
            }
        }

        return $value;
    }

    /**
     * Adds a site: its code (lowercase letters, digits, - and _, not taken) and name; the rest
     * is filled in on its card. Starts from the file's sites, else $effectiveSites (conf's), so
     * the first write copies them all into data/settings.yaml, as linkPacsDevice() does.
     *
     * @param array<string, mixed> $effectiveSites the config's `sites` (after applyTo())
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public function addSite(array $effectiveSites, string $code, string $name): void
    {
        $settings = $this->stored();
        $sites = \is_array($settings['sites'] ?? null) ? $settings['sites'] : $effectiveSites;
        $code = strtolower(trim($code));
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $code) !== 1 || isset($sites[$code])) {
            throw new InvalidArgumentException(t('admin.settings.err.site_code', [$code]));
        }
        $sites[$code] = ['name' => mb_substr(trim($name), 0, 200), 'dept' => '', 'address' => '', 'phone' => '', 'accession_code' => '', 'devices' => []];
        $settings['sites'] = $sites;
        $this->write($settings);
    }

    /**
     * Saves one site from its card's fields ({name, dept, address, phone, accession_code, devices:
     * list of {code, name, remove?, pacs: list, inst: list, link_new}}); the other sites are kept
     * as they are.
     *
     * @param array<string, mixed> $effectiveSites the config's `sites` (after applyTo())
     * @param array<string, mixed> $row
     *
     * @return bool whether anything changed
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public function saveSite(array $effectiveSites, string $code, array $row): bool
    {
        $settings = $this->stored();
        $sites = \is_array($settings['sites'] ?? null) ? $settings['sites'] : $effectiveSites;
        if (!\is_array($sites[$code] ?? null)) {
            throw new InvalidArgumentException(t('admin.settings.err.site_code', [$code]));
        }
        $site = self::validSite($code, $row);
        $changed = $sites[$code] !== $site;
        $sites[$code] = $site;
        $settings['sites'] = $sites;
        if ($changed) {
            $this->write($settings);
        }

        return $changed;
    }

    /**
     * Removes a site from the file (reports that name its code keep it: their path and `site:` stay;
     * it just has no letterhead any more). Whether that is wise is the caller's to ask.
     *
     * @param array<string, mixed> $effectiveSites the config's `sites` (after applyTo())
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public function removeSite(array $effectiveSites, string $code): void
    {
        $settings = $this->stored();
        $sites = \is_array($settings['sites'] ?? null) ? $settings['sites'] : $effectiveSites;
        if (!\is_array($sites[$code] ?? null)) {
            throw new InvalidArgumentException(t('admin.settings.err.site_code', [$code]));
        }
        unset($sites[$code]);
        $settings['sites'] = $sites;
        $this->write($settings);
    }

    /**
     * One site's fields as stored: the letterhead, the accession code, and its devices. A device
     * row is blank (skipped), ticked for removal (skipped) or a device: its code (letters, digits,
     * ., - and _, once per site whatever the case), its name, the PACS scanner names and
     * institution texts still ticked, and those typed in `link_new` (`;` between, each `pacs:` a scanner name or
     * station, `sn:` a serial number, `inst:` an institution text; no prefix is an institution text).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException with a message for the form
     */
    private static function validSite(string $code, array $row): array
    {
        $site = [];
        foreach (self::SITE_FIELDS as $field) {
            $site[$field] = mb_substr(trim((string) ($row[$field] ?? '')), 0, 200);
        }
        // Print the letterhead on reports and exports (2026-10-15): an unticked box posts nothing; off unless ticked
        $site['letterhead'] = ($row['letterhead'] ?? '') === '1';
        // D20 {SITE}: empty means the site code, upper-cased
        $site['accession_code'] = strtoupper($site['accession_code']);
        if ($site['accession_code'] !== '' && preg_match('/^[A-Z0-9]{1,12}$/', $site['accession_code']) !== 1) {
            throw new InvalidArgumentException(t('admin.settings.err.accession_code', [$code]));
        }
        $site['devices'] = [];
        $seen = [];
        $keys = static fn (mixed $list): array => array_values(array_unique(array_filter(
            array_map(static fn (mixed $k): string => Devices::key(\is_scalar($k) ? (string) $k : ''), \is_array($list) ? $list : []),
            static fn (string $k): bool => $k !== ''
        )));
        foreach (\is_array($row['devices'] ?? null) ? $row['devices'] : [] as $device) {
            if (!\is_array($device) || ($device['remove'] ?? '') === '1') {
                continue;
            }
            $deviceCode = trim((string) ($device['code'] ?? ''));
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($device['name'] ?? '')));
            [$typedPacs, $typed] = self::typedLinks((string) ($device['link_new'] ?? ''));
            if ($deviceCode === '' && $name === '' && $typed === [] && $typedPacs === [] && $keys($device['pacs'] ?? null) === [] && $keys($device['inst'] ?? null) === []) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $deviceCode) !== 1) {
                throw new InvalidArgumentException(t('admin.settings.err.device', [$deviceCode]));
            }
            if (isset($seen[strtolower($deviceCode)])) {
                throw new InvalidArgumentException(t('admin.sites.err.device_dup', [$deviceCode]));
            }
            $seen[strtolower($deviceCode)] = true;
            $site['devices'][$deviceCode] = Devices::dump([
                'name' => mb_substr($name, 0, 200),
                'pacs' => array_values(array_unique([...$keys($device['pacs'] ?? null), ...$typedPacs])),
                'inst' => array_values(array_unique([...$keys($device['inst'] ?? null), ...$typed])),
            ]);
        }

        return $site;
    }

    /**
     * What was typed in a device's "add" box: `;` between entries, each `pacs:AWP181840` (a scanner's
     * PACS name or its station), `sn:181840` (its serial number, kept as `SN 181840`) or `inst:Somatom16`
     * (an institution text; also what an entry without a prefix is)
     *
     * @return array{0: list<string>, 1: list<string>} the `pacs` entries and the `inst` entries
     */
    private static function typedLinks(string $typed): array
    {
        $pacs = [];
        $inst = [];
        foreach (explode(';', $typed) as $entry) {
            $kind = 'inst';
            if (preg_match('/^\s*(pacs|sn|inst)\s*:\s*(.*)$/is', $entry, $m) === 1) {
                $kind = strtolower($m[1]);
                $entry = $m[2];
            }
            $key = Devices::key($entry);
            if ($key === '') {
                continue;
            }
            if ($kind === 'inst') {
                $inst[] = $key;
            } else {
                $pacs[] = $kind === 'sn' ? Devices::key('SN ' . $key) : $key;
            }
        }

        return [array_values(array_unique($pacs)), array_values(array_unique($inst))];
    }

    private static function isTimezone(string $name): bool
    {
        try {
            new DateTimeZone($name);

            return $name !== '';
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $settings */
    private function write(array $settings): void
    {
        if (!is_dir($this->dataRoot) && !mkdir($this->dataRoot, 0775, true) && !is_dir($this->dataRoot)) {
            throw new RuntimeException('Cannot create the data directory');
        }
        AtomicWriter::put(
            $this->file(),
            "# This instance's settings: edited from the admin screens (docs/FORMATS.md).\n"
            . "# Hand edits are fine; the next save from the admin screen rewrites the file.\n"
            . Yaml::dump($settings, 4, 2)
        );
        // It may hold the AI server's key: the web server's user and group only
        @chmod($this->file(), 0640);
    }

    private function file(): string
    {
        return $this->dataRoot . '/' . self::FILE;
    }
}
