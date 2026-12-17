<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion;

use Reporion\Audit\AuditLog;
use Reporion\Auth\ApiTokens;
use Reporion\Auth\OAuth;
use Reporion\Auth\FlatFileGroupStore;
use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\TwoFactor;
use Reporion\Auth\User;
use Reporion\Controller\AdminAiController;
use Reporion\Controller\AdminDataController;
use Reporion\Controller\AdminGroupsController;
use Reporion\Controller\AdminIndexController;
use Reporion\Controller\AdminMaintenanceController;
use Reporion\Controller\AdminIntegrationsController;
use Reporion\Controller\AdminLibraryController;
use Reporion\Controller\AdminSettingsController;
use Reporion\Controller\AdminReportsController;
use Reporion\Controller\AdminTagsController;
use Reporion\Controller\AdminTrashController;
use Reporion\Controller\AdminUsersController;
use Reporion\Controller\SettingsPanels;
use Reporion\Controller\TaskPanels;
use Reporion\Controller\AiController;
use Reporion\Controller\AskController;
use Reporion\Controller\AuthController;
use Reporion\Controller\CommentsController;
use Reporion\Controller\CompareController;
use Reporion\Controller\EditorController;
use Reporion\Controller\EditorPages;
use Reporion\Controller\ExportController;
use Reporion\Controller\FeedController;
use Reporion\Controller\HomeController;
use Reporion\Controller\JoinController;
use Reporion\Controller\McpController;
use Reporion\Controller\OAuthController;
use Reporion\Controller\LibraryAiController;
use Reporion\Controller\GuideController;
use Reporion\Controller\WorkupController;
use Reporion\Controller\DossierController;
use Reporion\Service\Dossier\Dossier;
use Reporion\Service\Workup\Workup;
use Reporion\Controller\LibraryController;
use Reporion\Controller\MediaController;
use Reporion\Controller\NamespaceController;
use Reporion\Controller\NewPageController;
use Reporion\Controller\NotesController;
use Reporion\Controller\PageController;
use Reporion\Controller\PagesApiController;
use Reporion\Controller\PatientMergeController;
use Reporion\Controller\ProfileController;
use Reporion\Controller\RecallController;
use Reporion\Controller\RenderController;
use Reporion\Controller\RevisionsController;
use Reporion\Controller\SearchController;
use Reporion\Controller\SignController;
use Reporion\Controller\SimilarController;
use Reporion\Controller\StatsController;
use Reporion\Controller\ThemeController;
use Reporion\Controller\TwoFactorController;
use Reporion\Controller\TimelineController;
use Reporion\Controller\VisibilityController;
use Reporion\Controller\WritingAidsController;
use Reporion\Http\ErrorMapper;
use Reporion\Http\PageTemplateRenderer;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\Router;
use Reporion\Http\ApiResponse;
use Reporion\Http\SameOrigin;
use Reporion\Http\SecurityHeaders;
use Reporion\Http\Session;
use Reporion\Http\Throttle;
use Reporion\Support\ClientAddress;
use Reporion\Index\IndexInterface;
use Reporion\Index\Sqlite;
use Reporion\Plugin\Hooks;
use Reporion\Plugin\Loader as PluginLoader;
use Reporion\Schema\Loader;
use Reporion\Service\Accessions;
use Reporion\Service\Ai\Actions as AiActions;
use Reporion\Service\Ai\AiConfig;
use Reporion\Service\Ai\Assistant;
use Reporion\Service\Ai\DefaultPrompts;
use Reporion\Service\Ai\Check as AiCheck;
use Reporion\Service\Ai\CommitNote;
use Reporion\Service\Ai\Context as AiContext;
use Reporion\Service\Ai\EgressGuard;
use Reporion\Service\Ai\Embedder;
use Reporion\Service\Ai\Speaker;
use Reporion\Service\Ai\FailoverProvider;
use Reporion\Service\Ai\FtsExamples;
use Reporion\Service\Ai\Providers;
use Reporion\Service\Ai\ProviderInterface;
use Reporion\Service\ArchiveAsk;
use Reporion\Service\Backup\BackupService;
use Reporion\Service\Checklists;
use Reporion\Service\Comments;
use Reporion\Service\DebugPanels;
use Reporion\Service\EditorPage;
use Reporion\Service\ExamAccessions;
use Reporion\Service\FrontmatterFields;
use Reporion\Service\IndexMaintenance;
use Reporion\Service\InstanceSettings;
use Reporion\Service\Joins;
use Reporion\Service\Maintenance\MaintenanceRunner;
use Reporion\Service\Maintenance\SummarizeTask;
use Reporion\Service\Maintenance\TagReviewTask;
use Reporion\Service\Maintenance\TagTask;
use Reporion\Service\Maintenance\LibraryAbstractsTask;
use Reporion\Service\Maintenance\LibraryNoticesTask;
use Reporion\Service\Maintenance\VectorsTask;
use Reporion\Service\NamespaceDefaults;
use Reporion\Service\NewReport;
use Reporion\Service\OdtExport;
use Reporion\Service\PageMoves;
use Reporion\Service\PatientMerge;
use Reporion\Service\PatientStudies;
use Reporion\Service\PdfExport;
use Reporion\Service\PrintView;
use Reporion\Service\PriorStudy;
use Reporion\Service\Publishing;
use Reporion\Service\Recall;
use Reporion\Service\References;
use Reporion\Service\Render;
use Reporion\Service\Revisions;
use Reporion\Service\Signing;
use Reporion\Service\SiteDevices;
use Reporion\Service\Snippets;
use Reporion\Service\Stats;
use Reporion\Service\TagDictionary;
use Reporion\Service\TagCuration;
use Reporion\Service\Tags;
use Reporion\Service\TemplatePages;
use Reporion\Service\Library\Citations;
use Reporion\Service\Library\Extractor;
use Reporion\Service\Library\Library;
use Reporion\Service\Library\Lookup;
use Reporion\Service\Library\NotebookAsk;
use Reporion\Service\Library\Abstracts;
use Reporion\Service\Library\Analyses;
use Reporion\Service\Library\AudioOverview;
use Reporion\Service\Library\Highlights;
use Reporion\Service\Library\PassageSearch;
use Reporion\Service\Library\LibrarySearch;
use Reporion\Service\Library\LibraryAsk;
use Reporion\Service\Library\WebClip;
use Reporion\Service\Library\SourceAnalysis;
use Reporion\Service\Library\Studio;
use Reporion\Service\TempUploads;
use Reporion\Storage\FileTree;
use Reporion\Storage\PageRecord;
use Reporion\Storage\StorageInterface;
use Reporion\Support\AccessionFormat;
use Reporion\Support\Feeds;
use Throwable;

/**
 * Boot, container, dispatch. No framework (docs/architecture-api.md §2):
 * this wires concrete services once and hands a Router the closures that
 * call them, then lets the enabled plugins add their hooks and routes
 * (Plugin\Loader, docs/architecture-api.md §5).
 */
final class Kernel
{
    /** An open intent younger than this may be a write still running, not a crashed one */
    private const REPLAY_MIN_AGE_SECONDS = 60;

    private function __construct(
        private readonly Router $router,
        private readonly ErrorMapper $errors,
        /** @var list<string> conf['feeds']['namespaces'], cleaned (Support\Feeds::clean) */
        private readonly array $feedNamespaces,
        /** Whether Ask the archive is there (D53), for the quick-navigation list */
        private readonly ?\Closure $askable = null,
        /** @var list<string> `site.trusted_proxies`: proxies whose X-Forwarded-For is believed (Support\ClientAddress) */
        private readonly array $trustedProxies = [],
        /** `auth.require_2fa` (D69): a response for a caller who must set up two-step sign-in first, else null */
        private readonly ?\Closure $mfaGate = null,
        /** `site.base_url` and the session cookie's name, for the same-origin check (Http\SameOrigin) */
        private readonly string $baseUrl = '',
        private readonly string $sessionCookie = 'reporion',
    ) {
    }

    /**
     * The `auth.require_2fa` gate (D69): a signed-in account the policy covers and that has no
     * two-step sign-in yet reaches only /profile/2fa (and signing out) until it sets it up.
     * Screens redirect there, the API answers 403 mfa_setup_required. Bearer tokens are not
     * sessions and pass (a token is revoked on the profile, D69).
     */
    private static function mfaGate(Session $session, TwoFactor $twoFactor, string $policy): ?\Closure
    {
        if (!\in_array($policy, ['owners', 'radiologists', 'all'], true)) {
            return null;
        }

        return static function (Request $request) use ($session, $twoFactor, $policy): ?Response {
            $path = $request->path;
            if ($path === '/logout' || $path === '/theme' || str_starts_with($path, '/login') || str_starts_with($path, '/profile/2fa')
                || $path === '/profile/sessions/end' || str_starts_with($path, '/api/v1/session') || str_starts_with($path, '/assets/')) {
                return null;
            }
            // Only a session is held: a request without the session cookie (a bearer token, anonymous) passes
            if ($request->cookie($session->cookieName()) === null) {
                return null;
            }
            try {
                $user = $session->principal($request);
            } catch (Throwable) {
                return null; // a bad bearer token: the route's own handling answers it
            }
            if ($user === null || $user->tokenNamespaces !== null || $twoFactor->isEnabled($user) || !TwoFactorController::requiredFor($policy, $user)) {
                return null;
            }
            if (str_starts_with($path, '/api/') || $path === '/mcp') {
                return ApiResponse::error(403, 'mfa_setup_required', t('mfa.required'));
            }

            return Response::redirect($request->basePath . '/profile/2fa');
        };
    }

    /**
     * The server's own time zone, for an instance that has none set:
     * /etc/timezone, else the /etc/localtime link, else UTC.
     */
    private static function systemTimezone(): string
    {
        $names = [];
        $file = @file_get_contents('/etc/timezone');
        if (\is_string($file)) {
            $names[] = trim($file);
        }
        $link = @readlink('/etc/localtime');
        if (\is_string($link) && preg_match('#zoneinfo/(.+)$#', $link, $m) === 1) {
            $names[] = $m[1];
        }
        foreach ($names as $name) {
            if (\in_array($name, timezone_identifiers_list(), true)) {
                return $name;
            }
        }

        return 'UTC';
    }

    /**
     * What conf/local.php does not have to say: the built-in value of every
     * setting that the admin screens overlay from data/settings.yaml. conf/
     * keeps only the data directory and the session secret; a local.php that
     * still carries any of these keeps winning over the default.
     */
    private const DEFAULTS = [
        'site' => ['title' => 'Reporion', 'tagline' => 'Imaging reports', 'base_url' => '', 'home_page' => 'site:home'],
        'auth' => ['session_name' => 'reporion', 'session_lifetime' => 86400, 'remember_lifetime' => 2592000, 'require_2fa' => 'off'],
        'pages' => ['trash_purge_days' => 30],
        'accession' => ['pattern' => '{SITE}-{MOD}-{yy}-{seq}', 'seq_pad' => 4],
        'media' => ['max_bytes' => 8388608],
        'export' => ['allow_draft_export' => false, 'allow_public_export' => true, 'pseudonymise_public' => true],
        'feeds' => ['namespaces' => []],
        'references' => ['namespaces' => ['radiology']],
        // The library (docs/library.md): its namespace, the largest file taken, the programs that read files
        'library' => ['namespace' => 'library', 'max_mb' => 50, 'tools' => [], 'lookup' => false, 'web_clip' => false, 'context_tokens' => 32000, 'language' => 'ro'],
        'sites' => [],
        'plugins' => ['enabled' => []],
    ];

    /**
     * The library's language (Admin → Library, `library.language`): what the assistant
     * writes in and the References heading reads, for a notebook or source with no `language`
     *
     * @param array<string, mixed> $config
     */
    public static function libraryLanguage(array $config): string
    {
        $code = \is_array($config['library'] ?? null) ? ($config['library']['language'] ?? null) : null;

        return \is_string($code) && isset(AiContext::LANGUAGES[$code]) ? $code : 'ro';
    }

    /**
     * The library's namespace (`library.namespace`, default `library`)
     *
     * @param array<string, mixed> $config
     */
    public static function libraryNamespace(array $config): string
    {
        $namespace = \is_array($config['library'] ?? null) ? ($config['library']['namespace'] ?? null) : null;

        return \is_string($namespace) && preg_match('/^[a-z0-9-]+(?::[a-z0-9-]+)*$/', $namespace) === 1 ? $namespace : 'library';
    }

    /**
     * The library (docs/library.md), as the web and the CLI make it
     *
     * @param array<string, mixed> $config
     */
    /** The imaging guide (D62): data/guide/ and the index's guide tables, with the IRIS synonyms */
    public static function guide(string $dataRoot, \Reporion\Index\Sqlite $index): \Reporion\Service\Guide\Guide
    {
        return new \Reporion\Service\Guide\Guide($index->guide(), $dataRoot, \dirname(__DIR__) . '/resources/guide-synonyms.json');
    }

    public static function library(array $config, FileTree $storage, IndexInterface $index, ?AuditLog $audit = null): Library
    {
        $data = (string) $config['paths']['data'];
        $settings = \is_array($config['library'] ?? null) ? $config['library'] : [];
        $namespace = self::libraryNamespace($config);
        $tools = array_filter(\is_array($settings['tools'] ?? null) ? $settings['tools'] : [], 'is_string');

        return new Library(
            $storage,
            $index,
            new Extractor($data . '/tmp', $tools),
            new TempUploads($data),
            $namespace,
            max(1, (int) ($settings['max_mb'] ?? 50)) * 1024 * 1024,
            ($settings['lookup'] ?? false) === true ? new Lookup(Lookup::http()) : null,
            new Abstracts($storage, $audit),
            // Find full text (D60): Unpaywall's address set and the lookups on; the PDF is fetched with the web clip's safeguards
            \is_string($settings['unpaywall_email'] ?? null) && $settings['unpaywall_email'] !== '' ? new WebClip(max(1, (int) ($settings['max_mb'] ?? 50)) * 1024 * 1024) : null,
            \is_string($settings['unpaywall_email'] ?? null) ? $settings['unpaywall_email'] : null,
            // OpenAlex's own copy of a PDF (2026-11-04): tried by Find full text when the owner set a key
            \is_string($settings['openalex_key'] ?? null) && $settings['openalex_key'] !== '' ? $settings['openalex_key'] : null,
            $audit,
        );
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function withDefaults(array $config): array
    {
        foreach (self::DEFAULTS as $section => $defaults) {
            $given = \is_array($config[$section] ?? null) ? $config[$section] : [];
            $config[$section] = $given + $defaults;
        }
        $data = (string) $config['paths']['data'];
        $config['paths'] += [
            'index' => $data . '/index.sqlite',
            'state' => $data . '/reporion.sqlite',
            'vectors' => $data . '/vectors.sqlite',
            'audit' => $data . '/audit',
        ];

        return $config;
    }

    /**
     * $config with data/settings.yaml (the admin screens) laid over it, and
     * the instance's timezone, site name, tagline and icon put in place
     * for the front controller and bin/reporion alike.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function withInstanceSettings(array $config): array
    {
        $config = self::withDefaults($config);
        $config = (new InstanceSettings((string) $config['paths']['data']))->applyTo($config);
        $timezone = (string) ($config['site']['timezone'] ?? '');
        if (!\in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = self::systemTimezone();
        }
        $config['site']['timezone'] = $timezone;
        date_default_timezone_set($timezone);
        reporion_instance(array_filter([
            'app.name' => (string) ($config['site']['title'] ?? ''),
            'auth.tagline' => (string) ($config['site']['tagline'] ?? ''),
            'icon' => (string) ($config['site']['icon'] ?? ''),
            // The top nav's brand toggles between the start page and this
            'home_page_path' => (string) ($config['site']['home_page'] ?? ''),
        ], static fn (string $value): bool => $value !== ''));

        return $config;
    }

    /**
     * The guided new-report service: for the front controller, the plugins
     * and bin/reporion alike.
     *
     * @param array<string, mixed> $config
     */
    /**
     * The AI assistant (phase 15): one request at a time per user. An action
     * may name another server (`Model` cell, `{server}:{alias}`); each keeps
     * its own egress rule. $delays replaces the configured retries:`[]`
     * for a caller that cannot wait (a Save's revision note, 2026-10-10).
     *
     * @param array<string, mixed> $config
     * @param ?list<int>           $delays
     */
    public static function assistant(array $config, AiConfig $aiConfig, FileTree $storage, Sqlite $index, AuditLog $audit, ?array $delays = null): Assistant
    {
        $providers = static function (?string $server) use ($config, $aiConfig): ?ProviderInterface {
            $slot = $server === null ? null : AiConfig::slotByName($config, $server);
            if ($server !== null && $slot === null) {
                return null;
            }
            $own = $slot === null ? $aiConfig : AiConfig::fromConfig($config, $slot);
            if ($slot !== null && ($own->endpoint === '' || $own->model === '')) {
                return null;
            }
            $provider = Providers::for($own);
            // Phase 34f: the server's fallback, when it has one that is set up
            $other = $own->fallback !== null ? AiConfig::fromConfig($config, $own->fallback) : null;
            if ($other === null || $other->endpoint === '' || $other->model === '') {
                return $provider;
            }

            return new FailoverProvider($provider, Providers::for($other), $own->serverName, $other->serverName);
        };

        $tags = new TagDictionary((string) $config['paths']['data'], \dirname(__DIR__) . '/resources/synonyms.txt');

        return new Assistant(new AiContext($storage, $index, new FtsExamples($index, $storage), $tags, new Recall($index, $storage), self::libraryLanguage($config)), $providers, $audit, (string) $config['paths']['data'] . '/ai', $delays ?? Assistant::delaysFromConfig($config));
    }

    /**
     * pages:summarize: bulk Summarize (TODO idea 12), for Admin → Reports
     * and bin/reporion alike
     *
     * @param array<string, mixed> $config
     */
    public static function summarizeTask(array $config, FileTree $storage, Sqlite $index, AuditLog $audit): SummarizeTask
    {
        $aiConfig = AiConfig::fromConfig($config);

        return new SummarizeTask($storage, $audit, new AiActions($aiConfig, $storage, $index, self::libraryNamespace($config)), self::assistant($config, $aiConfig, $storage, $index, $audit), $aiConfig->longestTimeout());
    }

    /**
     * pages:tag: bulk Suggest tags (2026-10-08), for Admin → Tags and
     * bin/reporion alike
     *
     * @param array<string, mixed> $config
     */
    public static function tagTask(array $config, string $rootDir, FileTree $storage, Sqlite $index, AuditLog $audit): TagTask
    {
        $aiConfig = AiConfig::fromConfig($config);

        return new TagTask($storage, $audit, new AiActions($aiConfig, $storage, $index, self::libraryNamespace($config)), self::assistant($config, $aiConfig, $storage, $index, $audit), new TagDictionary((string) $config['paths']['data'], $rootDir . '/resources/synonyms.txt'), $aiConfig->longestTimeout());
    }

    /**
     * tags:review: proposals to tidy the tags, the rule's and the
     * assistant's (2026-10-15), for Admin → Tags and bin/reporion alike
     *
     * @param array<string, mixed> $config
     */
    public static function tagReviewTask(array $config, string $rootDir, FileTree $storage, Sqlite $index, AuditLog $audit): TagReviewTask
    {
        $aiConfig = AiConfig::fromConfig($config);

        return new TagReviewTask($index, new TagDictionary((string) $config['paths']['data'], $rootDir . '/resources/synonyms.txt'), new AiActions($aiConfig, $storage, $index, self::libraryNamespace($config)), self::assistant($config, $aiConfig, $storage, $index, $audit), $aiConfig->longestTimeout());
    }

    /**
     * index:vectors: the embeddings of Similar reports (phase 34e), for
     * Admin → AI and bin/reporion alike
     *
     * @param array<string, mixed> $config
     */
    public static function vectorsTask(array $config, FileTree $storage, Sqlite $index): VectorsTask
    {
        return new VectorsTask($storage, $index, Embedder::fromConfig($config), AiConfig::fromConfig($config)->timeout, self::libraryNamespace($config));
    }

    /**
     * library:abstracts: each library source's abstract page, for Admin → Library and
     * bin/reporion alike
     *
     * @param array<string, mixed> $config
     */
    public static function libraryAbstractsTask(array $config, FileTree $storage, Sqlite $index, AuditLog $audit): LibraryAbstractsTask
    {
        return new LibraryAbstractsTask(self::library($config, $storage, $index, $audit));
    }

    /**
     * library:digest: the assistant's one-line summary and key points of each library source that
     * lacks them, for Admin → Library and the CLI
     *
     * @param array<string, mixed> $config
     */
    public static function libraryDigestTask(array $config, FileTree $storage, Sqlite $index, AuditLog $audit): \Reporion\Service\Maintenance\LibraryDigestTask
    {
        $aiConfig = AiConfig::fromConfig($config);
        $actions = new AiActions($aiConfig, $storage, $index, self::libraryNamespace($config));

        return new \Reporion\Service\Maintenance\LibraryDigestTask(
            self::library($config, $storage, $index, $audit),
            $storage,
            $audit,
            new \Reporion\Service\Library\SourceAnalysis($actions, self::assistant($config, $aiConfig, $storage, $index, $audit), max(4000, (int) ($config['library']['context_tokens'] ?? 32000)), new Abstracts($storage)),
            new Analyses($storage, $index),
            $aiConfig->longestTimeout(),
        );
    }

    /**
     * Two library sources that are one article folded into one (D60): the web's endpoint and library:merge
     */
    public static function libraryMerge(array $config, FileTree $storage, IndexInterface $index, AuditLog $audit): \Reporion\Service\Library\Merge
    {
        $analyses = new Analyses($storage, $index);

        return new \Reporion\Service\Library\Merge(self::library($config, $storage, $index, $audit), $storage, $audit, new PageMoves($storage, $audit, self::libraryNamespace($config), $analyses), $analyses);
    }

    /**
     * library:notices: each library source asked of CrossRef and PubMed for a retraction, for Admin →
     * Maintenance and the CLI
     */
    public static function libraryNoticesTask(array $config, FileTree $storage, Sqlite $index, AuditLog $audit): LibraryNoticesTask
    {
        return new LibraryNoticesTask(self::library($config, $storage, $index, $audit), (string) $config['paths']['data'] . '/maintenance/library-notices.json');
    }

    public static function newReport(array $config, string $rootDir, Sqlite $index, FileTree $storage, Accessions $accessions, Loader $schemas): NewReport
    {
        return new NewReport(
            $storage,
            $index,
            $accessions,
            $schemas,
            self::schemaModalities($rootDir),
            \is_array($config['sites'] ?? null) ? $config['sites'] : [],
            \is_array($config['reports']['modality_namespaces'] ?? null) ? $config['reports']['modality_namespaces'] : [],
        );
    }

    /**
     * Plugins (docs/architecture-api.md §5): loads the enabled ones with the
     * services they may ask for: never the filesystem or the PDO handle (D9).
     *
     * @param array<string, mixed> $config
     *
     * @return array{0: PluginLoader, 1: \Reporion\Plugin\Registry}
     */
    public static function loadPlugins(array $config, string $rootDir, FileTree $storage, Sqlite $index, AuditLog $audit, NewReport $newReport, Render $render, Hooks $hooks): array
    {
        $loader = new PluginLoader((string) ($config['paths']['plugins'] ?? $rootDir . '/plugins'));
        $registry = $loader->load(
            array_values(array_filter((array) ($config['plugins']['enabled'] ?? []), 'is_string')),
            [
                StorageInterface::class => $storage,
                IndexInterface::class => $index,
                AuditLog::class => $audit,
                NewReport::class => $newReport,
                Render::class => $render,
                // Files kept only until used (data/tmp): the dicom plugin's uploaded file
                TempUploads::class => new TempUploads((string) $config['paths']['data']),
                // The sites' devices: read, and link a PACS scanner to one (the dicom plugin)
                // Whether an owner sees the collapsed Debug panels (Admin → General → Debug)
                DebugPanels::class => new DebugPanels(($config['debug']['panels'] ?? false) === true),
                SiteDevices::class => new SiteDevices(new InstanceSettings((string) $config['paths']['data']), \is_array($config['sites'] ?? null) ? $config['sites'] : []),
            ],
            \is_array($config['plugins']['settings'] ?? null) ? $config['plugins']['settings'] : [],
            $hooks,
        );

        return [$loader, $registry];
    }

    /**
     * The modalities that have a schema (resources/schema/{mod}.json), in
     * upper case: MR, CT, US, XR, MG.
     *
     * @return list<string>
     */
    private static function schemaModalities(string $rootDir): array
    {
        $codes = [];
        foreach (glob($rootDir . '/resources/schema/*.json') ?: [] as $file) {
            if (basename($file) !== 'base.json') {
                $codes[] = strtoupper(basename($file, '.json'));
            }
        }
        sort($codes);

        return $codes;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function boot(array $config): self
    {
        $rootDir = \dirname(__DIR__);
        $config = self::withInstanceSettings($config);

        // Admin → Tags' dictionary; its synonyms are D28's search expansion
        $tagDictionary = new TagDictionary((string) $config['paths']['data'], $rootDir . '/resources/synonyms.txt');
        $index = new Sqlite((string) $config['paths']['index'], $rootDir . '/migrations', $tagDictionary->searchGroups(...), (string) $config['paths']['state'], (string) $config['paths']['vectors'], self::libraryNamespace($config), (string) ($config['auth']['session_secret'] ?? ''));
        $storage = new FileTree((string) $config['paths']['data'], $index, (string) $config['paths']['state']);
        // A page on disk the index lacks is put right when a signed-in lookup misses it (FileTree::adopt())
        $index->onMiss($storage->adopt(...));
        // Crash recovery (invariant 7): finish writes a crash left half-done.
        // Never fails the request; the next one simply tries again. Logged
        // by class, file and line only: an exception message may carry a page path (invariant 8).
        try {
            $storage->replayCrashedWrites(self::REPLAY_MIN_AGE_SECONDS);
        } catch (Throwable $e) {
            error_log(\sprintf('reporion: journal replay failed: %s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
        }
        $groups = new FlatFileGroupStore((string) $config['paths']['data']);
        $users = new FlatFileUserStore((string) $config['paths']['data'], $groups);
        // Every byline (namespace table, revisions, the page header) reads
        // this instead of a raw username (TODO 13, display_name() in lang.php);
        // the accounts are read only once a byline is shown
        reporion_directory(static function () use ($users): array {
            $directory = [];
            foreach ($users->all() as $account) {
                $directory[$account->username] = $account->shortName();
            }

            return $directory;
        });
        $audit = new AuditLog((string) ($config['paths']['audit'] ?? $config['paths']['data'] . '/audit'), (string) ($config['auth']['session_secret'] ?? ''));
        // Failed sign-ins, bearer tokens, OAuth registrations and redeemed codes (D56 hardening): a status note in data/tmp
        $throttle = new Throttle((string) $config['paths']['data'] . '/tmp/throttle.json');
        $render = new Render(new Citations($storage, self::libraryNamespace($config)), self::libraryLanguage($config));
        $session = new Session(
            (string) $config['auth']['session_secret'],
            (string) $config['auth']['session_name'],
            (int) $config['auth']['session_lifetime'],
            $users,
            $apiTokens = new ApiTokens($users),
            $throttle,
            $audit,
            (int) $config['auth']['remember_lifetime'],
        );

        $trashPurgeDays = (int) $config['pages']['trash_purge_days'];
        // Phase 25: a report's reference pages, from its exams' templates
        // A report's exam templates, read once per request for both its checklists and its references
        $templatePages = new TemplatePages($storage, $index);
        $references = new References($storage, $index, $render, $templatePages);
        // The AI assistant (phase 15): off until configured (D15)
        $aiConfig = AiConfig::fromConfig($config);
        $aiActions = new AiActions($aiConfig, $storage, $index, self::libraryNamespace($config));
        // Similar reports (phase 34e): the one embedding model, when one is set up
        $embedModel = Embedder::fromConfig($config)?->model;
        // A report's vector: none (null), made from its text as it is now (true), or from an older one (false)
        $vectorState = $embedModel !== null ? static fn (PageRecord $page): ?bool => Embedder::vectorState($index, $embedModel, $page) : null;
        $commonMin = Embedder::commonMin($config);
        // Why a report has no Similar reports: normal (its tag) or a stock conclusion
        $similarExcluded = $embedModel !== null ? static fn (string $pid): ?string => $index->similarExcluded($pid, $embedModel, $commonMin) : null;
        $highlights = new Highlights($storage, $index, new Comments($storage, $audit), self::libraryNamespace($config));
        $templates = new PageTemplateRenderer($render, $index, $references, $aiActions, $vectorState, $similarExcluded, self::libraryNamespace($config), new Analyses($storage, $index), Speaker::fromConfig($config) !== null, ($config['library']['lookup'] ?? false) === true, ($config['library']['lookup'] ?? false) === true && \is_string($config['library']['unpaywall_email'] ?? null) && $config['library']['unpaywall_email'] !== '', $highlights, new \Reporion\Service\HeadChildren($index, $storage, $render));
        $similar = new SimilarController($index, $embedModel, Embedder::minScore($config), $commonMin);
        // Recall while writing (D50): the editor's passages from finished reports, no AI
        $schemas = new Loader($rootDir . '/resources/schema');
        $moves = new PageMoves($storage, $audit, self::libraryNamespace($config), new Analyses($storage, $index));
        $feeds = new FeedController(
            $index,
            array_values((array) ($config['feeds']['namespaces'] ?? [])),
            rtrim((string) ($config['site']['base_url'] ?? ''), '/'),
            (string) ($config['site']['title'] ?? 'Reporion'),
        );
        $publishing = new Publishing($storage, $audit);
        $visibility = new VisibilityController($storage, $index, $publishing);
        $pages = new PageController($storage, $index, $templates, $trashPurgeDays, new Revisions($storage, $schemas), $audit, $moves);
        $renderController = new RenderController($render);
        // Dashboard filter chips and /stats: one per modality schema (resources/schema/*.json)
        $modalities = array_values(array_map(
            static fn (string $file): string => strtoupper(basename($file, '.json')),
            array_filter(glob($rootDir . '/resources/schema/*.json') ?: [], static fn (string $file): bool => basename($file) !== 'base.json')
        ));
        $stats = new Stats($index, HomeController::STALE_DAYS);
        $home = new HomeController(
            $storage,
            $index,
            $templates,
            (string) $config['site']['home_page'],
            $modalities,
            $stats,
            new \Reporion\Service\StorageStats((string) $config['paths']['data']),
        );
        // /stats site filter: site key => its name (Admin → Reports → Sites)
        $siteNames = [];
        foreach (\is_array($config['sites'] ?? null) ? $config['sites'] : [] as $key => $site) {
            $siteNames[(string) $key] = \is_array($site) && \is_string($site['name'] ?? null) && $site['name'] !== '' ? $site['name'] : (string) $key;
        }
        $statsController = new StatsController($stats, $index, $siteNames, $modalities);
        // $ask is made below, with the assistant: read when a search renders
        $ask = null;
        $search = new SearchController($index, static function () use (&$ask): bool {
            return $ask instanceof AskController && $ask->available();
        }, self::libraryNamespace($config));
        $settingsPanels = new SettingsPanels(new InstanceSettings((string) $config['paths']['data']), $config);
        $maintenanceRunner = MaintenanceRunner::standard($storage, $index, $audit, (string) $config['paths']['data'], $trashPurgeDays, [self::summarizeTask($config, $storage, $index, $audit), self::tagTask($config, $rootDir, $storage, $index, $audit), self::tagReviewTask($config, $rootDir, $storage, $index, $audit), self::vectorsTask($config, $storage, $index), self::libraryAbstractsTask($config, $storage, $index, $audit), self::libraryNoticesTask($config, $storage, $index, $audit), self::libraryDigestTask($config, $storage, $index, $audit)]);
        $backupService = new BackupService((string) $config['paths']['data'], $rootDir . '/conf', $audit->directory());
        $taskPanels = new TaskPanels($maintenanceRunner, $index);
        $adminLibrary = new AdminLibraryController($index, $settingsPanels, $taskPanels);
        $tags = new Tags($storage, $index, $audit);
        $adminTags = new AdminTagsController($index, new TagCuration($index, $tags, $tagDictionary, $audit, $maintenanceRunner), $tagDictionary, $audit, $maintenanceRunner);
        $media = new MediaController($storage, $index, $audit, (int) ($config['media']['max_bytes'] ?? 8 * 1024 * 1024));
        $libraryController = new LibraryController(
            self::library($config, $storage, $index, $audit),
            $storage,
            $index,
            $audit,
            $highlights,
            // Web clip (phase 7): off unless an owner turns it on
            ($config['library']['web_clip'] ?? false) === true ? new WebClip(max(1, (int) ($config['library']['max_mb'] ?? 50)) * 1024 * 1024) : null,
            $throttle,
            new LibrarySearch($index, self::libraryNamespace($config)),
            // Ask the library's panel: the assistant on and the library's profile has the prompt
            static fn (): bool => $aiConfig->isConfigured() && $aiActions->special(self::libraryNamespace($config), 'ask-library') !== null,
            self::libraryMerge($config, $storage, $index, $audit),
            new \Reporion\Service\Library\Related($index, self::libraryNamespace($config), \Reporion\Service\Ai\Embedder::minScore($config)),
            new \Reporion\Service\Library\OnlineSearch(self::library($config, $storage, $index, $audit), ($config['library']['search'] ?? false) === true ? new Lookup(Lookup::http()) : null),
            // Covers: the first page of a source's PDF, drawn by pdftoppm (the OCR's program) and kept beside the PDF
            new \Reporion\Service\Library\Thumbnails($storage, \is_string($config['library']['tools']['pdftoppm'] ?? null) && $config['library']['tools']['pdftoppm'] !== '' ? $config['library']['tools']['pdftoppm'] : 'pdftoppm'),
            // An account's own marks on sources (reading status, star) are kept in its file
            $users,
        );
        // Failed sign-ins, OAuth registrations and redeemed codes (D56 hardening): a status note in data/tmp
        // Two-factor sign-in (D69): its secrets sealed with a key derived from the session secret
        $twoFactor = new TwoFactor($users, (string) $config['auth']['session_secret']);
        $auth = new AuthController($users, $session, $audit, $throttle, $twoFactor);
        $twoFactorProfile = new TwoFactorController($twoFactor, $session, $index, $audit, (string) ($config['site']['title'] ?? 'Reporion'), (string) $config['auth']['require_2fa'], $throttle);
        $theme = new ThemeController();
        $notes = new NotesController();
        $signing = new Signing($storage, $schemas, $audit);
        $archivePage = new \Reporion\Controller\ArchiveController($storage, new \Reporion\Service\Archiving($storage, $audit));
        $signPage = new SignController($storage, $index, $signing, $aiActions, $audit);
        $accessions = new Accessions(
            $storage,
            $index,
            (string) ($config['accession']['pattern'] ?? AccessionFormat::DEFAULT_PATTERN),
            (int) ($config['accession']['seq_pad'] ?? AccessionFormat::DEFAULT_PAD),
        );
        $adminReports = new AdminReportsController(new InstanceSettings((string) $config['paths']['data']), $config, $index, $audit, $settingsPanels, $taskPanels);
        $examAccessions = new ExamAccessions($accessions, \is_array($config['sites'] ?? null) ? $config['sites'] : []);
        $pagesApi = new PagesApiController($storage, $signing, $audit, $moves, $index, $render, $publishing, $examAccessions, self::libraryNamespace($config));
        // The MCP server (D56): the wiki for MCP clients, by bearer token only
        $baseUrl = rtrim((string) ($config['site']['base_url'] ?? ''), '/');
        $mcpAccess = \in_array($config['mcp']['access'] ?? 'local', McpController::ACCESS, true) ? (string) ($config['mcp']['access'] ?? 'local') : 'off';
        $mcp = new McpController($index, $storage, $audit, (bool) ($config['mcp']['reports'] ?? false), $baseUrl, $pagesApi, static fn (Request $r): bool => $session->tokenWrites($r) && (($config['mcp']['write_anywhere'] ?? false) === true || McpController::isLocal($r)), $mcpAccess, self::guide((string) $config['paths']['data'], $index));
        // Its OAuth 2.1 (D56, phase 3), for claude.ai and Desktop: offered only with site.base_url set
        $oauth = new OAuthController(
            new OAuth((string) $config['auth']['session_secret'], array_values(array_filter((array) ($config['mcp']['redirect_uris'] ?? []), static fn (mixed $u): bool => \is_string($u) && str_starts_with($u, 'https://')))),
            $apiTokens, $users, $audit, $index,
            (string) $config['auth']['session_secret'] !== '' && $mcpAccess === 'on' ? $baseUrl : '',
            $throttle,
        );
        $frontmatterFields = new FrontmatterFields(
            $schemas,
            $index,
            \is_array($config['sites'] ?? null) ? $config['sites'] : [],
            // Phase 25: where a template's References picker looks; none set means radiology
            array_values(array_filter((array) ($config['references']['namespaces'] ?? []), 'is_string')) ?: ['radiology'],
        );
        // The editor's report aids, on a stored report or one not written yet (Service\EditorPage)
        // A page's comments (D52): beside the page, never in it
        $comments = new CommentsController($index, new Comments($storage, $audit));
        $editorPage = new EditorPage($index, $storage, $frontmatterFields);
        $editorPages = new EditorPages($index, $editorPage);
        $recall = new RecallController($editorPages, new Recall($index, $storage));
        // The editor's checks and prior section (D51): rules and the index, no AI
        $writingAids = new WritingAidsController($editorPages, new PriorStudy($storage, $index), self::guide((string) $config['paths']['data'], $index));
        $textFlow = new Controller\TextFlowController();
        $assistant = self::assistant($config, $aiConfig, $storage, $index, $audit);
        // Plugins listen on these (and add routes); the Ask screen asks them for outside passages
        $hooks = new Hooks();
        // Ask the archive (D53): a question answered from the passages the caller can read
        $ask = new AskController(
            $aiConfig,
            $aiActions,
            $assistant,
            // Reports are also found by meaning when an embedding model is set up (their conclusions' vectors, index:vectors)
            new ArchiveAsk($index, $embedModel !== null ? ['model' => $embedModel, 'min' => Embedder::minScore($config), 'common' => $commonMin] : null),
            $index,
            $hooks,
            Embedder::fromConfig($config),
        );
        $libraryTokens = max(4000, (int) ($config['library']['context_tokens'] ?? 32000));
        // Phase 7: passages found by meaning too, when an embedding model is set and index:vectors has run
        $passageSearch = new PassageSearch(Embedder::fromConfig($config), $index, Embedder::minScore($config));
        $notebookAsk = new NotebookAsk($aiActions, $assistant, $storage, $index, self::libraryNamespace($config), $libraryTokens, $passageSearch);
        $libraryAi = new LibraryAiController(
            $aiConfig,
            $assistant,
            new SourceAnalysis($aiActions, $assistant, $libraryTokens, new Abstracts($storage), \is_string($config['ai']['speech_language'] ?? null) ? $config['ai']['speech_language'] : ''),
            $notebookAsk,
            new Studio($aiActions, $assistant, $notebookAsk, $libraryTokens, self::libraryLanguage($config), \is_string($config['ai']['speech_language'] ?? null) ? $config['ai']['speech_language'] : '', new Analyses($storage, $index)),
            self::libraryNamespace($config),
            $storage,
            $index,
            new Analyses($storage, $index),
            $audit,
            // Phase 8: the audio overview, when Admin → AI names a speech model
            ($speaker = Speaker::fromConfig($config)) !== null
                ? new AudioOverview($speaker, $assistant, (string) $config['paths']['data'] . '/tmp', \is_string($config['library']['tools']['ffmpeg'] ?? null) ? $config['library']['tools']['ffmpeg'] : 'ffmpeg')
                : null,
            // Ask the library (2026-11-02): every source, never reports
            new LibraryAsk($aiActions, $assistant, $storage, $passageSearch, self::libraryNamespace($config), $libraryTokens),
        );
        $ai = new AiController(
            $aiConfig,
            $aiActions,
            $assistant,
            $storage,
            $index,
            $tagDictionary,
            $editorPage,
        );
        $adminAi = new AdminAiController(new InstanceSettings((string) $config['paths']['data']), $config, $aiActions, new AiCheck(new EgressGuard()), $index, $audit, new DefaultPrompts($storage, $rootDir . '/resources/prompts'), self::libraryNamespace($config), $taskPanels);
        $adminUsers = new AdminUsersController($users, $groups, $index, $audit, $twoFactor);
        $adminGroups = new AdminGroupsController($groups, $users, $index, $audit);
        $revisions = new RevisionsController($storage, $index, $audit, $render);
        $patientStudies = new PatientStudies($index);
        $timeline = new TimelineController($storage, $index, $patientStudies, $aiActions, $audit);
        $compare = new CompareController($storage, $index, $patientStudies, $render, $aiActions);
        $patientMerge = new PatientMergeController($index, new PatientMerge($storage, $audit));
        $editor = new EditorController($storage, $index, $audit, $patientStudies, new Snippets($index, $storage), $examAccessions, $frontmatterFields, $aiActions, $aiConfig, new Checklists($storage, $index, $templatePages), $references, ($config['editor']['save_stays_open'] ?? false) === true, new CommitNote($aiActions, self::assistant($config, $aiConfig, $storage, $index, $audit, delays: [])), new NamespaceDefaults($index), self::libraryNamespace($config), $moves);
        $export = new ExportController(
            $storage,
            $index,
            new PrintView(
                $render,
                $storage,
                $users,
                (array) ($config['sites'] ?? []),
                rtrim((string) ($config['site']['base_url'] ?? ''), '/'),
                $rootDir . '/assets/css/print.css',
            ),
            new PdfExport($rootDir . '/assets'),
            new OdtExport(),
            $audit,
            (array) ($config['export'] ?? []),
            new \Reporion\Service\HeadChildren($index, $storage, $render),
        );
        $profile = new ProfileController($users, $index, $audit, $apiTokens, $groups, $session, $twoFactor);
        $adminTrash = new AdminTrashController($storage, $audit);
        $indexMaintenance = new IndexMaintenance($storage, $index, (string) $config['paths']['data'], $audit->directory());
        $adminIndex = new AdminIndexController($indexMaintenance, $audit);
        $adminData = new AdminDataController($indexMaintenance, $storage, $index, $taskPanels, $settingsPanels, $backupService, $trashPurgeDays);
        $newReport = self::newReport($config, $rootDir, $index, $storage, $accessions, $schemas);
        $join = new JoinController(new Joins($storage, $index, $moves, $audit, $newReport->modalityNamespaces()), $index);
        [$pluginLoader, $plugins] = self::loadPlugins($config, $rootDir, $storage, $index, $audit, $newReport, $render, $hooks);
        reporion_plugin_strings($pluginLoader->strings($plugins->loaded));
        reporion_plugin_ui($plugins->ui());
        $adminIntegrations = new AdminIntegrationsController(new InstanceSettings((string) $config['paths']['data']), $config, $plugins, $index, $audit, $settingsPanels);
        $debugPanels = new DebugPanels(($config['debug']['panels'] ?? false) === true);
        $newPage = new NewPageController($storage, $index, $audit, $newReport, $hooks, $editor, $debugPanels, self::libraryNamespace($config));
        $namespace = new NamespaceController($index, $storage, $render, $moves, $tags, $audit);

        // The admin tabs (Support\AdminTabs): a settings save or a task run refused is shown on the tab
        // that holds its form, so these two are made once every tab's screen exists
        $adminSettings = new AdminSettingsController(new InstanceSettings((string) $config['paths']['data']), $settingsPanels, $index, $audit, [
            'data' => static fn (Request $r, User $u, string $error, string $section): Response => $adminData->show($r, $u, $error, $section),
            'reports' => static fn (Request $r, User $u, string $error, string $section): Response => $adminReports->refused($r, $u, $error, $section),
            'library' => static fn (Request $r, User $u, string $error, string $section): Response => $adminLibrary->show($r, $u, $error, $section),
            'integrations' => static fn (Request $r, User $u, string $error, string $section): Response => $adminIntegrations->refused($r, $u, $error, $section),
        ]);
        $adminMaintenance = new AdminMaintenanceController($maintenanceRunner, null, $backupService, $audit, [
            'data' => static fn (Request $r, User $u, string $error): Response => $adminData->show($r, $u, $error),
            'reports' => static fn (Request $r, User $u, string $error): Response => $adminReports->refused($r, $u, $error),
            'library' => static fn (Request $r, User $u, string $error): Response => $adminLibrary->show($r, $u, $error),
            'ai' => static fn (Request $r, User $u, string $error): Response => $adminAi->refusedTask($r, $u, $error),
        ]);

        $router = new Router();
        $router->get('/', static fn (Request $request, array $params): Response
            => $home->home($request, $session->principal($request)));
        // Must be registered before the /{path} catch-all: first match wins.
        $router->get('/stats', static fn (Request $request, array $params): Response
            => $statsController->show($request, $session->principal($request)));
        $router->get('/stats.csv', static fn (Request $request, array $params): Response
            => $statsController->csv($request, $session->principal($request)));
        $router->get('/search', static fn (Request $request, array $params): Response
            => $search->search($request, $session->principal($request)));
        $router->get('/login', static fn (Request $request, array $params): Response => $auth->form($request));
        $router->post('/login', static fn (Request $request, array $params): Response => $auth->login($request));
        $router->get('/login/2fa', static fn (Request $request, array $params): Response => $auth->mfaForm($request));
        $router->post('/login/2fa', static fn (Request $request, array $params): Response => $auth->mfaVerify($request));
        $router->post('/logout', static fn (Request $request, array $params): Response => $auth->logout($request));
        // The notes app (D55): its shell, worker and manifest; it talks to /api/v1 only
        $router->get('/notes', static fn (Request $request, array $params): Response => $notes->shell($request));
        $router->get('/notes/sw.js', static fn (Request $request, array $params): Response => $notes->serviceWorker($request));
        $router->get('/notes/manifest.webmanifest', static fn (Request $request, array $params): Response => $notes->manifest($request));
        $router->post('/notes/share', static fn (Request $request, array $params): Response => $notes->share($request));
        $router->post('/theme', static fn (Request $request, array $params): Response => $theme->set($request));
        $router->post('/palette', static fn (Request $request, array $params): Response => $theme->setPalette($request));
        $router->post('/mcp', static fn (Request $request, array $params): Response
            => $mcp->handle($request, $mcp->available($request) ? $session->principal($request) : null));
        $router->get('/.well-known/oauth-protected-resource', static fn (Request $request, array $params): Response => $oauth->resourceMetadata());
        $router->get('/.well-known/oauth-protected-resource/mcp', static fn (Request $request, array $params): Response => $oauth->resourceMetadata());
        $router->get('/.well-known/oauth-authorization-server', static fn (Request $request, array $params): Response => $oauth->serverMetadata());
        $router->post('/oauth/register', static fn (Request $request, array $params): Response => $oauth->register($request));
        $router->get('/oauth/authorize', static fn (Request $request, array $params): Response
            => $oauth->authorize($request, $session->principal($request)));
        $router->post('/oauth/authorize', static fn (Request $request, array $params): Response
            => $oauth->decide($request, $session->principal($request)));
        $router->post('/oauth/token', static fn (Request $request, array $params): Response => $oauth->token($request));
        // JSON API, versioned under /api/v1 (docs/architecture-api.md §3)
        // distinct from the bare SSR routes above, even where names overlap
        // (e.g. GET /search vs GET /api/v1/search).
        $router->get('/api/v1/session', static fn (Request $request, array $params): Response
            => $auth->apiShow($request, $session->principal($request)));
        $router->post('/api/v1/session', static fn (Request $request, array $params): Response => $auth->apiLogin($request));
        $router->post('/api/v1/session/2fa', static fn (Request $request, array $params): Response => $auth->apiMfaVerify($request));
        $router->delete('/api/v1/session', static fn (Request $request, array $params): Response => $auth->apiLogout($request));
        $router->get('/api/v1/search', static fn (Request $request, array $params): Response
            => $search->suggest($request, $session->principal($request)));
        $router->post('/api/v1/ai/complete', static fn (Request $request, array $params): Response
            => $ai->complete($request, $session->principal($request)));
        $router->get('/api/v1/ai/providers', static fn (Request $request, array $params): Response
            => $ai->providers($request, $session->principal($request)));
        $router->post('/api/v1/render', static fn (Request $request, array $params): Response
            => $renderController->render($request, $session->principal($request)));
        $router->post('/api/v1/media', static fn (Request $request, array $params): Response
            => $media->upload($request, $session->principal($request)));
        $router->get('/media/{sha:[0-9a-f]+}.{ext:png|jpg|gif|webp}', static fn (Request $request, array $params): Response
            => $media->show($request, $params['sha'], $params['ext'], $session->principal($request)));
        $router->post('/api/v1/library/uploads', static fn (Request $request, array $params): Response
            => $libraryController->upload($request, $session->principal($request)));
        $router->post('/api/v1/library/clip', static fn (Request $request, array $params): Response
            => $libraryController->clip($request, $session->principal($request)));
        $router->get('/api/v1/library/duplicates', static fn (Request $request, array $params): Response
            => $libraryController->duplicates($request, $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/file', static fn (Request $request, array $params): Response
            => $libraryController->attachFile($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/fulltext', static fn (Request $request, array $params): Response
            => $libraryController->fulltext($request, $params['pid'], $session->principal($request)));
        $router->get('/api/v1/library/online', static fn (Request $request, array $params): Response
            => $libraryController->online($request, $session->principal($request)));
        $router->post('/api/v1/library/online', static fn (Request $request, array $params): Response
            => $libraryController->addOnline($request, $session->principal($request)));
        $router->get('/api/v1/library/{pid:[0-9A-Z]+}/related', static fn (Request $request, array $params): Response
            => $libraryController->related($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/merge', static fn (Request $request, array $params): Response
            => $libraryController->merge($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/highlights', static fn (Request $request, array $params): Response
            => $libraryController->highlight($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/passages', static fn (Request $request, array $params): Response
            => $libraryController->passage($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/analyze', static fn (Request $request, array $params): Response
            => $libraryAi->analyze($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/ask', static fn (Request $request, array $params): Response
            => $libraryAi->askLibrary($request, $session->principal($request)));
        $router->post('/api/v1/notebook/ask', static fn (Request $request, array $params): Response
            => $libraryAi->askNotebook($request, $session->principal($request)));
        $router->post('/api/v1/notebook/compose', static fn (Request $request, array $params): Response
            => $libraryAi->compose($request, $session->principal($request)));
        $router->post('/api/v1/notebook/keep', static fn (Request $request, array $params): Response
            => $libraryAi->keepAnswer($request, $session->principal($request)));
        $router->post('/api/v1/notebook/studio', static fn (Request $request, array $params): Response
            => $libraryAi->studio($request, $session->principal($request)));
        $router->post('/api/v1/notebook/audio', static fn (Request $request, array $params): Response
            => $libraryAi->audioAgain($request, $session->principal($request)));
        $router->post('/api/v1/library/import', static fn (Request $request, array $params): Response
            => $libraryController->import($request, $session->principal($request)));
        $router->post('/api/v1/library', static fn (Request $request, array $params): Response
            => $libraryController->confirm($request, $session->principal($request)));
        // The imaging guide (D62): public, signed in or not
        $guideController = new GuideController(self::guide((string) $config['paths']['data'], $index), $index, $throttle);
        $router->get('/guide', static fn (Request $request, array $params): Response
            => $guideController->page($request, $session->principal($request)));
        $router->get('/guide/{key:[0-9a-f]+}', static fn (Request $request, array $params): Response
            => $guideController->situation($request, $params['key'], $session->principal($request)));
        $router->get('/api/v1/guide', static fn (Request $request, array $params): Response
            => $guideController->search($request, $session->principal($request)));
        $router->get('/api/v1/guide/{key:[0-9a-f]+}', static fn (Request $request, array $params): Response
            => $guideController->one($request, $params['key'], $session->principal($request)));
        $router->get('/library', static fn (Request $request, array $params): Response
            => $libraryController->index($request, $session->principal($request)));
        $router->get('/api/v1/library/search', static fn (Request $request, array $params): Response
            => $libraryController->search($request, $session->principal($request)));
        $router->get('/library/add', static fn (Request $request, array $params): Response
            => $libraryController->add($request, $session->principal($request)));
        $router->get('/library/export', static fn (Request $request, array $params): Response
            => $libraryController->export($request, $session->principal($request)));
        $router->put('/api/v1/library/{pid:[0-9A-Z]+}/record', static fn (Request $request, array $params): Response
            => $libraryController->record($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/lookup', static fn (Request $request, array $params): Response
            => $libraryController->lookup($request, $params['pid'], $session->principal($request)));
        $router->get('/library/audio/{pid:[0-9A-Z]+}', static fn (Request $request, array $params): Response
            => $libraryController->audio($request, $params['pid'], $session->principal($request)));
        $router->get('/library/flashcards/{pid:[0-9A-Z]+}', static fn (Request $request, array $params): Response
            => $libraryController->flashcards($request, $params['pid'], $session->principal($request)));
        $router->get('/api/v1/library/card', static fn (Request $request, array $params): Response
            => $libraryController->card($request, $session->principal($request)));
        $router->put('/api/v1/library/{pid:[0-9A-Z]+}/mark', static fn (Request $request, array $params): Response
            => $libraryController->mark($request, $params['pid'], $session->principal($request)));
        $router->post('/api/v1/library/{pid:[0-9A-Z]+}/tags', static fn (Request $request, array $params): Response
            => $libraryController->tags($request, $params['pid'], $session->principal($request)));
        $router->get('/library/thumb/{pid:[0-9A-Z]+}', static fn (Request $request, array $params): Response
            => $libraryController->thumb($request, $params['pid'], $session->principal($request)));
        $router->get('/library/file/{pid:[0-9A-Z]+}', static fn (Request $request, array $params): Response
            => $libraryController->original($request, $params['pid'], $session->principal($request)));
        $router->get('/api/v1/pages', static fn (Request $request, array $params): Response
            => $pagesApi->index($request, $session->principal($request)));
        $router->get('/ask', static fn (Request $request, array $params): Response
            => $ask->show($request, $session->principal($request)));
        $router->post('/api/v1/ask', static fn (Request $request, array $params): Response
            => $ask->ask($request, $session->principal($request)));
        $router->post('/api/v1/recall', static fn (Request $request, array $params): Response
            => $recall->find($request, $session->principal($request)));
        // Workup (D63): the evidence for the report in front, then one synthesis
        $workup = new WorkupController($editorPages, new Workup(
            $aiActions,
            $assistant,
            $storage,
            $index,
            new PriorStudy($storage, $index),
            new ArchiveAsk($index, $embedModel !== null ? ['model' => $embedModel, 'min' => Embedder::minScore($config), 'common' => $commonMin] : null),
            $passageSearch,
            self::guide((string) $config['paths']['data'], $index),
            self::libraryNamespace($config),
        ), $aiConfig);
        $router->post('/api/v1/workup', static fn (Request $request, array $params): Response
            => $workup->workup($request, $session->principal($request)));
        // Dossier (D64): a patient's folder read (OCR for scans) and summed up for the report in front; nothing kept
        $dossierTools = \is_array($config['library']['tools'] ?? null) ? array_filter($config['library']['tools'], 'is_string') : [];
        $dossier = new DossierController($editorPages, new Dossier($aiActions, $assistant, new Extractor((string) $config['paths']['data'] . '/tmp', $dossierTools)), $aiConfig);
        $router->post('/api/v1/dossier', static fn (Request $request, array $params): Response
            => $dossier->read($request, $session->principal($request)));
        $router->post('/api/v1/checks', static fn (Request $request, array $params): Response
            => $writingAids->checks($request, $session->principal($request)));
        $router->post('/api/v1/textflow', static fn (Request $request, array $params): Response
            => $textFlow->flow($request, $session->principal($request)));
        $router->get('/api/v1/pages/{path}/prior', static fn (Request $request, array $params): Response
            => $writingAids->prior($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/prior', static fn (Request $request, array $params): Response
            => $writingAids->prior($request, $params['path'], $session->principal($request)));
        $router->get('/api/v1/pages/{path}/comments', static fn (Request $request, array $params): Response
            => $comments->list($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/comments', static fn (Request $request, array $params): Response
            => $comments->add($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/comments/{id:[0-9A-Z]+}', static fn (Request $request, array $params): Response
            => $comments->change($request, $params['path'], $params['id'], $session->principal($request)));
        $router->get('/api/v1/pages/{path}/similar', static fn (Request $request, array $params): Response
            => $similar->show($request, $params['path'], $session->principal($request)));
        $router->put('/api/v1/pages/{path}/autosave', static fn (Request $request, array $params): Response
            => $pagesApi->saveDraft($request, $params['path'], $session->principal($request)));
        $router->get('/api/v1/pages/{path}/autosave', static fn (Request $request, array $params): Response
            => $pagesApi->showDraft($request, $params['path'], $session->principal($request)));
        $router->delete('/api/v1/pages/{path}/autosave', static fn (Request $request, array $params): Response
            => $pagesApi->discardDraft($request, $params['path'], $session->principal($request)));
        $router->get('/api/v1/pages/{path}', static fn (Request $request, array $params): Response
            => $pagesApi->show($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages', static fn (Request $request, array $params): Response
            => $pagesApi->create($request, $session->principal($request)));
        $router->put('/api/v1/pages/{path}', static fn (Request $request, array $params): Response
            => $pagesApi->save($request, $params['path'], $session->principal($request)));
        $router->delete('/api/v1/pages/{path}', static fn (Request $request, array $params): Response
            => $pagesApi->delete($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/revert', static fn (Request $request, array $params): Response
            => $pagesApi->revert($request, $params['path'], $session->principal($request)));
        $router->patch('/api/v1/pages/{path}/meta', static fn (Request $request, array $params): Response
            => $pagesApi->meta($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/restore', static fn (Request $request, array $params): Response
            => $pagesApi->restore($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/duplicate', static fn (Request $request, array $params): Response
            => $pagesApi->duplicate($request, $params['path'], $session->principal($request)));
        $router->post('/api/v1/pages/{path}/move', static fn (Request $request, array $params): Response
            => $pagesApi->move($request, $params['path'], $session->principal($request)));
        // D65: archive / unarchive a report that will not be signed here
        $router->post('/api/v1/pages/{path}/archive', static fn (Request $request, array $params): Response
            => $archivePage->api($request, $params['path'], $session->principal($request), true));
        $router->post('/api/v1/pages/{path}/unarchive', static fn (Request $request, array $params): Response
            => $archivePage->api($request, $params['path'], $session->principal($request), false));
        $router->post('/api/v1/pages/{path}/sign', static fn (Request $request, array $params): Response
            => $pagesApi->sign($request, $params['path'], $session->principal($request)));
        // Must be registered before the /{path} catch-all: first match wins.
        $router->get('/admin/users', static fn (Request $request, array $params): Response
            => $adminUsers->index($request, $session->principal($request)));
        $router->post('/admin/users', static fn (Request $request, array $params): Response
            => $adminUsers->create($request, $session->principal($request)));
        $router->post('/admin/users/{username}/deactivate', static fn (Request $request, array $params): Response
            => $adminUsers->deactivate($request, $params['username'], $session->principal($request)));
        $router->post('/admin/users/{username}/profile', static fn (Request $request, array $params): Response
            => $adminUsers->profile($request, $params['username'], $session->principal($request)));
        $router->post('/admin/users/{username}/password', static fn (Request $request, array $params): Response
            => $adminUsers->setPassword($request, $params['username'], $session->principal($request)));
        $router->post('/admin/users/{username}/2fa-reset', static fn (Request $request, array $params): Response
            => $adminUsers->resetTwoFactor($request, $params['username'], $session->principal($request)));
        $router->get('/admin/users/{username}', static fn (Request $request, array $params): Response
            => $adminUsers->show($request, $params['username'], $session->principal($request)));
        $router->post('/admin/users/{username}', static fn (Request $request, array $params): Response
            => $adminUsers->update($request, $params['username'], $session->principal($request)));
        $router->get('/admin/groups', static fn (Request $request, array $params): Response
            => $adminGroups->index($request, $session->principal($request)));
        $router->post('/admin/groups', static fn (Request $request, array $params): Response
            => $adminGroups->create($request, $session->principal($request)));
        $router->post('/admin/groups/{name}/delete', static fn (Request $request, array $params): Response
            => $adminGroups->delete($request, $params['name'], $session->principal($request)));
        $router->get('/admin/groups/{name}', static fn (Request $request, array $params): Response
            => $adminGroups->show($request, $params['name'], $session->principal($request)));
        $router->post('/admin/groups/{name}', static fn (Request $request, array $params): Response
            => $adminGroups->update($request, $params['name'], $session->principal($request)));
        $router->get('/admin/data', static fn (Request $request, array $params): Response
            => $adminData->show($request, $session->principal($request)));
        $router->get('/admin/library', static fn (Request $request, array $params): Response
            => $adminLibrary->show($request, $session->principal($request)));
        $router->get('/admin/index', static fn (Request $request, array $params): Response
            => $adminIndex->show($request, $session->principal($request)));
        $router->post('/admin/index/rebuild', static fn (Request $request, array $params): Response
            => $adminIndex->rebuild($request, $session->principal($request)));
        $router->get('/admin/ai', static fn (Request $request, array $params): Response
            => $adminAi->show($request, $session->principal($request)));
        $router->post('/admin/ai/check', static fn (Request $request, array $params): Response
            => $adminAi->check($request, $session->principal($request)));
        $router->post('/admin/ai/use', static fn (Request $request, array $params): Response
            => $adminAi->save($request, 'use', $session->principal($request)));
        $router->post('/admin/ai/enabled', static fn (Request $request, array $params): Response
            => $adminAi->save($request, 'enabled', $session->principal($request)));
        $router->post('/admin/ai/server', static fn (Request $request, array $params): Response
            => $adminAi->save($request, 'server', $session->principal($request)));
        $router->post('/admin/ai/similar', static fn (Request $request, array $params): Response
            => $adminAi->save($request, 'similar', $session->principal($request)));
        $router->post('/admin/ai/speech', static fn (Request $request, array $params): Response
            => $adminAi->save($request, 'speech', $session->principal($request)));
        $router->post('/admin/ai/prompts', static fn (Request $request, array $params): Response
            => $adminAi->installPrompts($request, $session->principal($request)));
        $router->post('/admin/ai/servers', static fn (Request $request, array $params): Response
            => $adminAi->save($request, 'servers', $session->principal($request)));
        $router->post('/admin/ai/servers/{slot}/models', static fn (Request $request, array $params): Response
            => $adminAi->models($request, $params['slot'], $session->principal($request)));
        $router->post('/admin/ai/servers/{slot}/voices', static fn (Request $request, array $params): Response
            => $adminAi->voices($request, $params['slot'], $session->principal($request)));
        $router->post('/admin/ai/servers/{slot}/test', static fn (Request $request, array $params): Response
            => $adminAi->test($request, $params['slot'], $session->principal($request)));
        $router->get('/admin/settings', static fn (Request $request, array $params): Response
            => $adminSettings->show($request, $session->principal($request)));
        $router->post('/admin/settings/icon', static fn (Request $request, array $params): Response
            => $adminSettings->uploadIcon($request, $session->principal($request)));
        $router->post('/admin/settings/{section}', static fn (Request $request, array $params): Response
            => $adminSettings->save($request, $params['section'], $session->principal($request)));
        $router->get('/admin/reports', static fn (Request $request, array $params): Response
            => $adminReports->show($request, $session->principal($request)));
        $router->get('/admin/sites', static fn (Request $request, array $params): Response
            => $adminReports->redirect($request, $session->principal($request)));
        $router->post('/admin/sites', static fn (Request $request, array $params): Response
            => $adminReports->add($request, $session->principal($request)));
        $router->post('/admin/sites/{code}', static fn (Request $request, array $params): Response
            => $adminReports->save($request, $params['code'], $session->principal($request)));
        $router->post('/admin/sites/{code}/remove', static fn (Request $request, array $params): Response
            => $adminReports->remove($request, $params['code'], $session->principal($request)));
        $router->get('/site-icon/{file}', static fn (Request $request, array $params): Response
            => $adminSettings->icon($request, true));
        $router->get('/favicon.ico', static fn (Request $request, array $params): Response
            => $adminSettings->icon($request, false));
        $router->get('/admin/maintenance', static fn (Request $request, array $params): Response
            => $adminMaintenance->show($request, $session->principal($request)));
        $router->get('/admin/maintenance/runs/{id}.json', static fn (Request $request, array $params): Response
            => $adminMaintenance->json($request, $params['id'], $session->principal($request)));
        $router->get('/admin/maintenance/backups/{file}', static fn (Request $request, array $params): Response
            => $adminMaintenance->download($request, $params['file'], $session->principal($request)));
        $router->post('/admin/maintenance/{task}', static fn (Request $request, array $params): Response
            => $adminMaintenance->run($request, $params['task'], $session->principal($request)));
        $router->get('/admin/integrations', static fn (Request $request, array $params): Response
            => $adminIntegrations->show($request, $session->principal($request)));
        $router->get('/admin/plugins', static fn (Request $request, array $params): Response
            => $adminIntegrations->redirect($request, $session->principal($request)));
        $router->post('/admin/plugins/{id}/toggle', static fn (Request $request, array $params): Response
            => $adminIntegrations->toggle($request, $params['id'], $session->principal($request)));
        $router->post('/admin/plugins/{id}/settings', static fn (Request $request, array $params): Response
            => $adminIntegrations->save($request, $params['id'], $session->principal($request)));
        $router->get('/admin/tags', static fn (Request $request, array $params): Response
            => $adminTags->show($request, $session->principal($request)));
        $router->post('/admin/tags/rename', static fn (Request $request, array $params): Response
            => $adminTags->rename($request, $session->principal($request)));
        $router->post('/admin/tags/merge', static fn (Request $request, array $params): Response
            => $adminTags->merge($request, $session->principal($request)));
        $router->post('/admin/tags/review/{id}', static fn (Request $request, array $params): Response
            => $adminTags->review($request, $params['id'], $session->principal($request)));
        $router->post('/admin/tags/dictionary', static fn (Request $request, array $params): Response
            => $adminTags->saveEntry($request, $session->principal($request)));
        $router->get('/admin/trash', static fn (Request $request, array $params): Response
            => $adminTrash->show($request, $session->principal($request)));
        $router->post('/admin/trash/{pid}/restore', static fn (Request $request, array $params): Response
            => $adminTrash->restore($request, $params['pid'], $session->principal($request)));
        $router->get('/profile', static fn (Request $request, array $params): Response
            => $profile->show($request, $session->principal($request)));
        $router->post('/profile/password', static fn (Request $request, array $params): Response
            => $profile->changePassword($request, $session->principal($request)));
        $router->get('/profile/2fa', static fn (Request $request, array $params): Response
            => $twoFactorProfile->show($request, $session->principal($request)));
        $router->post('/profile/2fa/setup', static fn (Request $request, array $params): Response
            => $twoFactorProfile->setup($request, $session->principal($request)));
        $router->post('/profile/2fa/confirm', static fn (Request $request, array $params): Response
            => $twoFactorProfile->confirm($request, $session->principal($request)));
        $router->post('/profile/2fa/recovery', static fn (Request $request, array $params): Response
            => $twoFactorProfile->recovery($request, $session->principal($request)));
        $router->post('/profile/2fa/disable', static fn (Request $request, array $params): Response
            => $twoFactorProfile->disable($request, $session->principal($request)));
        $router->post('/profile/2fa/devices/{id}/revoke', static fn (Request $request, array $params): Response
            => $twoFactorProfile->revokeDevice($request, $params['id'], $session->principal($request)));
        $router->post('/profile/sessions/end', static fn (Request $request, array $params): Response
            => $twoFactorProfile->endSessions($request, $session->principal($request)));
        $router->post('/profile/pins', static fn (Request $request, array $params): Response
            => $profile->togglePin($request, $session->principal($request)));
        $router->post('/profile/views', static fn (Request $request, array $params): Response
            => $profile->saveView($request, $session->principal($request)));
        $router->post('/profile/signature', static fn (Request $request, array $params): Response
            => $profile->saveSignature($request, $session->principal($request)));
        $router->post('/profile/tokens', static fn (Request $request, array $params): Response
            => $profile->createToken($request, $session->principal($request)));
        $router->post('/profile/tokens/{id}/revoke', static fn (Request $request, array $params): Response
            => $profile->revokeToken($request, $params['id'], $session->principal($request)));
        $router->post('/admin/users/{username}/reactivate', static fn (Request $request, array $params): Response
            => $adminUsers->reactivate($request, $params['username'], $session->principal($request)));
        // Must be registered before the /{path} catch-all: first match wins.
        $router->get('/new', static fn (Request $request, array $params): Response
            => $newPage->form($request, $session->principal($request)));
        $router->post('/new', static fn (Request $request, array $params): Response
            => $newPage->create($request, $session->principal($request)));
        $router->post('/join', static fn (Request $request, array $params): Response
            => $join->post($request, $session->principal($request)));
        // Plugin routes, each under its own /x/{plugin-id}: before the /{path} catch-alls
        foreach ($hooks->routes() as $route) {
            $handler = $route['handler'];
            $method = strtolower($route['method']);
            $router->{$method}($route['pattern'], static fn (Request $request, array $params): Response
                => $handler($request, $params, $session->principal($request)));
        }
        // Must be registered before the /{path} catch-all: first match
        // wins, and /{path}'s [^/]+ segment would otherwise swallow the
        // trailing ":" itself (verified: the router backtracks the greedy
        // segment by exactly one character to satisfy a literal suffix).
        $router->get('/{ns}:', static fn (Request $request, array $params): Response
            => $namespace->index($request, $params['ns'], $session->principal($request)));
        $router->post('/{ns}:', static fn (Request $request, array $params): Response
            => $namespace->bulk($request, $params['ns'], $session->principal($request)));
        // Root namespace index: {ns} in the route above requires 1+ chars
        // ([^/]+), so "/:" (ns === '') needs its own literal route; must
        // stay registered before the /{path} catch-all, which would
        // otherwise treat ":" as a one-segment page path.
        $router->get('/:', static fn (Request $request, array $params): Response
            => $namespace->index($request, '', $session->principal($request)));
        $router->post('/:', static fn (Request $request, array $params): Response
            => $namespace->bulk($request, '', $session->principal($request)));
        $router->get('/feed.atom', static fn (Request $request, array $params): Response => $feeds->all($request));
        $router->get('/feed/{ns}.atom', static fn (Request $request, array $params): Response => $feeds->one($request, $params['ns']));
        $router->post('/export/bundle.zip', static fn (Request $request, array $params): Response
            => $export->bundle($request, $session->principal($request)));
        $router->get('/export/{path}.pdf', static fn (Request $request, array $params): Response
            => $export->pdf($request, $params['path'], $session->principal($request)));
        $router->get('/export/{path}.odt', static fn (Request $request, array $params): Response
            => $export->odt($request, $params['path'], $session->principal($request)));
        $router->get('/export/{path}.docx', static fn (Request $request, array $params): Response
            => $export->docx($request, $params['path'], $session->principal($request)));
        $router->get('/export/{path}.md', static fn (Request $request, array $params): Response
            => $export->md($request, $params['path'], $session->principal($request)));
        $router->get('/export/{path}.html', static fn (Request $request, array $params): Response
            => $export->html($request, $params['path'], $session->principal($request)));
        $router->get('/{path}/print', static fn (Request $request, array $params): Response
            => $export->print($request, $params['path'], $session->principal($request)));
        $router->get('/r/{pid}/{rev}', static fn (Request $request, array $params): Response
            => $pages->permalink($request, $params['pid'], $params['rev'], $session->principal($request)));
        $router->get('/{path}/revisions', static fn (Request $request, array $params): Response
            => $revisions->revisions($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/revisions/revert', static fn (Request $request, array $params): Response
            => $revisions->revert($request, $params['path'], $session->principal($request)));
        // Report vs prior (phase 17a): medical; two revisions of one page are /{path}/revisions
        $router->get('/{path}/compare', static fn (Request $request, array $params): Response
            => $compare->compare($request, $params['path'], $session->principal($request)));
        $router->get('/{path}/new', static fn (Request $request, array $params): Response
            => $newPage->form($request, $session->principal($request), $params['path']));
        $router->get('/{path}/edit', static fn (Request $request, array $params): Response
            => $editor->edit($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/edit', static fn (Request $request, array $params): Response
            => $editor->save($request, $params['path'], $session->principal($request)));
        $router->get('/{path}/visibility', static fn (Request $request, array $params): Response
            => $visibility->form($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/visibility', static fn (Request $request, array $params): Response
            => $visibility->change($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/archive', static fn (Request $request, array $params): Response
            => $archivePage->form($request, $params['path'], $session->principal($request), true));
        $router->post('/{path}/unarchive', static fn (Request $request, array $params): Response
            => $archivePage->form($request, $params['path'], $session->principal($request), false));
        $router->get('/{path}/sign', static fn (Request $request, array $params): Response
            => $signPage->form($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/sign', static fn (Request $request, array $params): Response
            => $signPage->sign($request, $params['path'], $session->principal($request)));
        $router->get('/{path}/move', static fn (Request $request, array $params): Response
            => $pages->moveForm($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/move', static fn (Request $request, array $params): Response
            => $pages->move($request, $params['path'], $session->principal($request)));
        $router->get('/{path}/rename', static fn (Request $request, array $params): Response
            => $pages->moveForm($request, $params['path'], $session->principal($request), rename: true));
        $router->post('/{path}/rename', static fn (Request $request, array $params): Response
            => $pages->move($request, $params['path'], $session->principal($request), rename: true));
        $router->get('/{path}/delete', static fn (Request $request, array $params): Response
            => $pages->confirmDelete($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/delete', static fn (Request $request, array $params): Response
            => $pages->delete($request, $params['path'], $session->principal($request)));
        $router->get('/{path}/timeline', static fn (Request $request, array $params): Response
            => $timeline->timeline($request, $params['path'], $session->principal($request)));
        $router->post('/{path}/patient-merge', static fn (Request $request, array $params): Response
            => $patientMerge->confirm($request, $params['path'], $session->principal($request)));
        $router->get('/{path}', static fn (Request $request, array $params): Response
            => $pages->view($request, $params['path'], $session->principal($request)));

        return new self($router, new ErrorMapper($index, $session), Feeds::clean((array) ($config['feeds']['namespaces'] ?? [])), static fn (): bool => $ask->available(), ClientAddress::clean((array) ($config['site']['trusted_proxies'] ?? [])), self::mfaGate($session, $twoFactor, (string) $config['auth']['require_2fa']), (string) ($config['site']['base_url'] ?? ''), $session->cookieName());
    }

    public function handle(Request $request): Response
    {
        $request = $request->withFeedNamespaces($this->feedNamespaces)->withAskable($this->askable);
        if ($this->trustedProxies !== []) {
            $request = $request->withRemoteAddr(ClientAddress::resolve($request->remoteAddr, $request->forwardedFor, $this->trustedProxies));
        }
        return SecurityHeaders::apply($this->respond($request), $request);
    }

    private function respond(Request $request): Response
    {
        // A state-changing request from another site is refused before anything runs (CSRF)
        if (!SameOrigin::allows($request, $this->baseUrl, $this->sessionCookie)) {
            return str_starts_with($request->path, '/api/')
                ? ApiResponse::error(403, 'cross_site', t('http.cross_site'))
                : Response::html(htmlspecialchars(t('http.cross_site'), ENT_QUOTES), 403);
        }
        try {
            $gated = $this->mfaGate !== null ? ($this->mfaGate)($request) : null;

            return $gated ?? $this->router->dispatch($request);
        } catch (Throwable $e) {
            return $this->errors->render($e, $request);
        }
    }
}
