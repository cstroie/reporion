<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Index;

use Closure;
use PDO;
use Reporion\Auth\User;
use Reporion\Search\Query;
use Reporion\Storage\Databases;
use Reporion\Support\BodyFormat;
use Reporion\Support\Exams;
use Reporion\Support\MetaText;
use Reporion\Support\InternalLink;
use Reporion\Support\LibrarySource;
use Reporion\Support\PageTitle;
use Reporion\Support\PatientKey;
use Reporion\Support\RecallTerms;
use Reporion\Support\ReportPath;
use Reporion\Support\Slug;
use Reporion\Support\SourcePassages;
use Reporion\Support\TagList;
use Throwable;

/**
 * The derived, disposable cache (CLAUDE.md invariant 1). Every write here
 * happens inside one transaction per page (docs/architecture-storage-index.md
 * §5: "Index in one SQLite transaction"), and rebuild() from a stream of
 * PageSnapshot must reproduce exactly what incremental index() calls would
 * have produced, that equivalence is the safety net for the whole
 * cache-is-disposable claim (build order step 2).
 *
 * migrations/index/*.sql is the only place the schema is defined (the
 * vectors' migrations/vectors/*.sql); this class only ever reads/writes
 * through it, never redeclares a column shape itself. Its connection is
 * Storage\Databases': the permanent reporion.sqlite as `main`, this index
 * and vectors.sqlite attached (D54).
 */
final class Sqlite implements IndexInterface
{
    public const SNIPPET_OPEN = "\x02";
    private const SNIPPET_CLOSE = "\x03";

    private readonly PDO $pdo;

    /** @var (Closure(string): bool)|null see onMiss() */
    private ?Closure $onMiss = null;
    private bool $adopting = false;

    /** @var (Closure(): list<list<string>>)|null D28's groups (Service\TagDictionary::searchGroups()), read on the first search */
    private readonly ?Closure $synonymGroups;

    /** @var array<string, list<string>>|null folded term → its group, built on the first search */
    private ?array $synonyms = null;

    /**
     * @param string $migrationsDir the migrations root (its state/, index/ and vectors/)
     * @param (Closure(): list<list<string>>)|null $synonymGroups D28's query-time synonym groups
     * @param ?string $statePath data/reporion.sqlite; null: beside $databasePath (D54)
     * @param ?string $vectorsPath data/vectors.sqlite; null: beside $databasePath
     */
    public function __construct(string $databasePath, string $migrationsDir, ?Closure $synonymGroups = null, ?string $statePath = null, ?string $vectorsPath = null, private readonly string $libraryNamespace = 'library')
    {
        $this->synonymGroups = $synonymGroups;
        $this->pdo = Databases::beside($databasePath, $migrationsDir, $statePath, $vectorsPath)->connect();
    }

    /** The imaging guide's tables (D62), on this connection */
    public function guide(): GuideTable
    {
        return new GuideTable($this->pdo);
    }

    public function index(PageSnapshot $snapshot): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->write($snapshot);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function remove(string $pid): void
    {
        $this->pdo->beginTransaction();
        try {
            $rowid = $this->rowidFor($pid);
            if ($rowid !== null) {
                $this->pdo->prepare('DELETE FROM fts WHERE rowid = ?')->execute([$rowid]);
            }
            $this->pdo->prepare('DELETE FROM passage_fts WHERE pid = ?')->execute([$pid]);
            $this->pdo->prepare('DELETE FROM pages WHERE pid = ?')->execute([$pid]);
            // Links to it are broken now; they resolve again if it comes back
            $this->pdo->prepare('UPDATE links SET dst_pid = NULL WHERE dst_pid = ?')->execute([$pid]);
            $this->pdo->prepare('DELETE FROM page_vectors WHERE pid = ?')->execute([$pid]);
            $this->pdo->prepare('DELETE FROM passage_vectors WHERE pid = ?')->execute([$pid]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Ground truth (Table 1, docs/architecture-storage-index.md §6):
     * everything derived from disk is truncated and rebuilt from $snapshots.
     * Tables not derived per-page (the import review queue) are untouched.
     *
     * @param iterable<PageSnapshot> $snapshots
     */
    public function rebuild(iterable $snapshots): void
    {
        // One transaction for the whole rebuild, not one per page: the
        // recovery story is literally "rm index.sqlite && index:rebuild",
        // so a crash partway through must never leave a half-empty index
        // there is no journal to self-heal this the way index() has.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM pages');
            $this->pdo->exec('DELETE FROM fts');
            $this->pdo->exec('DELETE FROM passage_fts');
            foreach ($snapshots as $snapshot) {
                $this->write($snapshot);
            }
            // A link to a page written later in the loop: what index()
            // resolves when that page is written
            $this->pdo->exec('UPDATE links SET dst_pid = (SELECT pid FROM pages WHERE pages.path = links.dst_path) WHERE dst_pid IS NULL');
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * A cheap stat-only drift pass (Table 1: "index:verify", nightly cron).
     * $diskFacts is whatever the caller already had to stat every page for
     * (no filesystem access happens here. Index stays independent of how
     * pages are enumerated on disk). A fact may carry `signedAt` (phase
     * 24a): a page signed on disk whose row has none: indexed before
     * migrations/index/004_signed.sql: is drift too, cleared by a rebuild.
     *
     * @param iterable<array{pid: string, bytes: int, mtime: int, bodySha: string, signedAt?: ?string}> $diskFacts
     *
     * @return array{orphans: list<string>, missing: list<string>, drifted: list<string>}
     */
    /**
     * Page counts per status × visibility. Admin → Data. Every
     * page, deliberately unfiltered: only an owner reaches that screen, and
     * an owner can read everything anyway.
     *
     * @return list<array{status: string, visibility: string, n: int}>
     */
    public function countsByStatusAndVisibility(): array
    {
        $rows = $this->pdo->query('SELECT status, visibility, COUNT(*) AS n FROM pages GROUP BY status, visibility')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): array => ['status' => (string) $row['status'], 'visibility' => (string) $row['visibility'], 'n' => (int) $row['n']], $rows);
    }

    public function verify(iterable $diskFacts): array
    {
        $onDisk = [];
        foreach ($diskFacts as $fact) {
            $onDisk[$fact['pid']] = $fact;
        }

        $indexed = [];
        foreach ($this->pdo->query('SELECT pid, path, bytes, mtime, body_sha, signed_at FROM pages') as $row) {
            $indexed[(string) $row['pid']] = $row;
        }

        $orphans = array_values(array_diff(array_keys($indexed), array_keys($onDisk)));
        $missing = array_values(array_diff(array_keys($onDisk), array_keys($indexed)));

        $drifted = [];
        foreach ($onDisk as $pid => $fact) {
            if (!isset($indexed[$pid])) {
                continue;
            }
            $row = $indexed[$pid];
            if ((\array_key_exists('path', $fact) && (string) $row['path'] !== $fact['path'])
                || (int) $row['bytes'] !== $fact['bytes']
                || (int) $row['mtime'] !== $fact['mtime']
                || (string) $row['body_sha'] !== $fact['bodySha']
                || (\array_key_exists('signedAt', $fact) && $row['signed_at'] !== $fact['signedAt'])
            ) {
                $drifted[] = $pid;
            }
        }

        return ['orphans' => $orphans, 'missing' => $missing, 'drifted' => $drifted];
    }

    /**
     * Direct lookup of one known path: the "API"/page-view access pattern
     * (Table 2). Returns null both when the page truly does not exist and
     * when $principal is not entitled to it: CLAUDE.md invariant 9 (404,
     * never 403) requires that distinction to be invisible from here.
     *
     * @return array<string, mixed>|null
     */
    public function findByPath(string $path, ?User $principal): ?array
    {
        [$clauseSql, $clauseParams] = Query::pageAccessClause($principal);
        $stmt = $this->pdo->prepare('SELECT * FROM pages WHERE path = :path' . $clauseSql);
        $stmt->execute(['path' => $path] + $clauseParams);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false && $principal !== null && $this->onMiss !== null && !$this->adopting) {
            // On disk but not indexed (or indexed at another path): the handler
            // puts it right, and the same query then decides who may see it
            $this->adopting = true;
            try {
                $adopted = (bool) ($this->onMiss)($path);
            } catch (Throwable $e) {
                // A lookup must not turn into an error page, but the cause of a "not found" is logged (no message: it may hold a path)
                error_log(\sprintf('reporion: adopting an unindexed page file failed: %s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $adopted = false;
            } finally {
                $this->adopting = false;
            }
            if ($adopted) {
                $stmt->execute(['path' => $path] + $clauseParams);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        return $row !== false ? $row : null;
    }

    /**
     * What findByPath() does for a signed-in caller when the path is not in
     * the index: `fn (string $path): bool`, true when it indexed a page there
     * (Storage\FileTree::adopt()). Anonymous lookups never trigger it.
     */
    public function onMiss(Closure $handler): void
    {
        $this->onMiss = $handler;
    }

    public function findByPaths(array $paths, ?User $principal): array
    {
        $paths = array_values(array_unique($paths));
        if ($paths === []) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::pageAccessClause($principal);
        $params = [];
        foreach ($paths as $i => $path) {
            $params['path' . $i] = $path;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM pages WHERE path IN (:' . implode(', :', array_keys($params)) . ')' . $clauseSql);
        $stmt->execute($params + $clauseParams);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['path']] = $row;
        }

        return $rows;
    }

    public function findByPid(string $pid, ?User $principal): ?array
    {
        [$clauseSql, $clauseParams] = Query::pageAccessClause($principal);
        $stmt = $this->pdo->prepare('SELECT * FROM pages WHERE pid = :pid' . $clauseSql);
        $stmt->execute(['pid' => $pid] + $clauseParams);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /**
     * One namespace's direct children: the "tree" access pattern. A
     * listing, so it follows visibilityClause(): a caller with no grant
     * covering $ns never sees a private *or* an unlisted page here, even
     * though the latter remains directly reachable via findByPath().
     *
     * Explicit column list, deliberately excluding meta_json: it carries the
     * full frontmatter, including the patient block, and a listing row is
     * exactly the kind of value that ends up handed straight to a template
     * (CLAUDE.md invariant 8: the patient identity never leaves the box).
     * findByPath() is the single-page read and legitimately needs everything.
     *
     * `$year` ("YYYY"), when given, narrows to pages whose `study_date`
     * falls in that year: a plain `substr()` prefix match, since
     * `study_date` is always stored "YYYY-MM-DD..." (docs/FORMATS.md).
     *
     * @return list<array<string, mixed>>
     */
    public function listNamespace(string $ns, ?User $principal, ?string $year = null): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal);
        $yearSql = $year !== null ? ' AND substr(study_date, 1, 4) = :year' : '';
        $stmt = $this->pdo->prepare(
            'SELECT pid, path, ns, title, rev, status, visibility, site, study_date, summary, updated, updated_by,
                    (SELECT GROUP_CONCAT(region, \', \') FROM page_regions WHERE pid = pages.pid) AS region,
                    COALESCE(json_extract(meta_json, \'$.study_uid\'), (SELECT json_extract(e.value, \'$.study_uid\') FROM json_each(meta_json, \'$.exams\') e WHERE json_extract(e.value, \'$.study_uid\') IS NOT NULL LIMIT 1)) AS study_uid
             FROM pages WHERE ns = :ns' . $yearSql . $clauseSql . ' ORDER BY path'
        );
        $stmt->execute(($year !== null ? ['ns' => $ns, 'year' => $year] : ['ns' => $ns]) + $clauseParams);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listNamespaceMeta(string $ns, ?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal);
        $stmt = $this->pdo->prepare('SELECT pid, path, title, meta_json FROM pages WHERE ns = :ns' . $clauseSql . ' ORDER BY path');
        $stmt->execute(['ns' => $ns] + $clauseParams);

        return array_map(static function (array $row): array {
            $meta = json_decode((string) $row['meta_json'], true);

            return ['pid' => (string) $row['pid'], 'path' => (string) $row['path'], 'title' => (string) $row['title'], 'meta' => \is_array($meta) ? $meta : []];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The distinct years present in $ns's direct children's `study_date`,
     * each with a page count, most recent first: the namespace index's
     * year-filter cards (`GET /{ns}:`), sibling to listNamespace()'s
     * `$year` param. Pages with no `study_date` are excluded from every
     * year's count (they only ever show up under "All").
     *
     * Same "visibility predicate inside the aggregate" shape as
     * listSubnamespaces(): applied before `GROUP BY`, or a non-zero count
     * for a year would leak the existence of pages this caller cannot
     * otherwise see at all.
     *
     * @return list<array{year: string, count: int}>
     */
    public function listNamespaceYears(string $ns, ?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal);
        $stmt = $this->pdo->prepare(
            "SELECT substr(study_date, 1, 4) AS year, COUNT(*) AS cnt
             FROM pages WHERE ns = :ns AND study_date IS NOT NULL" . $clauseSql . '
             GROUP BY year ORDER BY year DESC'
        );
        $stmt->execute(['ns' => $ns] + $clauseParams);

        return array_map(
            static fn (array $row): array => ['year' => (string) $row['year'], 'count' => (int) $row['cnt']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * Same rows as listNamespace(), ordered most-recently-updated first
     * the page view's left panel ("what's active in this namespace right
     * now", templates/partials/worklist.php), as opposed to listNamespace()'s
     * alphabetical "browse everything here" framing (`GET /{ns}:`). Each row
     * carries its modalities (comma-joined); the panel's chips and search box
     * filter these rows in the browser. $byStudyDate orders by the exam's day
     * (`study_date`, else the edit time) instead of the edit time.
     *
     * @return list<array<string, mixed>>
     */
    public function listWorklist(string $ns, ?User $principal, int $limit = 20, bool $byStudyDate = false): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal);
        $stmt = $this->pdo->prepare(
            'SELECT pid, path, ns, title, rev, status, visibility, site, study_date, summary, updated, updated_by,
                    (SELECT GROUP_CONCAT(modality, \', \') FROM page_modalities WHERE pid = pages.pid) AS modality
             FROM pages WHERE ns = :ns' . $clauseSql . ' ORDER BY ' . ($byStudyDate ? "COALESCE(NULLIF(study_date, ''), updated)" : 'updated') . ' DESC LIMIT :limit'
        );
        foreach (['ns' => $ns] + $clauseParams as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listRecent(?User $principal, array $filters = [], int $limit = 50, int $offset = 0): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        // by_hand: what people did, since, updated_by and the order follow
        // the newest hand edit (edited, edited_by), and pages nobody has
        // edited by hand are left out (TODO 13)
        $byHand = ($filters['by_hand'] ?? '') === '1';
        $when = $byHand ? 'p.edited' : 'p.updated';
        $who = $byHand ? 'p.edited_by' : 'p.updated_by';
        $where = $byHand ? ' AND p.edited IS NOT NULL' : '';
        $params = [];
        if (isset($filters['modality']) && $filters['modality'] !== '') {
            $where .= ' AND EXISTS (SELECT 1 FROM page_modalities m WHERE m.pid = p.pid AND m.modality = :modality)';
            $params['modality'] = $filters['modality'];
        }
        if (isset($filters['since']) && $filters['since'] !== '') {
            $where .= ' AND ' . $when . ' >= :since';
            $params['since'] = $filters['since'];
        }
        if (isset($filters['updated_by']) && $filters['updated_by'] !== '') {
            $where .= ' AND ' . $who . ' = :updated_by';
            $params['updated_by'] = $filters['updated_by'];
        }
        if (isset($filters['not_by']) && $filters['not_by'] !== '') {
            $where .= ' AND ' . $who . ' != :not_by';
            $params['not_by'] = $filters['not_by'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $where .= ' AND p.status = :status';
            $params['status'] = $filters['status'];
        }
        if (isset($filters['region']) && $filters['region'] !== '') {
            $where .= ' AND EXISTS (SELECT 1 FROM page_regions r WHERE r.pid = p.pid AND r.region = :region)';
            $params['region'] = $filters['region'];
        }
        if (isset($filters['site']) && $filters['site'] !== '') {
            $where .= ' AND p.site = :site';
            $params['site'] = $filters['site'];
        }
        if (isset($filters['ns']) && $filters['ns'] !== '') {
            // The namespace itself or anything under it; LIKE wildcards escaped
            $where .= " AND (p.ns = :ns OR p.ns LIKE :ns_prefix ESCAPE '\\')";
            $params['ns'] = $filters['ns'];
            $params['ns_prefix'] = addcslashes($filters['ns'], '%_\\') . ':%';
        }
        if (isset($filters['study_from']) && $filters['study_from'] !== '') {
            $where .= ' AND p.study_date >= :study_from';
            $params['study_from'] = $filters['study_from'];
        }
        if (isset($filters['study_to']) && $filters['study_to'] !== '') {
            // Inclusive of the whole day
            $where .= ' AND p.study_date < :study_to';
            $params['study_to'] = $filters['study_to'] . "\u{10FFFF}";
        }

        $stmt = $this->pdo->prepare(
            'SELECT p.pid, p.path, p.ns, p.title, p.rev, p.status, p.visibility, p.site, p.study_date, p.summary, ' . $when . ' AS updated, ' . $who . ' AS updated_by,
                    (SELECT GROUP_CONCAT(region, \', \') FROM page_regions WHERE pid = p.pid) AS region,
                    (SELECT GROUP_CONCAT(modality, \', \') FROM page_modalities WHERE pid = p.pid) AS modality
             FROM pages p WHERE 1 = 1' . $where . $clauseSql . ' ORDER BY ' . $when . ' DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params + $clauseParams as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The immediate sub-namespaces of $ns, each with a page count: the
     * "namespace index" access pattern (`GET /{ns}:`). A page directly in
     * $ns itself is not a sub-namespace and is excluded automatically: the
     * `LIKE` prefix requires a `:` right after $ns, which a page whose own
     * `ns` equals $ns exactly does not have. $ns === '' is the root
     * namespace (`GET /:`): its immediate children are every top-level
     * namespace in the tree, handled as its own branch below since there
     * is no leading ':' to skip and no exact-`ns`-match page to exclude
     * automatically (a page with ns === '' is excluded explicitly instead).
     *
     * The visibility clause is applied *inside* the aggregate, before
     * `GROUP BY`, not after counting, or a non-zero count for a
     * sub-namespace would leak the existence of pages a caller cannot
     * otherwise see at all (the exact "dangerous failure mode"
     * docs/architecture-storage-index.md calls out for search).
     *
     * @return list<array{name: string, count: int}>
     */
    public function listSubnamespaces(string $ns, ?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'visibility', 'ns');

        if ($ns === '') {
            // Root: every non-empty ns is already the full "prefix" to
            // split on: there is no leading ':' to skip, and a page
            // whose own ns is '' (already top-level) is not a
            // sub-namespace of anything, so it's excluded explicitly
            // rather than by a "ns LIKE ':%'" match that would never hit.
            $prefixLen = 1;
            $whereSql = "ns != ''";
            $whereParams = [];
        } else {
            // mb_strlen, not strlen: SQLite's SUBSTR/INSTR count UTF-8
            // characters, not bytes, and namespace segments are not
            // restricted to ASCII (assertValidPath() rejects "/" and empty
            // segments, nothing else. Support\Slug's ASCII fold is not
            // applied to a path typed into /new). A byte offset here would
            // slice a multibyte segment like "rapoarte:măgurele" mid-character.
            $prefixLen = mb_strlen($ns) + 2; // +1 for the ':', +1 for SQLite's 1-indexed SUBSTR
            $whereSql = "ns LIKE :prefixLike ESCAPE '\\'";
            $whereParams = ['prefixLike' => Query::likeEscape($ns) . ':%'];
        }

        $stmt = $this->pdo->prepare(
            "SELECT
                CASE
                    WHEN INSTR(SUBSTR(ns, :prefixLen), ':') > 0
                    THEN SUBSTR(SUBSTR(ns, :prefixLen), 1, INSTR(SUBSTR(ns, :prefixLen), ':') - 1)
                    ELSE SUBSTR(ns, :prefixLen)
                END AS subns,
                COUNT(*) AS cnt
             FROM pages
             WHERE {$whereSql}" . $clauseSql . '
             GROUP BY subns
             ORDER BY subns'
        );
        $stmt->execute(['prefixLen' => $prefixLen] + $whereParams + $clauseParams);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): array => ['name' => (string) $row['subns'], 'count' => (int) $row['cnt']],
            $rows
        );
    }

    /**
     * Every page, listing rules applied: the "sitemap" access pattern.
     *
     * @return list<array<string, mixed>>
     */
    public function listFeed(array $namespaces, int $limit = 50): array
    {
        if ($namespaces === []) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause(null, 'p.visibility', 'p.ns');
        $nsSql = [];
        $params = [];
        foreach (array_values($namespaces) as $i => $ns) {
            $nsSql[] = "(p.ns = :ns{$i} OR p.ns LIKE :nsp{$i} ESCAPE '\\')";
            $params['ns' . $i] = $ns;
            $params['nsp' . $i] = addcslashes($ns, '%_\\') . ':%';
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.pid, p.path, p.title, p.summary, p.updated, p.updated_by
             FROM pages p
             WHERE (' . implode(' OR ', $nsSql) . ')
               AND p.patient_key IS NULL AND p.patient_key_weak IS NULL' . $clauseSql . '
             ORDER BY p.updated DESC LIMIT :limit'
        );
        foreach ($params + $clauseParams as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listSitemap(?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal);
        $stmt = $this->pdo->prepare('SELECT path, updated FROM pages WHERE 1 = 1' . $clauseSql . ' ORDER BY path');
        $stmt->execute($clauseParams);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Full-text search: the "search" access pattern. Same listing rules:
     * a caller with no covering grant never sees a private or unlisted
     * page's title or snippet in their results (the "dangerous failure
     * mode" the architecture doc calls out by name).
     *
     * @return list<array<string, mixed>>
     */
    /** The facets search() filters by and searchFacets() counts (phase 19): name => how it is stored */
    public const FACETS = [
        'modality' => ['table' => 'page_modalities', 'col' => 'modality'],
        'region' => ['table' => 'page_regions', 'col' => 'region'],
        'site' => ['col' => 'site'],
        'device' => ['col' => 'device'],
        'status' => ['col' => 'status'],
        'tag' => ['table' => 'page_tags', 'col' => 'tag'],
    ];

    public function search(string $term, ?User $principal, string $sort = 'relevance', string $ns = '', array $filters = [], int $limit = 0, int $offset = 0): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        [$nsSql, $nsParams] = self::nsPrefixClause($ns);
        [$filterSql, $filterParams] = self::facetFilterClause($filters);

        // An accession typed whole finds its report first: any exam's number
        // of a multi-exam report too (phase 12); FTS never indexes accessions
        $byAccession = $this->pdo->prepare(
            "SELECT p.pid, p.path, p.title, p.visibility, p.status, p.site, p.study_date, p.device, p.updated,
                    (SELECT GROUP_CONCAT(modality, ', ') FROM page_modalities WHERE pid = p.pid) AS modality,
                    '' AS snippet, NULL AS score
             FROM pages p
             WHERE " . self::ACCESSION_MATCH . $clauseSql . $nsSql . $filterSql . '
             ORDER BY p.path'
        );
        $byAccession->execute(['acc' => $term] + $clauseParams + $nsParams + $filterParams);
        $exact = $byAccession->fetchAll(PDO::FETCH_ASSOC);
        // Phase 19b: a page of results: the exact matches lead page 1, the
        // full-text ones follow without them, so no row repeats or is skipped
        $exactPage = $limit > 0 ? \array_slice($exact, $offset, $limit) : \array_slice($exact, $offset);
        $ftsOffset = max(0, $offset - \count($exact));
        $ftsLimit = $limit > 0 ? $limit - \count($exactPage) : 0;
        if ($limit > 0 && $ftsLimit <= 0) {
            return $exactPage;
        }
        [$notSql, $notParams] = self::notInClause(array_column($exact, 'pid'));

        // Sentinel markers, not literal HTML tags: snippet() extracts raw
        // body text (unescaped markdown source, not rendered HTML), so a
        // report whose text happens to contain "<" or "&" would otherwise
        // reach the template unescaped around genuinely trusted <mark>
        // tags: an XSS hole. The template escapes the whole snippet, then
        // substitutes these markers for <mark>/</mark>.
        // A tie-break on pid keeps the order stable, so pages never overlap
        $orderBy = $sort === 'recent' ? 'p.updated DESC, p.pid' : 'rank, p.pid';
        $stmt = $this->pdo->prepare(
            "SELECT p.pid, p.path, p.title, p.visibility, p.status, p.site, p.study_date, p.device, p.updated,
                    (SELECT GROUP_CONCAT(modality, ', ') FROM page_modalities WHERE pid = p.pid) AS modality,
                    snippet(fts, 2, '" . self::SNIPPET_OPEN . "', '" . self::SNIPPET_CLOSE . "', '…', 24) AS snippet,
                    rank AS score
             FROM fts
             JOIN pages p ON p.rowid = fts.rowid
             WHERE fts MATCH :term" . $clauseSql . $nsSql . $filterSql . $notSql . '
             ORDER BY ' . $orderBy
            . ($limit > 0 ? ' LIMIT ' . $ftsLimit . ' OFFSET ' . $ftsOffset : ($ftsOffset > 0 ? ' LIMIT -1 OFFSET ' . $ftsOffset : ''))
        );
        // Quoted as one FTS5 phrase rather than passed raw: an unescaped
        // term is parsed as FTS5 query syntax (AND/OR/NOT, column filters,
        // unbalanced quotes) and a caller-supplied string is exactly where
        // that becomes an uncaught PDOException, not a search result.
        // Structured query syntax (mode=fts|vector|hybrid, filters) is
        // later work (docs/architecture-api.md "Search").
        $stmt->execute(['term' => $this->ftsExpanded($term)] + $clauseParams + $nsParams + $filterParams + $notParams);

        return [...$exactPage, ...$stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** Phase 19b: how many results search() has in all, for the same arguments */
    public function searchCount(string $term, ?User $principal, string $ns = '', array $filters = []): int
    {
        [$sql, $params] = $this->matchedSet($term, $principal, $ns, $filters);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM (' . $sql . ')');
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Phase 19a: per facet, how many of search()'s results have each value
     * counted inside the same visibility-filtered set (invariant 6: a
     * count is a listing too), a page once per value (D29). Each facet is
     * counted with the other facets' filters applied but not its own, so
     * the sidebar can switch a facet to another value.
     *
     * @param array<string, string> $filters
     *
     * @return array<string, list<array{value: string, n: int}>> facet => values, most first
     */
    public function searchFacets(string $term, ?User $principal, string $ns = '', array $filters = [], int $perFacet = 12): array
    {
        $facets = [];
        foreach (self::FACETS as $name => $facet) {
            [$sql, $params] = $this->matchedSet($term, $principal, $ns, array_diff_key($filters, [$name => true]));
            $query = isset($facet['table'])
                ? 'SELECT c.' . $facet['col'] . ' AS value, COUNT(*) AS n FROM ' . $facet['table'] . ' c WHERE c.pid IN (' . $sql . ')'
                : 'SELECT p.' . $facet['col'] . ' AS value, COUNT(*) AS n FROM pages p WHERE p.pid IN (' . $sql . ') AND p.' . $facet['col'] . " IS NOT NULL AND p." . $facet['col'] . " != ''";
            $stmt = $this->pdo->prepare($query . ' GROUP BY value ORDER BY n DESC, value LIMIT ' . max(1, $perFacet));
            $stmt->execute($params);
            $facets[$name] = array_map(static fn (array $row): array => ['value' => (string) $row['value'], 'n' => (int) $row['n']], $stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        return $facets;
    }

    /** A page whose accession, or any exam's: is the term, typed whole */
    private const ACCESSION_MATCH = '(p.accession = :acc COLLATE NOCASE OR EXISTS (SELECT 1 FROM page_exams e WHERE e.pid = p.pid AND e.accession = :acc COLLATE NOCASE))';

    /**
     * The pids search() finds for these arguments, as a subquery: the
     * full-text matches and the exact accession, each inside the caller's
     * visibility, the namespace and the facet filters
     *
     * @param array<string, string> $filters
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function matchedSet(string $term, ?User $principal, string $ns, array $filters): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        [$nsSql, $nsParams] = self::nsPrefixClause($ns);
        [$filterSql, $filterParams] = self::facetFilterClause($filters);
        $sql = 'SELECT p.pid FROM fts JOIN pages p ON p.rowid = fts.rowid WHERE fts MATCH :term' . $clauseSql . $nsSql . $filterSql
            . ' UNION SELECT p.pid FROM pages p WHERE ' . self::ACCESSION_MATCH . $clauseSql . $nsSql . $filterSql;

        return [$sql, ['term' => $this->ftsExpanded($term), 'acc' => $term] + $clauseParams + $nsParams + $filterParams];
    }

    /**
     * Phase 19: one value per facet, ANDed; an unknown facet or an empty
     * value is no filter
     *
     * @param array<string, string> $filters
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function facetFilterClause(array $filters): array
    {
        $sql = '';
        $params = [];
        foreach (self::FACETS as $name => $facet) {
            $value = $filters[$name] ?? '';
            if (!\is_string($value) || $value === '') {
                continue;
            }
            $param = 'facet_' . $name;
            $sql .= isset($facet['table'])
                ? ' AND EXISTS (SELECT 1 FROM ' . $facet['table'] . ' f WHERE f.pid = p.pid AND f.' . $facet['col'] . ' = :' . $param . ')'
                : ' AND p.' . $facet['col'] . ' = :' . $param;
            $params[$param] = $value;
        }
        // `not_ns` (2026-11-02): a namespace and everything under it left out (/search leaves the library out)
        $not = $filters['not_ns'] ?? '';
        if (\is_string($not) && trim($not, ':') !== '') {
            $sql .= " AND NOT (p.ns = :not_ns OR p.ns LIKE :not_ns_prefix ESCAPE '\\')";
            $params['not_ns'] = trim($not, ':');
            $params['not_ns_prefix'] = Query::likeEscape(trim($not, ':')) . ':%';
        }

        return [$sql, $params];
    }

    /**
     * @param list<mixed> $pids
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function notInClause(array $pids): array
    {
        if ($pids === []) {
            return ['', []];
        }
        $params = [];
        foreach (array_values($pids) as $i => $pid) {
            $params['not_' . $i] = (string) $pid;
        }

        return [' AND p.pid NOT IN (:' . implode(', :', array_keys($params)) . ')', $params];
    }

    /**
     * A namespace filter, prefix-matched like a D36 grant: $ns itself or
     * anything nested under it. Empty $ns means no restriction.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function nsPrefixClause(string $ns): array
    {
        if ($ns === '') {
            return ['', []];
        }

        return [
            " AND (p.ns = :search_ns OR p.ns LIKE :search_ns_prefix ESCAPE '\\')",
            ['search_ns' => $ns, 'search_ns_prefix' => Query::likeEscape($ns) . ':%'],
        ];
    }

    public function backlinks(string $pid, ?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal);
        $stmt = $this->pdo->prepare(
            // Links in the text, and later reports that list this one among their priors; the latest first
            "SELECT p.path, p.title, p.study_date, p.updated, GROUP_CONCAT(DISTINCT l.kind) AS kinds FROM links l JOIN pages p ON p.pid = l.src "
            . "WHERE l.dst_pid = :pid AND l.kind IN ('link', 'prior')" . $clauseSql
            . ' GROUP BY p.pid ORDER BY COALESCE(p.study_date, substr(p.updated, 1, 10)) DESC, p.path'
        );
        $stmt->execute(['pid' => $pid] + $clauseParams);

        return array_map(static fn (array $r): array => [
            'path' => (string) $r['path'],
            'title' => (string) $r['title'],
            'study_date' => $r['study_date'] !== null ? (string) $r['study_date'] : null,
            'updated' => (string) $r['updated'],
            // `prior` when it lists this page among its priors, `link` when its text links here, or both
            'kinds' => array_values(array_intersect(['prior', 'link'], explode(',', (string) $r['kinds']))),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function tagCounts(): array
    {
        $rows = $this->pdo->query('SELECT tag, COUNT(*) AS n FROM page_tags GROUP BY tag ORDER BY n DESC, tag')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): array => ['tag' => (string) $row['tag'], 'n' => (int) $row['n']], $rows);
    }

    public function pathsWithTag(string $tag): array
    {
        $stmt = $this->pdo->prepare('SELECT p.path FROM page_tags t JOIN pages p ON p.pid = t.pid WHERE t.tag = ? ORDER BY p.path');
        $stmt->execute([$tag]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function canSeeMedia(string $file, ?User $principal): bool
    {
        [$clauseSql, $clauseParams] = Query::pageAccessClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM links l JOIN pages p ON p.pid = l.src WHERE l.kind = 'media' AND l.dst_path = :file" . $clauseSql . ' LIMIT 1'
        );
        $stmt->execute(['file' => 'media:' . $file] + $clauseParams);

        return $stmt->fetchColumn() !== false;
    }

    public function findSameDay(?string $strongKey, ?string $weakKey, string $date, ?User $principal): array
    {
        if ($strongKey === null && $weakKey === null) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare(
            'SELECT p.path, p.title, p.study_date, '
            . "json_extract(p.meta_json, '$.exam_title') AS exam_title, "
            . "(SELECT GROUP_CONCAT(modality, ', ') FROM page_modalities WHERE pid = p.pid) AS modality "
            . 'FROM pages p WHERE (p.patient_key = :strong OR p.patient_key_weak = :weak) '
            . 'AND substr(p.study_date, 1, 10) = :date' . $clauseSql . ' ORDER BY p.path'
        );
        $stmt->execute(['strong' => $strongKey ?? '', 'weak' => $weakKey ?? '', 'date' => $date] + $clauseParams);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findByOrderRefs(array $refs, ?User $principal): array
    {
        return $this->findByTopOrExam('order_ref', $refs, $principal);
    }

    public function findByStudyUids(array $uids, ?User $principal): array
    {
        return $this->findByTopOrExam('study_uid', $uids, $principal);
    }

    /**
     * findByMetaValues(), then the same $key on the exams: since phase 27 a
     * report keeps it on its exam (docs/FORMATS.md §12), an older one at the
     * top level.
     *
     * @param 'order_ref'|'study_uid' $key
     * @param list<string>            $values
     *
     * @return array<string, string>
     */
    private function findByTopOrExam(string $key, array $values, ?User $principal): array
    {
        $found = $this->findByMetaValues($key, $values, $principal);
        $values = array_values(array_unique(array_filter($values, static fn (mixed $v): bool => \is_string($v) && $v !== '' && !isset($found[$v]))));
        if ($values === []) {
            return $found;
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $params = [];
        foreach ($values as $i => $value) {
            $params['v' . $i] = $value;
        }
        $stmt = $this->pdo->prepare(
            "SELECT json_extract(e.value, '$." . $key . "') AS v, p.path FROM pages p, json_each(p.meta_json, '$.exams') e "
            . "WHERE json_extract(e.value, '$." . $key . "') IN (:" . implode(', :', array_keys($params)) . ')'
            . $clauseSql . ' ORDER BY p.path'
        );
        $stmt->execute($params + $clauseParams);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(string) $row['v']] ??= (string) $row['path'];
        }

        return $found;
    }

    /**
     * Pages whose frontmatter $key (a fixed name, never input) holds one of
     * $values, through the listing predicate: value → first path.
     *
     * @param 'order_ref'|'study_uid' $key
     * @param list<string>            $values
     *
     * @return array<string, string>
     */
    private function findByMetaValues(string $key, array $values, ?User $principal): array
    {
        $values = array_values(array_unique(array_filter($values, static fn (mixed $v): bool => \is_string($v) && $v !== '')));
        if ($values === []) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $params = [];
        foreach ($values as $i => $value) {
            $params['v' . $i] = $value;
        }
        $stmt = $this->pdo->prepare(
            "SELECT json_extract(p.meta_json, '$." . $key . "') AS v, p.path FROM pages p "
            . "WHERE json_extract(p.meta_json, '$." . $key . "') IN (:" . implode(', :', array_keys($params)) . ')'
            . $clauseSql . ' ORDER BY p.path'
        );
        $stmt->execute($params + $clauseParams);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(string) $row['v']] ??= (string) $row['path'];
        }

        return $found;
    }

    public function accessionsStartingWith(string $prefix): array
    {
        // Every exam's number too (phase 12), or a multi-exam report's 2nd and
        // 3rd would be allocated again: a duplicate, which D20 forbids
        $stmt = $this->pdo->prepare(
            "SELECT accession FROM pages WHERE accession LIKE :prefix ESCAPE '\\'
             UNION SELECT accession FROM page_exams WHERE accession LIKE :prefix ESCAPE '\\'"
        );
        $stmt->execute(['prefix' => addcslashes($prefix, '%_\\') . '%']);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function findByPatientKey(string $patientKey, ?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');

        $stmt = $this->pdo->prepare(
            "SELECT p.pid, p.path, p.title, p.rev, p.status, p.visibility, "
            . "p.site, p.study_date, p.accession, p.device, p.summary, p.updated, p.updated_by, "
            . "json_extract(p.meta_json, '$.exam_title') AS exam_title, "
            // A multi-exam report's numbers, one per exam (phase 12)
            . "(SELECT GROUP_CONCAT(accession, ', ') FROM (SELECT accession FROM page_exams WHERE pid = p.pid AND accession IS NOT NULL ORDER BY n)) AS exam_accessions, "
            . "(SELECT GROUP_CONCAT(modality, ', ') FROM page_modalities WHERE pid = p.pid) AS modality, "
            . "(SELECT GROUP_CONCAT(region, ', ') FROM page_regions WHERE pid = p.pid) AS region "
            . "FROM pages p "
            . "WHERE (p.patient_key = :pk OR p.patient_key_weak = :pk) " . $clauseSql . " "
            . "ORDER BY p.study_date DESC"
        );
        $stmt->execute(['pk' => $patientKey] + $clauseParams);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Other patients who might be the same person (TODO 13, timeline "other
     * exams of the same patient"): another report whose title: the
     * patient's name (D30): matches this one, diacritics-insensitive
     * (the fts table's title column already tokenizes that way, D5), but
     * whose patient_key/patient_key_weak differ from $ownKeys: exactly the
     * case an exact-key match (findByPatientKey()) cannot catch: a CNP on
     * one report and not the other, or a small spelling difference the
     * weak key's hash does not forgive. Read only: this surfaces
     * candidates for a caller to open and judge, never merges anything
     * conf/patient_merges.json (D11's stated escape hatch) is still
     * unbuilt (a decision for the "select to allocate" step, if it is
     * ever wanted).
     *
     * @param list<string> $ownKeys patient_key and/or patient_key_weak already shown for this patient
     *
     * @return list<array<string, mixed>>
     */
    public function findPossiblePatientMatches(string $name, array $ownKeys, string $excludePid, ?User $principal): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $ownKeys = array_values(array_filter($ownKeys, static fn (string $k): bool => $k !== ''));
        $keySql = '';
        $keyParams = [];
        foreach ($ownKeys as $i => $key) {
            $keySql .= " AND (p.patient_key IS NULL OR p.patient_key != :ownkey{$i}) AND (p.patient_key_weak IS NULL OR p.patient_key_weak != :ownkey{$i})";
            $keyParams["ownkey{$i}"] = $key;
        }

        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT p.pid, p.path, p.title, p.study_date, p.patient_key, p.patient_key_weak,
                    (SELECT GROUP_CONCAT(modality, ', ') FROM page_modalities WHERE pid = p.pid) AS modality
             FROM fts JOIN pages p ON p.rowid = fts.rowid
             WHERE fts.title MATCH :name AND p.pid != :excludePid
               AND (p.patient_key IS NOT NULL OR p.patient_key_weak IS NOT NULL)"
            . $keySql . $clauseSql . '
             ORDER BY p.study_date DESC LIMIT 20'
        );
        $stmt->execute(['name' => self::ftsPhrase($name), 'excludePid' => $excludePid] + $keyParams + $clauseParams);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Quoting the WHOLE term as one phrase (an earlier version of this)
     * would only match the tokens adjacent, in that exact order: breaking
     * ordinary multi-word queries and making D28's documented prefix
     * matching on the last token impossible to add. Quoting per token and
     * joining with FTS5's implicit AND keeps both: injection-safe (no
     * token can smuggle FTS5 operator syntax) and D28-compatible (a future
     * prefix_last_token implementation appends `*` inside the last
     * token's quotes, right here).
     */
    /**
     * Reports to draw style examples from (the assistant's {snippets},
     * phase 15e): finished ones (signed, or archived from the import), of
     * this modality, readable by the caller (invariant 6), never this
     * page nor this patient's, best matching any of $terms first.
     *
     * @param list<string> $terms
     *
     * @return list<string> page paths
     */
    public function styleExamples(array $terms, string $modality, string $exceptPid, ?string $patientKey, ?string $patientKeyWeak, ?User $principal, int $limit): array
    {
        $terms = array_values(array_filter($terms, static fn (string $t): bool => preg_match('/^\p{L}{3,}$/u', $t) === 1));
        if ($terms === [] || $modality === '') {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $match = 'body:(' . implode(' OR ', array_map(static fn (string $t): string => '"' . $t . '"', $terms)) . ')';
        $stmt = $this->pdo->prepare(
            "SELECT p.path FROM fts JOIN pages p ON p.rowid = fts.rowid
             WHERE fts MATCH :match AND p.status IN ('signed', 'archived') AND p.pid != :pid
               AND EXISTS (SELECT 1 FROM page_modalities m WHERE m.pid = p.pid AND m.modality = :modality)
               AND (p.patient_key IS NULL OR p.patient_key != :pk)
               AND (p.patient_key_weak IS NULL OR p.patient_key_weak != :pkw)" . $clauseSql . '
             ORDER BY rank LIMIT ' . max(1, min(20, $limit))
        );
        $stmt->execute(['match' => $match, 'pid' => $exceptPid, 'modality' => $modality, 'pk' => $patientKey ?? '', 'pkw' => $patientKeyWeak ?? ''] + $clauseParams);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Reports whose words recall a line being written (the editor's Recall
     * panel, D50): finished ones (signed, or archived from the import)
     * readable by the caller (invariant 6), never this page nor this
     * patient's, matching any of $terms by stem (`"leziu"*`) or a D28
     * synonym, the best match first. `mine`: the caller signed it, or
     * wrote the archived one; with $mineOnly only those (Service\Recall
     * asks twice, so the caller's own are never crowded out); `same`: of
     * this modality.
     *
     * @param list<string> $terms folded (Support\RecallTerms::ofLine())
     *
     * @return list<array{pid: string, path: string, rev: int, study_date: ?string, modality: ?string, mine: bool, same: bool, body: string}>
     */
    public function recallCandidates(array $terms, string $username, string $modality, string $exceptPid, ?string $patientKey, ?string $patientKeyWeak, ?User $principal, bool $mineOnly = false, int $limit = 30): array
    {
        $parts = [];
        foreach ($terms as $term) {
            if (preg_match('/^[\p{L}\p{N}]{2,}$/u', $term) !== 1) {
                continue;
            }
            $stem = RecallTerms::stem($term);
            $prefix = mb_strlen($term) > 4 ? '"' . $stem . '"*' : '"' . $term . '"';
            $parts[] = '(' . $prefix . ' OR ' . $this->ftsExpanded($term) . ')';
        }
        if ($parts === []) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $mine = "(p.signed_by = :me OR (p.signed_by IS NULL AND p.status = 'archived' AND p.updated_by = :me))";
        $stmt = $this->pdo->prepare(
            'SELECT p.pid, p.path, p.rev, p.study_date, fts.body,
                    (SELECT MIN(m.modality) FROM page_modalities m WHERE m.pid = p.pid) AS modality,
                    ' . $mine . " AS mine,
                    EXISTS (SELECT 1 FROM page_modalities m WHERE m.pid = p.pid AND m.modality = :modality) AS same
             FROM fts JOIN pages p ON p.rowid = fts.rowid
             WHERE fts MATCH :match AND p.status IN ('signed', 'archived') AND p.pid != :pid
               AND (p.patient_key IS NULL OR p.patient_key != :pk)
               AND (p.patient_key_weak IS NULL OR p.patient_key_weak != :pkw)" . ($mineOnly ? ' AND ' . $mine : '') . $clauseSql . '
             ORDER BY rank LIMIT ' . max(1, min(100, $limit))
        );
        $stmt->execute([
            'match' => 'body:(' . implode(' OR ', $parts) . ')',
            'me' => $username,
            'modality' => $modality,
            'pid' => $exceptPid,
            'pk' => $patientKey ?? '',
            'pkw' => $patientKeyWeak ?? '',
        ] + $clauseParams);

        return array_map(static fn (array $r): array => [
            'pid' => (string) $r['pid'],
            'path' => (string) $r['path'],
            'rev' => (int) $r['rev'],
            'study_date' => $r['study_date'] !== null ? (string) $r['study_date'] : null,
            'modality' => $r['modality'] !== null ? (string) $r['modality'] : null,
            'mine' => (bool) $r['mine'],
            'same' => (bool) $r['same'],
            'body' => (string) $r['body'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Library passages (passage_fts, 2026-11-02) about any of $terms (each by its stem or a D28
     * synonym, as recallCandidates()), best first by BM25, among the sources the caller can see
     * (invariant 6) and, when $pids is a list, only those (a notebook's sources); null: the whole
     * library. Ask the notebook and Ask the library read passages here, never whole sources.
     *
     * @param list<string>  $terms folded
     * @param ?list<string> $pids
     *
     * @return list<array{pid: string, path: string, title: string, n: int, page: ?int, section: string, book: bool, text: string, snippet: string}>
     */
    public function passagesAbout(array $terms, ?array $pids, ?User $principal, int $limit = 80): array
    {
        $parts = [];
        foreach ($terms as $term) {
            if (preg_match('/^[\p{L}\p{N}]{2,}$/u', $term) !== 1) {
                continue;
            }
            $prefix = mb_strlen($term) > 4 ? '"' . RecallTerms::stem($term) . '"*' : '"' . $term . '"';
            $parts[] = '(' . $prefix . ' OR ' . $this->ftsExpanded($term) . ')';
        }

        return $parts === [] ? [] : $this->passages('{text section}:(' . implode(' OR ', $parts) . ')', $pids, $principal, $limit);
    }

    /**
     * Library passages holding every word of $query (as /search reads a query: D28 synonyms, each
     * word quoted), best first: the library's own text search
     *
     * @return list<array{pid: string, path: string, title: string, n: int, page: ?int, section: string, book: bool, text: string, snippet: string}>
     */
    public function passagesMatching(string $query, ?User $principal, int $limit = 200): array
    {
        $match = $this->ftsExpanded($query);

        return $match === '' ? [] : $this->passages('text:(' . $match . ')', null, $principal, $limit);
    }

    /**
     * Passages by place, for what the vectors found (their text to send and to check the sha
     * against), among the sources the caller can see
     *
     * @param list<array{pid: string, n: int}> $places
     *
     * @return array<string, array{pid: string, path: string, title: string, n: int, page: ?int, section: string, book: bool, text: string, snippet: string}> by "pid:n"
     */
    public function passagesAt(array $places, ?User $principal): array
    {
        $out = [];
        foreach (array_chunk($places, 200) as $chunk) {
            $or = [];
            $params = [];
            foreach ($chunk as $i => $place) {
                $or[] = '(f.pid = :p' . $i . ' AND f.n = :n' . $i . ')';
                $params['p' . $i] = $place['pid'];
                $params['n' . $i] = $place['n'];
            }
            [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
            $stmt = $this->pdo->prepare('SELECT f.pid, p.path, p.title, f.n, f.page, f.section, json_extract(p.meta_json, \'$.book\') IS NOT NULL AS book, f.text, \'\' AS snippet FROM passage_fts f JOIN pages p ON p.pid = f.pid WHERE (' . implode(' OR ', $or) . ')' . $clauseSql);
            $stmt->execute($params + $clauseParams);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $passage = self::passageRow($row);
                $out[$passage['pid'] . ':' . $passage['n']] = $passage;
            }
        }

        return $out;
    }

    /**
     * How many characters each source's passages hold, for whether a notebook fits one request
     * whole without reading its sources
     *
     * @param list<string> $pids
     *
     * @return array<string, int>
     */
    public function passageLengths(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT pid, SUM(length(text)) FROM passage_fts WHERE pid IN (' . implode(', ', array_fill(0, \count($pids), '?')) . ') GROUP BY pid');
        $stmt->execute(array_values($pids));

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * The library sources the caller can see, by pid (those that have passages)
     *
     * @return list<string>
     */
    public function passagePids(?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare('SELECT DISTINCT f.pid FROM passage_fts f JOIN pages p ON p.pid = f.pid WHERE 1 = 1' . $clauseSql);
        $stmt->execute($clauseParams);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The library sources directly in $ns the caller can see: pages carrying a record (`csl`) or
     * an original, with a file or not (Support\LibrarySource)
     *
     * @return list<string> pids
     */
    public function sourcePids(string $ns, ?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare("SELECT p.pid FROM pages p WHERE p.ns = :ns AND (json_extract(p.meta_json, '$.csl') IS NOT NULL OR json_extract(p.meta_json, '$.original') IS NOT NULL)" . $clauseSql);
        $stmt->execute(['ns' => $ns] + $clauseParams);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param ?list<string> $pids
     *
     * @return list<array{pid: string, path: string, title: string, n: int, page: ?int, section: string, book: bool, text: string, snippet: string}>
     */
    private function passages(string $match, ?array $pids, ?User $principal, int $limit): array
    {
        if ($pids === []) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $params = ['match' => $match] + $clauseParams;
        $in = '';
        if ($pids !== null) {
            $marks = [];
            foreach (array_values($pids) as $i => $pid) {
                $marks[] = ':pid' . $i;
                $params['pid' . $i] = $pid;
            }
            $in = ' AND f.pid IN (' . implode(', ', $marks) . ')';
        }
        $stmt = $this->pdo->prepare(
            "SELECT f.pid, p.path, p.title, f.n, f.page, f.section, json_extract(p.meta_json, '$.book') IS NOT NULL AS book, f.text,
                    snippet(passage_fts, 0, '" . self::SNIPPET_OPEN . "', '" . self::SNIPPET_CLOSE . "', '…', 24) AS snippet
             FROM passage_fts f JOIN pages p ON p.pid = f.pid
             WHERE passage_fts MATCH :match" . $in . $clauseSql . '
             ORDER BY bm25(passage_fts, 1.0, 3.0), f.pid, f.n LIMIT ' . max(1, min(1000, $limit))
        );
        $stmt->execute($params);

        return array_map(self::passageRow(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{pid: string, path: string, title: string, n: int, page: ?int, section: string, book: bool, text: string, snippet: string}
     */
    private static function passageRow(array $row): array
    {
        return [
            'pid' => (string) $row['pid'],
            'path' => (string) $row['path'],
            'title' => (string) $row['title'],
            'n' => (int) $row['n'],
            'page' => $row['page'] !== null && $row['page'] !== '' ? (int) $row['page'] : null,
            'section' => (string) ($row['section'] ?? ''),
            'book' => (bool) ($row['book'] ?? false),
            'text' => (string) $row['text'],
            'snippet' => (string) $row['snippet'],
        ];
    }

    /**
     * ftsPhrase() with D28's synonyms: a query that is a synonym term as a
     * whole ("hernie de disc"), or any one token of it, matches any term of
     * its group:`"hernie" OR "hernia" OR "hernie de disc"`, each quoted, so
     * the injection-safety above is unchanged.
     */
    private function ftsExpanded(string $term): string
    {
        if ($this->synonyms === null) {
            $this->synonyms = [];
            // A term in several groups ("SM" under demielinizare and its own) matches them all
            foreach ($this->synonymGroups !== null ? ($this->synonymGroups)() : [] as $group) {
                foreach ($group as $synonym) {
                    $this->synonyms[Slug::fold($synonym)] = [...$this->synonyms[Slug::fold($synonym)] ?? [], ...$group];
                }
            }
            unset($this->synonyms['']);
            $this->synonyms = array_map(static fn (array $terms): array => array_values(array_unique($terms)), $this->synonyms);
        }
        $group = $this->synonyms[Slug::fold($term)] ?? null;
        if ($group !== null) {
            return self::anyOf($group);
        }
        $tokens = preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Explicit AND: FTS5 takes an implicit one between phrases only, not after a (…) group
        return implode(' AND ', array_map(
            fn (string $token): string => isset($this->synonyms[Slug::fold($token)])
                ? self::anyOf($this->synonyms[Slug::fold($token)])
                : self::ftsPhrase($token),
            $tokens
        ));
    }

    /** @param list<string> $terms */
    private static function anyOf(array $terms): string
    {
        return '(' . implode(' OR ', array_map(static fn (string $t): string => '"' . str_replace('"', '""', $t) . '"', $terms)) . ')';
    }

    private static function ftsPhrase(string $term): string
    {
        $tokens = preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(
            static fn (string $token): string => '"' . str_replace('"', '""', $token) . '"',
            $tokens
        ));
    }

    /**
     * Turns a raw search() 'snippet' value into HTML safe to echo directly:
     * escape everything, then turn the sentinel markers into real <mark>
     * tags. The only correct place for this is here, next to where the
     * markers are chosen: nothing outside Index\Sqlite should know what
     * they are.
     */
    public static function highlightSnippet(string $rawSnippet): string
    {
        $escaped = htmlspecialchars($rawSnippet, ENT_QUOTES);

        return str_replace([self::SNIPPET_OPEN, self::SNIPPET_CLOSE], ['<mark>', '</mark>'], $escaped);
    }

    /**
     * The same raw search() 'snippet' value, for a non-HTML consumer (the
     * palette's JSON response): the sentinel markers are stripped outright
     * rather than turned into markup, since a JSON client decides its own
     * rendering and shouldn't receive two literal control bytes (\x02/\x03)
     * it has no way to interpret.
     */
    public static function plainSnippet(string $rawSnippet): string
    {
        return str_replace([self::SNIPPET_OPEN, self::SNIPPET_CLOSE], '', $rawSnippet);
    }

    private function write(PageSnapshot $snapshot): void
    {
        $fm = $snapshot->frontmatter;
        // The frontmatter title is an override; else the body's first heading (Support\PageTitle)
        $title = PageTitle::of($fm, $snapshot->body);
        // Every exam of a report, in either shape (phase 27): one row each in page_exams
        $exams = ReportPath::isReport($snapshot->path) || isset($fm['exams']) ? array_map(static fn (array $e): array => [
            'title' => MetaText::text($e['title'] ?? null),
            'region' => Exams::listOf($e['region'] ?? null),
            'accession' => MetaText::text($e['accession'] ?? null),
            'protocol' => MetaText::text($e['protocol'] ?? null),
        ], Exams::of($fm)) : [];
        // A report's shared values and its exams' own are read in every shape (Support\Exams): the index
        // holds what a reader of the page sees, whatever shape the file is stored in
        $isReport = $exams !== [];
        $shared = Exams::report($fm);
        $modalities = $isReport ? $shared['modality'] : self::asList($fm['modality'] ?? null);
        // Facets take every exam's regions
        $regions = $isReport ? Exams::regions($fm) : self::asList($fm['region'] ?? null);
        // The exams' titles joined: the stored frontmatter carries them on the exams only
        $meta = $fm;
        if ($isReport && ($examTitle = Exams::title($fm)) !== '') {
            $meta['exam_title'] = $examTitle;
        }
        $tags = self::asList($fm['tags'] ?? null);
        $priors = self::asList($fm['priors'] ?? null);

        $patient = \is_array($fm['patient'] ?? null) ? $fm['patient'] : [];
        // TODO 13: an explicit patient.key override: set by confirming a possible
        // match on the patient tab: wins over the cnp-derived key (D11 escape hatch,
        // written to disk per invariant 1, no separate conf/patient_merges.json)
        $patientKey = isset($patient['key']) && $patient['key'] !== ''
            ? (string) $patient['key']
            : PatientKey::strong(isset($patient['cnp']) ? (string) $patient['cnp'] : null);
        $patientKeyWeak = isset($patient['name']) && $patient['name'] !== ''
            ? PatientKey::weak(
                (string) $patient['name'],
                isset($patient['born']) ? (int) $patient['born'] : null,
                isset($patient['sex']) ? (string) $patient['sex'] : null,
            )
            : null;

        $this->pdo->prepare(
            'INSERT INTO pages (
                pid, path, ns, title, rev, status, visibility,
                site, device, accession, study_date, protocol, summary,
                patient_key, patient_key_weak,
                updated, updated_by, edited, edited_by, signed_at, signed_by, bytes, mtime, body_sha, meta_json
            ) VALUES (
                :pid, :path, :ns, :title, :rev, :status, :visibility,
                :site, :device, :accession, :study_date, :protocol, :summary,
                :patient_key, :patient_key_weak,
                :updated, :updated_by, :edited, :edited_by, :signed_at, :signed_by, :bytes, :mtime, :body_sha, :meta_json
            )
            ON CONFLICT(pid) DO UPDATE SET
                path = excluded.path, ns = excluded.ns, title = excluded.title, rev = excluded.rev,
                status = excluded.status, visibility = excluded.visibility,
                site = excluded.site, device = excluded.device, accession = excluded.accession,
                study_date = excluded.study_date, protocol = excluded.protocol, summary = excluded.summary,
                patient_key = excluded.patient_key, patient_key_weak = excluded.patient_key_weak,
                updated = excluded.updated, updated_by = excluded.updated_by,
                edited = excluded.edited, edited_by = excluded.edited_by,
                signed_at = excluded.signed_at, signed_by = excluded.signed_by, bytes = excluded.bytes,
                mtime = excluded.mtime, body_sha = excluded.body_sha, meta_json = excluded.meta_json'
        )->execute([
            'pid' => $snapshot->pid,
            'path' => $snapshot->path,
            'ns' => $snapshot->ns,
            'title' => $title,
            'rev' => $snapshot->rev,
            'status' => $snapshot->status,
            'visibility' => $snapshot->visibility,
            'site' => $fm['site'] ?? null,
            'device' => $isReport ? ($shared['device'] !== '' ? $shared['device'] : null) : ($fm['device'] ?? null),
            // A multi-exam report keeps its numbers per exam; the first stands for the page
            'accession' => $isReport ? (($exams[0]['accession'] ?? '') !== '' ? $exams[0]['accession'] : null) : ($fm['accession'] ?? null),
            // The day, and the earliest exam's time when an exam has one
            'study_date' => $isReport ? ($shared['moment'] !== '' ? $shared['moment'] : null) : ($fm['study_date'] ?? null),
            'protocol' => $fm['protocol'] ?? (($exams[0]['protocol'] ?? '') !== '' ? $exams[0]['protocol'] : null),
            'summary' => $fm['summary'] ?? null,
            'patient_key' => $patientKey,
            'patient_key_weak' => $patientKeyWeak,
            'updated' => $snapshot->updated,
            'updated_by' => $snapshot->updatedBy,
            'edited' => $snapshot->edited,
            'edited_by' => $snapshot->editedBy,
            'signed_at' => $snapshot->signedAt,
            'signed_by' => $snapshot->signedBy,
            'bytes' => $snapshot->bytes,
            'mtime' => $snapshot->mtime,
            'body_sha' => $snapshot->bodySha,
            'meta_json' => json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);

        $rowid = (int) $this->rowidFor($snapshot->pid);

        $this->replaceChildRows('page_modalities', 'modality', $snapshot->pid, $modalities);
        $this->replaceChildRows('page_regions', 'region', $snapshot->pid, $regions);
        $this->replaceChildRows('page_tags', 'tag', $snapshot->pid, $tags);
        $this->replaceExams($snapshot->pid, $exams);
        $this->replaceLinks($snapshot->pid, 'prior', $priors);
        // A text page (D40) shows no links, so it has none to index; a `[@key]` citation is a link to the library page (its backlinks are "cited by")
        $this->replaceLinks($snapshot->pid, 'link', BodyFormat::isText($fm) ? [] : [...InternalLink::extract($snapshot->body), ...array_map(fn (string $key): string => $this->libraryNamespace . ':' . $key, InternalLink::citedKeys($snapshot->body))]);
        $this->replaceLinks($snapshot->pid, 'media', array_map(static fn (string $file): string => 'media:' . $file, $snapshot->media));
        // Links written before this page existed (or before it moved here) now resolve
        $this->pdo->prepare('UPDATE links SET dst_pid = ? WHERE dst_path = ? AND dst_pid IS NULL')
            ->execute([$snapshot->pid, $snapshot->path]);

        $this->pdo->prepare('DELETE FROM fts WHERE rowid = ?')->execute([$rowid]);
        $this->pdo->prepare('INSERT INTO fts (rowid, title, summary, body, tags, pid) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$rowid, $title, (string) ($fm['summary'] ?? ''), $snapshot->body, implode(' ', $tags), $snapshot->pid]);

        // A library source's passages (2026-11-02), the cut index:vectors embeds
        $this->pdo->prepare('DELETE FROM passage_fts WHERE pid = ?')->execute([$snapshot->pid]);
        if (LibrarySource::isSource($fm)) {
            $insert = $this->pdo->prepare('INSERT INTO passage_fts (text, section, pid, n, page) VALUES (?, ?, ?, ?, ?)');
            $book = LibrarySource::bookTrail($fm);
            foreach (SourcePassages::ofSource($snapshot->body) as $passage) {
                $section = SourcePassages::trail($book, $passage['section']);
                $insert->execute([$passage['text'], $section, $snapshot->pid, $passage['n'], $passage['page']]);
            }
        }
    }

    /**
     * @param list<string> $values
     */
    private function replaceChildRows(string $table, string $column, string $pid, array $values): void
    {
        $this->pdo->prepare("DELETE FROM {$table} WHERE pid = ?")->execute([$pid]);
        $insert = $this->pdo->prepare("INSERT INTO {$table} (pid, {$column}) VALUES (?, ?)");
        foreach (array_unique($values) as $value) {
            $insert->execute([$pid, $value]);
        }
    }

    /**
     * @param list<array{title: string, region: list<string>, accession: string, protocol: string}> $exams
     */
    private function replaceExams(string $pid, array $exams): void
    {
        $this->pdo->prepare('DELETE FROM page_exams WHERE pid = ?')->execute([$pid]);
        $insert = $this->pdo->prepare('INSERT INTO page_exams (pid, n, title, accession) VALUES (?, ?, ?, ?)');
        foreach ($exams as $i => $exam) {
            $insert->execute([$pid, $i + 1, $exam['title'], $exam['accession'] !== '' ? $exam['accession'] : null]);
        }
    }

    /**
     * Links of one $kind from $pid: `prior` from the frontmatter list, and
     * `link` from the body (Support\InternalLink). template/protocol
     * linking is not derived yet. A target that does not exist yet is kept
     * with dst_pid NULL and resolved when that page is written.
     *
     * @param list<string> $paths
     */
    private function replaceLinks(string $pid, string $kind, array $paths): void
    {
        $this->pdo->prepare('DELETE FROM links WHERE src = ? AND kind = ?')->execute([$pid, $kind]);
        $resolve = $this->pdo->prepare('SELECT pid FROM pages WHERE path = ?');
        $insert = $this->pdo->prepare('INSERT INTO links (src, dst_path, dst_pid, kind) VALUES (?, ?, ?, ?)');

        foreach (array_unique($paths) as $path) {
            $resolve->execute([$path]);
            $dstPid = $resolve->fetchColumn();
            $insert->execute([$pid, $path, $dstPid !== false ? $dstPid : null, $kind]);
        }
    }

    public function statsRows(?User $principal, array $filters): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $where = " AND (p.ns = '" . ReportPath::ROOT . "' OR p.ns LIKE '" . ReportPath::ROOT . ":%')"
            . " AND (p.status = 'draft' OR p.study_date >= :since OR p.signed_at >= :since)";
        $params = ['since' => $filters['since']];
        if (($filters['site'] ?? '') !== '') {
            $where .= ' AND p.site = :site';
            $params['site'] = $filters['site'];
        }
        if (($filters['modality'] ?? '') !== '') {
            $where .= ' AND EXISTS (SELECT 1 FROM page_modalities m WHERE m.pid = p.pid AND m.modality = :modality)';
            $params['modality'] = $filters['modality'];
        }
        $stmt = $this->pdo->prepare(
            "SELECT p.path, p.title, p.status, p.site, p.study_date, p.signed_at, p.signed_by, p.updated,
                    (SELECT GROUP_CONCAT(modality, '||') FROM page_modalities WHERE pid = p.pid) AS modalities
             FROM pages p WHERE 1 = 1" . $where . $clauseSql
        );
        $stmt->execute($params + $clauseParams);

        return array_map(static fn (array $row): array => [
            'path' => (string) $row['path'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'site' => $row['site'] !== null ? (string) $row['site'] : null,
            'study_date' => $row['study_date'] !== null ? (string) $row['study_date'] : null,
            'signed_at' => $row['signed_at'] !== null ? (string) $row['signed_at'] : null,
            'signed_by' => $row['signed_by'] !== null ? (string) $row['signed_by'] : null,
            'updated' => (string) $row['updated'],
            'modalities' => $row['modalities'] !== null && $row['modalities'] !== '' ? explode('||', (string) $row['modalities']) : [],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function siteCounts(?User $principal): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare(
            "SELECT p.site, COUNT(*) AS n FROM pages p WHERE p.site IS NOT NULL AND p.site != ''"
            . " AND (p.ns = '" . ReportPath::ROOT . "' OR p.ns LIKE '" . ReportPath::ROOT . ":%')" . $clauseSql . ' GROUP BY p.site'
        );
        $stmt->execute($clauseParams);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['site']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Phase 34e: what page_vectors holds, per pid: the model and the sha of
     * the text it was made from
     *
     * @return array<string, array{model: string, sha: string}>
     */
    public function vectorStates(): array
    {
        $states = [];
        foreach ($this->pdo->query('SELECT pid, model, sha FROM page_vectors')?->fetchAll(PDO::FETCH_ASSOC) ?? [] as $row) {
            $states[(string) $row['pid']] = ['model' => (string) $row['model'], 'sha' => (string) $row['sha']];
        }

        return $states;
    }

    /** @param list<float> $vector unit length */
    public function putVector(string $pid, string $model, string $sha, array $vector): void
    {
        $this->pdo->prepare(
            'INSERT INTO page_vectors (pid, model, sha, dim, vec) VALUES (:pid, :model, :sha, :dim, :vec)
             ON CONFLICT(pid) DO UPDATE SET model = excluded.model, sha = excluded.sha, dim = excluded.dim, vec = excluded.vec'
        )->execute(['pid' => $pid, 'model' => $model, 'sha' => $sha, 'dim' => \count($vector), 'vec' => pack('g*', ...$vector)]);
    }

    /** @param list<string> $pids */
    public function deleteVectors(array $pids): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM page_vectors WHERE pid = ?');
        foreach ($pids as $pid) {
            $stmt->execute([$pid]);
        }
    }

    /**
     * Library passages (docs/library.md, phase 7): what passage_vectors holds, per pid, the model
     * and each passage's sha in order
     *
     * @return array<string, array{model: string, shas: list<string>}>
     */
    public function passageStates(): array
    {
        $states = [];
        foreach ($this->pdo->query('SELECT pid, model, sha FROM passage_vectors ORDER BY pid, n')?->fetchAll(PDO::FETCH_ASSOC) ?? [] as $row) {
            $pid = (string) $row['pid'];
            $states[$pid] ??= ['model' => (string) $row['model'], 'shas' => []];
            $states[$pid]['shas'][] = (string) $row['sha'];
        }

        return $states;
    }

    /**
     * A source's passage vectors, all of them at once: its rows replaced in one transaction, so a
     * source is never half one text and half another
     *
     * @param list<array{n: int, sha: string, page: ?int, vec: list<float>}> $passages unit length
     */
    public function putPassages(string $pid, string $model, array $passages): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM passage_vectors WHERE pid = ?')->execute([$pid]);
            $stmt = $this->pdo->prepare('INSERT INTO passage_vectors (pid, n, model, sha, page, dim, vec) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($passages as $p) {
                $stmt->execute([$pid, $p['n'], $model, $p['sha'], $p['page'], \count($p['vec']), pack('g*', ...$p['vec'])]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @param list<string> $pids */
    public function deletePassages(array $pids): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM passage_vectors WHERE pid = ?');
        foreach ($pids as $pid) {
            $stmt->execute([$pid]);
        }
    }

    /**
     * Whether any of $pids has passage vectors by $model: none (index:vectors not run yet) asks
     * the embedding model nothing
     *
     * @param list<string> $pids
     */
    public function hasPassages(string $model, ?array $pids): bool
    {
        if ($pids === []) {
            return false;
        }
        // null: any source of the library (Ask the library)
        $stmt = $this->pdo->prepare('SELECT 1 FROM passage_vectors WHERE model = ? AND dim > 0' . ($pids !== null ? ' AND pid IN (' . implode(', ', array_fill(0, \count($pids), '?')) . ')' : '') . ' LIMIT 1');
        $stmt->execute([$model, ...array_values($pids ?? [])]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * A source's passage vectors (docs/library.md, D60: Related sources): the model and every passage's
     * unit vector, in order; none when the source was not embedded
     *
     * @return array{model: string, vectors: list<list<float>>}|null
     */
    public function passageVectors(string $pid): ?array
    {
        $stmt = $this->pdo->prepare('SELECT model, dim, vec FROM passage_vectors WHERE pid = ? AND dim > 0 ORDER BY n');
        $stmt->execute([$pid]);
        $model = null;
        $vectors = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $model ??= (string) $row['model'];
            if ((string) $row['model'] === $model) {
                $vectors[] = array_values(unpack('g*', (string) $row['vec']) ?: []);
            }
        }

        return $model !== null && $vectors !== [] ? ['model' => $model, 'vectors' => $vectors] : null;
    }

    /**
     * The library pages cited by the pages that cite $pid (co-citation, D60: Related sources), most
     * shared pages first. Both the citing pages and the pages found are read under the caller's
     * visibility (invariant 6): a private page's citations tell nothing to a caller who cannot read it.
     *
     * @return list<array{pid: string, shared: int}>
     */
    public function coCited(string $pid, string $libraryNamespace, ?User $principal, int $limit = 20): array
    {
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare("SELECT DISTINCT l.src FROM links l JOIN pages p ON p.pid = l.src WHERE l.dst_pid = :pid AND l.kind = 'link'" . $clauseSql);
        $stmt->execute(['pid' => $pid] + $clauseParams);
        $citing = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($citing === []) {
            return [];
        }
        $marks = [];
        $params = ['pid' => $pid, 'lib' => Query::likeEscape($libraryNamespace) . ':%'] + $clauseParams;
        foreach ($citing as $i => $src) {
            $marks[] = ':s' . $i;
            $params['s' . $i] = $src;
        }
        $stmt = $this->pdo->prepare(
            "SELECT l.dst_pid AS pid, COUNT(DISTINCT l.src) AS shared FROM links l JOIN pages p ON p.pid = l.dst_pid "
            . "WHERE l.kind = 'link' AND l.dst_pid != :pid AND l.src IN (" . implode(', ', $marks) . ") AND p.path LIKE :lib ESCAPE '\\'" . $clauseSql
            . ' GROUP BY l.dst_pid ORDER BY shared DESC, l.dst_pid LIMIT ' . max(1, $limit)
        );
        $stmt->execute($params);

        return array_map(static fn (array $r): array => ['pid' => (string) $r['pid'], 'shared' => (int) $r['shared']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The passages of $pids nearest to $query (cosine: unit vectors, a dot product), best first,
     * among the pages the caller can see (invariant 6: the visibility predicate picks the
     * candidates before any score); a score under $minScore is no match. Brute force in PHP, as
     * similar(). The caller checks each passage's sha against the text it cuts now.
     *
     * @param list<float>   $query unit length
     * @param ?list<string> $pids null: every source
     *
     * @return list<array{pid: string, n: int, sha: string, page: ?int, score: float}>
     */
    public function passageCandidates(array $query, string $model, ?array $pids, ?User $principal, int $limit = 20, float $minScore = 0.0): array
    {
        $dim = \count($query);
        if ($dim === 0 || $pids === []) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $marks = [];
        $params = ['model' => $model, 'dim' => $dim] + $clauseParams;
        foreach (array_values($pids ?? []) as $i => $pid) {
            $marks[] = ':q' . $i;
            $params['q' . $i] = $pid;
        }
        // null: every source the caller can see (Ask the library)
        $stmt = $this->pdo->prepare(
            'SELECT v.pid, v.n, v.sha, v.page, v.vec FROM passage_vectors v JOIN pages p ON p.pid = v.pid '
            . 'WHERE v.model = :model AND v.dim = :dim' . ($pids !== null ? ' AND v.pid IN (' . implode(', ', $marks) . ')' : '') . $clauseSql
        );
        $stmt->execute($params);
        $hits = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $other = unpack('g*', (string) $row[4]) ?: [];
            $dot = 0.0;
            for ($i = 0; $i < $dim; ++$i) {
                $dot += $query[$i] * $other[$i + 1];
            }
            if ($dot >= $minScore) {
                $hits[] = ['pid' => (string) $row[0], 'n' => (int) $row[1], 'sha' => (string) $row[2], 'page' => $row[3] !== null ? (int) $row[3] : null, 'score' => round($dot, 4)];
            }
        }
        usort($hits, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return \array_slice($hits, 0, max(1, $limit));
    }

    /** The tag that marks a normal report: Similar reports leaves it out (the `tags` prompt adds it) */
    public const NORMAL_TAG = TagList::NORMAL;

    /**
     * Why $pid has no Similar reports of its own and is no one else's:
     * `normal`: tagged so (read live from page_tags, so a save counts at
     * once); `common`: the text its vector was made from is shared by at
     * least $commonMin reports (a stock conclusion; 0: off). Null: neither.
     */
    public function similarExcluded(string $pid, string $model, int $commonMin = 0): ?string
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM page_tags WHERE pid = ? AND tag = ?');
        $stmt->execute([$pid, self::NORMAL_TAG]);
        if ($stmt->fetchColumn() !== false) {
            return 'normal';
        }
        if ($commonMin < 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM page_vectors WHERE model = :model AND sha = (SELECT sha FROM page_vectors WHERE pid = :pid AND model = :model)');
        $stmt->execute(['model' => $model, 'pid' => $pid]);

        return (int) $stmt->fetchColumn() >= $commonMin ? 'common' : null;
    }

    /** The sha of the text $pid's vector was made from by $model; null: none */
    public function vectorSha(string $pid, string $model): ?string
    {
        $stmt = $this->pdo->prepare('SELECT sha FROM page_vectors WHERE pid = ? AND model = ?');
        $stmt->execute([$pid, $model]);
        $sha = $stmt->fetchColumn();

        return $sha !== false ? (string) $sha : null;
    }

    /**
     * Phase 34e: the reports nearest to $pid by their vectors (cosine: the
     * vectors are unit length, so a dot product), among those the caller
     * can see (invariant 6: the visibility predicate picks the candidates,
     * before any score), other patients' only: the patient's own reports
     * are the timeline's. Brute force in PHP: no vector extension. A
     * report scoring below $minScore is no match at all (Admin → AI's
     * *Minimum similarity*): fewer than $limit, or none, rather than filler.
     * A normal report (similarExcluded()) is never a candidate, and has
     * none of its own: they all read alike, and would crowd out the rest.
     *
     * @return list<array<string, mixed>> best first, each with its `score`
     */
    public function similar(string $pid, string $model, ?User $principal, int $limit = 10, float $minScore = 0.0, int $commonMin = 0): array
    {
        $stmt = $this->pdo->prepare('SELECT v.vec, p.patient_key, p.patient_key_weak FROM page_vectors v JOIN pages p ON p.pid = v.pid WHERE v.pid = ? AND v.model = ?');
        $stmt->execute([$pid, $model]);
        $own = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($own === false || $this->similarExcluded($pid, $model, $commonMin) !== null) {
            return [];
        }
        $mine = array_values(unpack('g*', (string) $own['vec']) ?: []);
        $dim = \count($mine);
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare(
            'SELECT v.pid, v.vec FROM page_vectors v JOIN pages p ON p.pid = v.pid '
            . "WHERE v.model = :model AND v.dim = :dim AND v.pid != :pid AND p.path LIKE '" . ReportPath::ROOT . ":%' "
            . 'AND NOT EXISTS (SELECT 1 FROM page_tags t WHERE t.pid = v.pid AND t.tag = :normal) '
            . 'AND (CAST(:common AS INTEGER) = 0 OR v.sha NOT IN (SELECT sha FROM page_vectors WHERE model = :model GROUP BY sha HAVING COUNT(*) >= CAST(:common AS INTEGER))) '
            . 'AND (:pk IS NULL OR p.patient_key IS NULL OR p.patient_key != :pk) '
            . 'AND (:pkw IS NULL OR p.patient_key_weak IS NULL OR p.patient_key_weak != :pkw)' . $clauseSql
        );
        $stmt->execute(['model' => $model, 'dim' => $dim, 'pid' => $pid, 'pk' => $own['patient_key'], 'pkw' => $own['patient_key_weak'], 'normal' => self::NORMAL_TAG, 'common' => max(0, $commonMin)] + $clauseParams);
        $scores = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $other = unpack('g*', (string) $row[1]) ?: [];
            $dot = 0.0;
            for ($i = 0; $i < $dim; ++$i) {
                $dot += $mine[$i] * $other[$i + 1];
            }
            if ($dot >= $minScore) {
                $scores[(string) $row[0]] = $dot;
            }
        }
        arsort($scores);
        $scores = \array_slice($scores, 0, max(1, $limit), true);
        if ($scores === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, \count($scores), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT p.pid, p.path, p.title, p.status, p.study_date, p.summary, '
            . "json_extract(p.meta_json, '$.exam_title') AS exam_title, "
            . '(SELECT GROUP_CONCAT(modality, \', \') FROM page_modalities WHERE pid = p.pid) AS modality '
            . 'FROM pages p WHERE p.pid IN (' . $marks . ')'
        );
        $stmt->execute(array_map('strval', array_keys($scores)));
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['pid']] = $row;
        }
        $out = [];
        foreach ($scores as $other => $score) {
            if (isset($rows[(string) $other])) {
                $out[] = $rows[(string) $other] + ['score' => round($score, 4)];
            }
        }

        return $out;
    }

    /**
     * Ask the archive's semantic side (D53): the finished reports (signed or
     * archived) the caller can read whose vector is nearest to $query (a unit
     * vector from the same model), best first, in recallCandidates()' shape
     * plus the cosine `score`. As similar(): the visibility predicate picks the
     * candidates before any score (invariant 6); a normal report and a stock
     * conclusion ($commonMin) are never candidates; a score under $minScore is
     * no match. A report's vector is its exam title and conclusion, so this finds
     * reports that say the same in other words; its passages are cut from the
     * body as the keyword side's are.
     *
     * @param list<float> $query unit length
     *
     * @return list<array{pid: string, path: string, rev: int, study_date: ?string, modality: ?string, mine: bool, same: bool, body: string, score: float}>
     */
    public function vectorCandidates(array $query, string $model, string $username, ?User $principal, int $limit = 20, float $minScore = 0.0, int $commonMin = 0): array
    {
        $dim = \count($query);
        if ($dim === 0) {
            return [];
        }
        [$clauseSql, $clauseParams] = Query::visibilityClause($principal, 'p.visibility', 'p.ns');
        $stmt = $this->pdo->prepare(
            'SELECT v.pid, v.vec FROM page_vectors v JOIN pages p ON p.pid = v.pid '
            . "WHERE v.model = :model AND v.dim = :dim AND p.status IN ('signed', 'archived') AND p.path LIKE '" . ReportPath::ROOT . ":%' "
            . 'AND NOT EXISTS (SELECT 1 FROM page_tags t WHERE t.pid = v.pid AND t.tag = :normal) '
            . 'AND (CAST(:common AS INTEGER) = 0 OR v.sha NOT IN (SELECT sha FROM page_vectors WHERE model = :model GROUP BY sha HAVING COUNT(*) >= CAST(:common AS INTEGER)))' . $clauseSql
        );
        $stmt->execute(['model' => $model, 'dim' => $dim, 'normal' => self::NORMAL_TAG, 'common' => max(0, $commonMin)] + $clauseParams);
        $scores = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $other = unpack('g*', (string) $row[1]) ?: [];
            $dot = 0.0;
            for ($i = 0; $i < $dim; ++$i) {
                $dot += $query[$i] * $other[$i + 1];
            }
            if ($dot >= $minScore) {
                $scores[(string) $row[0]] = $dot;
            }
        }
        arsort($scores);
        $scores = \array_slice($scores, 0, max(1, min(100, $limit)), true);
        if ($scores === []) {
            return [];
        }
        $mine = "(p.signed_by = :me OR (p.signed_by IS NULL AND p.status = 'archived' AND p.updated_by = :me))";
        $params = ['me' => $username];
        $marks = [];
        foreach (array_keys($scores) as $i => $pid) {
            $marks[] = ':p' . $i;
            $params['p' . $i] = (string) $pid;
        }
        $stmt = $this->pdo->prepare(
            'SELECT p.pid, p.path, p.rev, p.study_date, fts.body,
                    (SELECT MIN(m.modality) FROM page_modalities m WHERE m.pid = p.pid) AS modality,
                    ' . $mine . ' AS mine
             FROM fts JOIN pages p ON p.rowid = fts.rowid
             WHERE p.pid IN (' . implode(', ', $marks) . ')'
        );
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['pid']] = $row;
        }
        $out = [];
        foreach ($scores as $pid => $score) {
            $r = $rows[(string) $pid] ?? null;
            if ($r !== null) {
                $out[] = [
                    'pid' => (string) $r['pid'],
                    'path' => (string) $r['path'],
                    'rev' => (int) $r['rev'],
                    'study_date' => $r['study_date'] !== null ? (string) $r['study_date'] : null,
                    'modality' => $r['modality'] !== null ? (string) $r['modality'] : null,
                    'mine' => (bool) $r['mine'],
                    'same' => false,
                    'body' => (string) $r['body'],
                    'score' => round($score, 4),
                ];
            }
        }

        return $out;
    }

    private function rowidFor(string $pid): ?int
    {
        $stmt = $this->pdo->prepare('SELECT rowid FROM pages WHERE pid = ?');
        $stmt->execute([$pid]);
        $rowid = $stmt->fetchColumn();

        return $rowid !== false ? (int) $rowid : null;
    }

    /**
     * @return list<string>
     */
    private static function asList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (\is_array($value)) {
            $flat = [];
            array_walk_recursive($value, static function (mixed $v) use (&$flat): void {
                $flat[] = (string) $v;
            });

            return $flat;
        }

        return [(string) $value];
    }
}
