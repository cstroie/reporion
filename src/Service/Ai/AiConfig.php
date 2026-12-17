<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Service\Ai;

use Reporion\Support\ReportPath;

/**
 * The assistant's settings (roadmap phase 15): Admin → AI, kept in
 * `data/settings.yaml` with the rest of the instance's settings: API keys
 * too (2026-09-27), never shown back to a browser.
 *
 * Up to six **servers** (`ai.servers`, each with its own address, key, time
 * limit, egress acknowledgement and, per model alias, a model and the
 * parameters it sends:`tiers`, phase 33a) and the one in use
 * (`ai.server`, 1–6); one **prompt profile** in use (`ai.prompt_profile`,
 * the pages under `ai:profiles:{profile}`) on the namespaces it serves
 * (`ai.namespaces`), and optionally a **fallback profile** for every other
 * page (`ai.fallback_profile`, 2026-10-08). A namespace may also name its
 * own **server** (`ai.server_map`, 2026-11-01): the most specific one wins,
 * every other page uses the server in use.
 */
final class AiConfig
{
    public const SLOTS = 6;

    /** What a server carries */
    public const SERVER_FIELDS = ['name', 'endpoint', 'api', 'api_key', 'timeout', 'external_ack', 'region', 'tiers', 'model_filter', 'fallback'];

    /**
     * Where an outside server keeps and processes what it is sent, as the owner
     * states it from the provider's terms (`ai.servers[i].region`, 2026-12-17):
     * '' not stated, `eu` in the EU/EEA, `non_eu` elsewhere (a transfer under
     * GDPR chapter V). With `ai.eu_only` on, only `eu` servers outside this
     * network are called (EgressGuard).
     */
    public const REGIONS = ['', 'eu', 'non_eu'];

    /** The protocols a server may speak (`ai.servers[i].api`); `auto` picks one from its address (apiFor()) */
    public const APIS = ['auto', 'openai', 'anthropic', 'ollama'];

    /** What each alias of a server carries (`ai.servers[i].tiers.{alias}`), in the form's row order */
    public const TIER_FIELDS = ['model', 'temperature', 'top_p', 'top_k', 'min_p', 'max_tokens', 'effort', 'num_ctx', 'extra'];

    /** What `effort` may say: Anthropic's `output_config.effort`; blank leaves the model's default */
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /**
     * The model aliases an action's `Model` column names; each server defines
     * what they mean. `normal` is the server's `model` (the one every server
     * has had since the start); an empty `lite` or `expert` falls back to it.
     */
    public const TIERS = ['lite', 'normal', 'expert'];

    public const DEFAULT_TIER = 'normal';

    /**
     * @param list<string> $namespaces where the prompt profile serves (prefix match)
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly string $endpoint,
        public readonly string $model,
        public readonly ?float $temperature,
        public readonly ?float $topP,
        public readonly int $maxTokens,
        public readonly int $timeout,
        public readonly string $promptProfile,
        public readonly array $namespaces,
        public readonly bool $externalAck,
        public readonly string $apiKey,
        public readonly int $server = 1,
        public readonly string $serverName = '',
        /** The profile for pages outside $namespaces; '' for none (no assistant there) */
        public readonly string $fallbackProfile = '',
        /** @var array<string, TierSettings> per alias; empty: every alias is $model with the parameters above */
        public readonly array $tiers = [],
        /** Which of the server's models its listings show (phase 33c): a pattern, '' for all */
        public readonly string $modelFilter = '',
        /** The slot to try when this server cannot answer (phase 34f); null for none */
        public readonly ?int $fallback = null,
        /** @var array<string, string> namespace → profile (`ai.profile_map`, D47): the longest match wins, over $namespaces too */
        public readonly array $profileMap = [],
        /** @var array<string, int> namespace → server slot (`ai.server_map`): the longest match wins, else the server in use */
        public readonly array $serverMap = [],
        /** @var array<string, mixed> the config's `ai` section, for forPath() and longestTimeout() */
        private readonly array $section = [],
        /** The protocol the server speaks: openai, anthropic or ollama (apiFor() has resolved `auto`) */
        public readonly string $api = 'openai',
        /** REGIONS: where the server says it processes data */
        public readonly string $region = '',
        /** `ai.eu_only`: an outside server must be `eu` */
        public readonly bool $euOnly = false,
    ) {
    }

    /**
     * A model filter as a PHP regular expression: `/…/flags` as written, any
     * other text as a case-insensitive pattern (`free`, `qwen|llama`); null
     * when it does not compile
     */
    public static function filterPattern(string $filter): ?string
    {
        $filter = trim($filter);
        if ($filter === '') {
            return null;
        }
        $pattern = preg_match('~^/.+/[imsux]*$~s', $filter) === 1 ? $filter : '~' . str_replace('~', '\\~', $filter) . '~i';

        return @preg_match($pattern, '') === false ? null : $pattern;
    }

    /**
     * @param list<string> $models
     *
     * @return list<string> those the server's filter lets through (all when it has none)
     */
    public function filterModels(array $models): array
    {
        $pattern = self::filterPattern($this->modelFilter);

        return $pattern === null ? $models : array_values(array_filter($models, static fn (string $m): bool => preg_match($pattern, $m) === 1));
    }

    /**
     * What an alias sends on this server: its own settings when it names a
     * model, else the normal alias's: model and parameters together
     */
    public function settingsFor(string $tier): TierSettings
    {
        $own = $this->tiers[self::tier($tier)] ?? null;

        return $own !== null && $own->model !== '' ? $own
            : ($this->tiers['normal'] ?? new TierSettings($this->model, $this->temperature, $this->topP, null, null, $this->maxTokens));
    }

    /**
     * A server's aliases as stored (`tiers`), for the form and for reading
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, array<string, mixed>> alias → field → value ('' when blank)
     */
    public static function tierRows(array $server): array
    {
        $rows = [];
        foreach (self::TIERS as $tier) {
            $stored = \is_array($server['tiers'][$tier] ?? null) ? $server['tiers'][$tier] : [];
            $row = [];
            foreach (self::TIER_FIELDS as $field) {
                $row[$field] = $stored[$field] ?? '';
            }
            $rows[$tier] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array<string, TierSettings>
     */
    private static function tierSettings(array $server): array
    {
        $number = static fn (mixed $v): ?float => is_numeric($v) ? (float) $v : null;
        $settings = [];
        foreach (self::tierRows($server) as $tier => $row) {
            $settings[$tier] = new TierSettings(
                \is_string($row['model']) ? trim($row['model']) : '',
                $number($row['temperature']),
                $number($row['top_p']),
                is_numeric($row['top_k']) ? (int) $row['top_k'] : null,
                $number($row['min_p']),
                is_numeric($row['max_tokens']) ? max(0, (int) $row['max_tokens']) : 0,
                \is_array($row['extra']) ? $row['extra'] : [],
                \is_string($row['effort']) && \in_array($row['effort'], self::EFFORTS, true) ? $row['effort'] : '',
                is_numeric($row['num_ctx']) ? max(0, (int) $row['num_ctx']) : 0,
            );
        }

        return $settings;
    }

    /** A tier name as written in an action's table: lite, normal or expert; anything else is normal */
    public static function tier(string $value): string
    {
        $value = strtolower(trim($value));

        return \in_array($value, self::TIERS, true) ? $value : self::DEFAULT_TIER;
    }

    /** The model an alias stands for on this server: the alias's own, else `normal`'s */
    public function modelFor(string $tier): string
    {
        return $this->settingsFor($tier)->model;
    }

    /**
     * What an action's `Model` cell says (2026-10-07): `{server}:{alias}`: a
     * server by the name Admin → AI gives it, or, with no colon, just the
     * alias (`lite`, `normal`, `expert`; blank or unknown is normal) on the
     * server in use.
     *
     * @return array{server: ?string, tier: string}
     */
    public static function parseModel(string $value): array
    {
        $value = trim($value);
        $colon = strrpos($value, ':');
        if ($colon === false) {
            return ['server' => null, 'tier' => self::tier($value)];
        }
        $server = trim(substr($value, 0, $colon));

        return ['server' => $server !== '' ? $server : null, 'tier' => self::tier(substr($value, $colon + 1))];
    }

    /**
     * The slot (1–6) of the server called $name, case aside; null when none is
     *
     * @param array<string, mixed> $config the effective config
     */
    public static function slotByName(array $config, string $name): ?int
    {
        // `#2`: a slot by its number (serverFor()), whatever the servers are called
        if (preg_match('/^#([1-9])$/', trim($name), $m) === 1) {
            return (int) $m[1] <= self::SLOTS ? (int) $m[1] : null;
        }
        $ai = \is_array($config['ai'] ?? null) ? $config['ai'] : [];
        foreach (self::servers($ai) as $i => $server) {
            if (strcasecmp(self::serverName($server, $i + 1), trim($name)) === 0) {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $config the effective config
     * @param ?int                 $server the slot to read; the one in use when null
     */
    public static function fromConfig(array $config, ?int $server = null): self
    {
        $ai = \is_array($config['ai'] ?? null) ? $config['ai'] : [];
        $slot = $server ?? self::slot($ai);
        $server = self::servers($ai)[$slot - 1];

        $tiers = self::tierSettings($server);
        $normal = $tiers['normal'];

        return new self(
            enabled: ($ai['enabled'] ?? false) === true,
            endpoint: $endpoint = self::base(\is_string($server['endpoint'] ?? null) ? $server['endpoint'] : ''),
            model: $normal->model,
            temperature: $normal->temperature,
            topP: $normal->topP,
            maxTokens: $normal->maxTokens,
            timeout: is_numeric($server['timeout'] ?? null) ? max(5, (int) $server['timeout']) : 120,
            promptProfile: self::promptProfile($ai),
            namespaces: self::namespaces($ai),
            externalAck: ($server['external_ack'] ?? false) === true,
            apiKey: \is_string($server['api_key'] ?? null) ? $server['api_key'] : '',
            server: $slot,
            serverName: self::serverName($server, $slot),
            fallbackProfile: self::fallbackProfile($ai),
            tiers: $tiers,
            modelFilter: \is_string($server['model_filter'] ?? null) ? $server['model_filter'] : '',
            fallback: is_numeric($server['fallback'] ?? null) && (int) $server['fallback'] >= 1 && (int) $server['fallback'] <= self::SLOTS && (int) $server['fallback'] !== $slot ? (int) $server['fallback'] : null,
            profileMap: self::profileMap($ai),
            serverMap: self::serverMap($ai),
            section: $ai,
            api: self::apiFor($endpoint, \is_string($server['api'] ?? null) ? $server['api'] : 'auto'),
            region: \in_array($server['region'] ?? '', self::REGIONS, true) ? (string) ($server['region'] ?? '') : '',
            euOnly: ($ai['eu_only'] ?? false) === true,
        );
    }

    /**
     * The protocol a server speaks: the one Admin → AI names, or for `auto`
     * (and anything unknown) the one its address gives away: Anthropic's own
     * host speaks the Messages API, Ollama's port 11434 its native API, any
     * other server the OpenAI-compatible one.
     */
    public static function apiFor(string $endpoint, string $setting): string
    {
        if ($setting !== 'auto' && \in_array($setting, self::APIS, true)) {
            return $setting;
        }
        $parts = parse_url($endpoint);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return match (true) {
            $host === 'api.anthropic.com' => 'anthropic',
            ($parts['port'] ?? null) === 11434 => 'ollama',
            default => 'openai',
        };
    }

    /**
     * The six server slots, each a map of SERVER_FIELDS (empty for an
     * unused slot).
     *
     * @param array<string, mixed> $ai the config's `ai` section
     *
     * @return list<array<string, mixed>>
     */
    public static function servers(array $ai): array
    {
        $rows = \is_array($ai['servers'] ?? null)
            ? array_values(array_map(static fn (mixed $row): array => \is_array($row) ? $row : [], $ai['servers']))
            : [];

        return \array_slice(array_pad($rows, self::SLOTS, []), 0, self::SLOTS);
    }

    /** @param array<string, mixed> $ai */
    public static function slot(array $ai): int
    {
        $slot = is_numeric($ai['server'] ?? null) ? (int) $ai['server'] : 1;

        return $slot >= 1 && $slot <= self::SLOTS ? $slot : 1;
    }

    /** @param array<string, mixed> $server */
    public static function serverName(array $server, int $slot): string
    {
        $name = \is_string($server['name'] ?? null) ? trim($server['name']) : '';

        return $name !== '' ? $name : 'Server ' . $slot;
    }

    /** @param array<string, mixed> $ai */
    public static function promptProfile(array $ai): string
    {
        return \is_string($ai['prompt_profile'] ?? null) && $ai['prompt_profile'] !== '' ? $ai['prompt_profile'] : 'reports';
    }

    /**
     * The profile for every page outside `ai.namespaces`: `ai.fallback_profile`,
     * else none
     *
     * @param array<string, mixed> $ai
     */
    public static function fallbackProfile(array $ai): string
    {
        return \is_string($ai['fallback_profile'] ?? null) ? $ai['fallback_profile'] : '';
    }

    /**
     * @param array<string, mixed> $ai
     *
     * @return list<string>
     */
    public static function namespaces(array $ai): array
    {
        return \is_array($ai['namespaces'] ?? null) && $ai['namespaces'] !== []
            ? array_values(array_map('strval', $ai['namespaces']))
            : [ReportPath::ROOT];
    }

    /**
     * The `…/v1` base the provider adds its paths to: a full
     * `…/chat/completions` (or `…/models`) address pasted from a server's
     * docs is taken back to it.
     */
    public static function base(string $endpoint): string
    {
        return (string) preg_replace('~/(?:chat/completions|completions|models|messages|api/chat|api/tags)$~i', '', rtrim(trim($endpoint), '/'));
    }

    /** Whether the assistant is switched on and has somewhere to go */
    public function isConfigured(): bool
    {
        return $this->enabled && $this->endpoint !== '' && $this->model !== '';
    }

    /**
     * `ai.profile_map` (D47): a profile per namespace, so writers' namespaces can have their own
     * prompts beside the reports':`{namespace: profile}`, invalid entries left out
     *
     * @param array<string, mixed> $ai
     *
     * @return array<string, string>
     */
    public static function profileMap(array $ai): array
    {
        $map = [];
        foreach (\is_array($ai['profile_map'] ?? null) ? $ai['profile_map'] : [] as $ns => $profile) {
            if (\is_string($ns) && $ns !== '' && \is_string($profile) && preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $profile) === 1) {
                $map[trim($ns, ':')] = $profile;
            }
        }

        return $map;
    }

    /**
     * The prompt profile for a page: the most specific namespace that names one: the profile
     * map's entries and the namespaces the main profile serves alike, the longest wins, the map
     * on a tie: else the fallback, if any (D47)
     */
    public function profileFor(string $path): ?string
    {
        return $this->routedProfileFor($path) ?? ($this->fallbackProfile !== '' ? $this->fallbackProfile : null);
    }

    /** profileFor() without the fallback: the profile a namespace of the routing table names for the page, else null */
    public function routedProfileFor(string $path): ?string
    {
        $routes = array_fill_keys($this->namespaces, $this->promptProfile);
        foreach ($this->profileMap as $ns => $profile) {
            $routes[$ns] = $profile;
        }

        $best = null;
        $bestLength = -1;
        foreach ($routes as $ns => $profile) {
            $ns = (string) $ns;
            if (($path === $ns || str_starts_with($path, $ns . ':')) && \strlen($ns) > $bestLength) {
                $best = $profile;
                $bestLength = \strlen($ns);
            }
        }

        return $best;
    }

    /**
     * `ai.server_map` (2026-11-01): a server per namespace, `{namespace: slot}`, invalid entries
     * left out
     *
     * @param array<string, mixed> $ai
     *
     * @return array<string, int>
     */
    public static function serverMap(array $ai): array
    {
        $map = [];
        foreach (\is_array($ai['server_map'] ?? null) ? $ai['server_map'] : [] as $ns => $slot) {
            if (\is_string($ns) && trim($ns, ':') !== '' && is_numeric($slot) && (int) $slot >= 1 && (int) $slot <= self::SLOTS) {
                $map[trim($ns, ':')] = (int) $slot;
            }
        }

        return $map;
    }

    /** The slot a page's assistant runs on when its action names none: the most specific namespace of `ai.server_map`, else the server in use */
    public function slotFor(string $path): int
    {
        $best = $this->server;
        $bestLength = -1;
        foreach ($this->serverMap as $ns => $slot) {
            $ns = (string) $ns;
            if (($path === $ns || str_starts_with($path, $ns . ':')) && \strlen($ns) > $bestLength) {
                $best = $slot;
                $bestLength = \strlen($ns);
            }
        }

        return $best;
    }

    /**
     * slotFor() as an action's server: `#{slot}` (slotByName() reads it, so two servers with one
     * name are never confused); null for the server in use
     */
    public function serverFor(string $path): ?string
    {
        $slot = $this->slotFor($path);

        return $slot === $this->server ? null : '#' . $slot;
    }

    /** The settings of the server a page's assistant runs on (slotFor()): this one for the server in use */
    public function forPath(string $path): self
    {
        $slot = $this->slotFor($path);

        return $slot === $this->server ? $this : self::fromConfig(['ai' => $this->section], $slot);
    }

    /** The longest time limit of the servers the assistant may ask: the one in use and those `ai.server_map` names, for a request's own time limit */
    public function longestTimeout(): int
    {
        $longest = $this->timeout;
        foreach (array_unique(array_values($this->serverMap)) as $slot) {
            if ($slot !== $this->server) {
                $longest = max($longest, self::fromConfig(['ai' => $this->section], $slot)->timeout);
            }
        }

        return $longest;
    }
}
