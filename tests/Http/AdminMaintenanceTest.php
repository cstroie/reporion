<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use Reporion\Audit\AuditLog;
use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\Grant;
use Reporion\Auth\GrantRole;
use Reporion\Controller\AdminMaintenanceController;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\Session;
use Reporion\Index\Sqlite;
use Reporion\Kernel;
use Reporion\Service\Backup\BackupService;
use Reporion\Service\Maintenance\MaintenanceRunner;
use Reporion\Storage\FileTree;

/**
 * Admin → Maintenance (decided 2026-09-26): the bin/reporion maintenance
 * commands from the browser: owner-only, nothing on GET, check before
 * apply, apply only with the confirm box, Post/Redirect/Get so a refresh
 * never re-runs, one lock with the CLI, reports by pid.
 */
final class AdminMaintenanceTest extends HttpTestCase
{
    private const PATH = 'reports:mri:mioveni:260101-test-subject';

    protected function setUp(): void
    {
        parent::setUp();
        $users = new FlatFileUserStore($this->dataRoot);
        $users->create('owner', password_hash('x', PASSWORD_ARGON2ID), true);
        $users->create('editor', password_hash('x', PASSWORD_ARGON2ID), false, [new Grant('reports', GrantRole::Editor)]);
    }

    public function testOwnerOnlyEverythingElseIs404(): void
    {
        self::assertSame(200, $this->request('GET', '/admin/data', 'owner')->status);
        self::assertSame(301, $this->request('GET', '/admin/maintenance', 'owner')->status, 'the old address goes to Data');
        foreach ([null, 'editor'] as $user) {
            self::assertSame(404, $this->request('GET', '/admin/data', $user)->status);
            self::assertSame(404, $this->request('GET', '/admin/maintenance', $user)->status);
            self::assertSame(404, $this->request('POST', '/admin/maintenance/index:verify', $user, 'mode=check')->status);
        }
        self::assertSame(404, $this->request('POST', '/admin/maintenance/serve', 'owner', 'mode=check')->status, 'only listed tasks');
    }

    public function testACheckIsStoredAndShownAfterARedirectAndARefreshDoesNotRerun(): void
    {
        $this->createPage(self::PATH, 'private', 'RM lombar', 'text');
        $pid = $this->storage()->read(self::PATH)->pid;
        $this->backdatedDelete();

        $post = $this->request('POST', '/admin/maintenance/trash:purge', 'owner', 'mode=check&older_than=30');
        self::assertSame(302, $post->status);
        self::assertMatchesRegularExpression('~/admin/data\?run=\d{8}-\d{6}-[0-9a-f]{6}#report$~', $post->headers['Location']);
        self::assertCount(1, $this->storage()->trash(), 'a check deletes nothing');

        $url = substr($post->headers['Location'], 0, (int) strpos($post->headers['Location'], '#'));
        $shown = $this->request('GET', $url, 'owner');
        self::assertSame(200, $shown->status);
        self::assertStringContainsString('would purge', $shown->body);
        self::assertStringContainsString('RM lombar', $shown->body, 'the owner sees which page');
        self::assertStringContainsString($pid, $shown->body);

        $this->request('GET', $url, 'owner');
        self::assertCount(1, glob($this->dataRoot . '/maintenance/runs/*.json') ?: [], 'showing a run never runs anything');
    }

    public function testTheTagTasksLiveOnTheTagsTabAndComeBackThereWithTheirReport(): void
    {
        $maintenance = $this->request('GET', '/admin/data', 'owner')->body;
        self::assertStringNotContainsString('action="/admin/maintenance/tags:prune"', $maintenance);
        self::assertStringNotContainsString('action="/admin/maintenance/pages:tag"', $maintenance);
        self::assertStringContainsString('action="/admin/maintenance/trash:purge"', $maintenance, 'the others stay');

        $tags = $this->request('GET', '/admin/tags', 'owner')->body;
        self::assertStringContainsString('action="/admin/maintenance/tags:prune"', $tags);
        self::assertStringContainsString('action="/admin/maintenance/pages:tag"', $tags);
        self::assertStringNotContainsString('name="return"', $tags, 'the task, not the form, decides where a run comes back');

        $post = $this->request('POST', '/admin/maintenance/tags:prune', 'owner', 'mode=check&max_uses=1&return=tags');
        self::assertSame(302, $post->status);
        self::assertMatchesRegularExpression('~/admin/tags\?run=\d{8}-\d{6}-[0-9a-f]{6}#report$~', $post->headers['Location']);
        $shown = $this->request('GET', substr($post->headers['Location'], 0, (int) strpos($post->headers['Location'], '#')), 'owner');
        self::assertStringContainsString('tags:prune', $shown->body, 'the report is on the Tags tab');
        self::assertStringContainsString('tags to remove', $shown->body);

        $recent = $this->request('GET', '/admin/data', 'owner')->body;
        self::assertMatchesRegularExpression('~href="/admin/tags\?run=\d{8}-\d{6}-[0-9a-f]{6}#report"~', $recent, 'recent runs link a tag run to the Tags tab');

        $noConfirm = $this->request('POST', '/admin/maintenance/tags:prune', 'owner', 'mode=apply&return=tags');
        self::assertSame(302, $noConfirm->status);
        self::assertStringEndsWith('/admin/tags?maint=confirm', $noConfirm->headers['Location']);
        self::assertStringContainsString('Tick the confirmation box', $this->request('GET', '/admin/tags?maint=confirm', 'owner')->body);

        // The task decides where it comes back, not the form: a tag task to Tags, a storage task to Data
        $plain = $this->request('POST', '/admin/maintenance/tags:prune', 'owner', 'mode=check');
        self::assertStringContainsString('/admin/tags?run=', $plain->headers['Location']);
        $other = $this->request('POST', '/admin/maintenance/index:verify', 'owner', 'mode=check&return=tags');
        self::assertStringContainsString('/admin/data?run=', $other->headers['Location']);
    }

    public function testBackupArchivesAreListedAndDownloadedByTheOwnerOnly(): void
    {
        $this->createPage(self::PATH, 'private', 'RM lombar', 'text');
        $conf = $this->dataRoot . '-conf';
        mkdir($conf, 0775, true);
        $made = (new BackupService($this->dataRoot, $conf))->create();
        $url = '/admin/maintenance/backups/' . $made['file'];

        $list = $this->request('GET', '/admin/data', 'owner');
        self::assertStringContainsString($made['file'], $list->body);
        self::assertStringContainsString('href="' . $url . '"', $list->body);
        self::assertStringContainsString('action="/admin/maintenance/backup:create"', $list->body);

        $download = $this->request('GET', $url, 'owner');
        self::assertSame(200, $download->status);
        self::assertSame('application/gzip', $download->headers['Content-Type']);
        self::assertStringContainsString('attachment', $download->headers['Content-Disposition']);
        self::assertSame((string) $made['size'], $download->headers['Content-Length']);
        self::assertStringContainsString('no-store', $download->headers['Cache-Control']);
        ob_start();
        ($download->stream)();
        $bytes = (string) ob_get_clean();
        self::assertSame(hash('sha256', $bytes), hash_file('sha256', $this->dataRoot . '/backups/' . $made['file']));

        // the audit line carries a size, never a page path
        $audit = (string) file_get_contents((glob($this->dataRoot . '/audit/*.ndjson') ?: [''])[0]);
        self::assertStringContainsString('"action":"backup.download"', $audit);
        self::assertStringNotContainsString('260101-test-subject', $audit);

        foreach ([null, 'editor'] as $user) {
            self::assertSame(404, $this->request('GET', $url, $user)->status);
        }
        self::assertStringNotContainsString($made['file'], $this->request('GET', '/admin/data', 'editor')->body);
        foreach (['reporion-backup-20260101-000000.tar.gz', 'reporion-backup-x.tar.gz', '..%2Findex.sqlite', 'secret.tar.gz'] as $bad) {
            self::assertSame(404, $this->request('GET', '/admin/maintenance/backups/' . $bad, 'owner')->status, $bad);
        }
        rmdir($conf);
    }

    public function testTheArchiveIntegrityCardRunsACheckOnly(): void
    {
        $this->createPage(self::PATH, 'private', 'RM lombar', 'text');

        $page = $this->request('GET', '/admin/data', 'owner');
        self::assertStringContainsString('Archive integrity', $page->body);
        self::assertStringContainsString('name="backup"', $page->body);
        self::assertStringContainsString('bin/reporion integrity:verify', $page->body);

        $post = $this->request('POST', '/admin/maintenance/integrity:verify', 'owner', 'mode=check&backup=');
        self::assertSame(302, $post->status);
        self::assertSame(422, $this->request('POST', '/admin/maintenance/integrity:verify', 'owner', 'mode=apply&confirm=1')->status, 'there is nothing to apply');
        $runs = glob($this->dataRoot . '/maintenance/runs/*.json') ?: [];
        self::assertCount(1, $runs);
        $run = json_decode((string) file_get_contents($runs[0]), true);
        self::assertSame(['task' => 'integrity:verify', 'exit' => 0, 'problems' => 0], ['task' => $run['task'], 'exit' => $run['exit'], 'problems' => $run['summary']['problems']]);
    }

    public function testApplyNeedsTheConfirmBoxAndThenRuns(): void
    {
        $this->createPage(self::PATH, 'private', 'RM', 'text');
        $this->backdatedDelete();

        $refused = $this->request('POST', '/admin/maintenance/trash:purge', 'owner', 'mode=apply&older_than=30');
        self::assertSame(422, $refused->status);
        self::assertCount(1, $this->storage()->trash());

        $applied = $this->request('POST', '/admin/maintenance/trash:purge', 'owner', 'mode=apply&older_than=30&confirm=1');
        self::assertSame(302, $applied->status);
        self::assertSame([], $this->storage()->trash());

        $audit = (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson');
        self::assertStringContainsString('"action":"maintenance.run"', $audit);
        self::assertStringContainsString('"task":"trash:purge"', $audit);
        self::assertStringContainsString('"action":"page.purge","pid"', $audit);
    }

    public function testAWriteWaitsForNoOneWhileAnotherHoldsTheLock(): void
    {
        $lock = MaintenanceRunner::lock($this->dataRoot);
        try {
            $busy = $this->request('POST', '/admin/maintenance/trash:purge', 'owner', 'mode=apply&confirm=1');
            self::assertStringEndsWith('/admin/data?busy=1', $busy->headers['Location']);
            self::assertStringContainsString('in progress', $this->request('GET', '/admin/data?busy=1', 'owner')->body);
            self::assertSame(302, $this->request('POST', '/admin/maintenance/index:verify', 'owner', 'mode=check')->status, 'a check needs no lock');
            self::assertStringEndsWith('/admin/data?busy=1#rebuild', $this->request('POST', '/admin/index/rebuild', 'owner')->headers['Location'], 'nor does a rebuild run beside it');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testTheJsonReportNamesPagesByPidOnly(): void
    {
        $this->createPage(self::PATH, 'private', 'RM', 'text');
        $pid = $this->storage()->read(self::PATH)->pid;
        $this->backdatedDelete();
        $post = $this->request('POST', '/admin/maintenance/trash:purge', 'owner', 'mode=check&older_than=30');
        preg_match('~run=([0-9a-f-]+)~', $post->headers['Location'], $m);

        $json = $this->request('GET', '/admin/maintenance/runs/' . $m[1] . '.json', 'owner');

        self::assertSame('application/json; charset=utf-8', $json->headers['Content-Type']);
        $data = json_decode($json->body, true);
        self::assertSame('trash:purge', $data['task']);
        self::assertSame('check', $data['mode']);
        self::assertSame(1, $data['summary']['would_purge']);
        self::assertSame($pid, $data['items'][0]['pid']);
        self::assertStringNotContainsString('test-subject', $json->body, 'never the path (invariant 8)');
        self::assertSame(404, $this->request('GET', '/admin/maintenance/runs/' . $m[1] . '.json', 'editor')->status);
        self::assertSame(404, $this->request('GET', '/admin/maintenance/runs/../../users/owner.json', 'owner')->status);
    }

    /**
     * Under PHP-FPM the form is answered at once and the run carries on
     * after the response (fastcgi_finish_request()): its file is there as
     * running, the report page says so and reloads, and the run then writes
     * its report over the same file
     */
    public function testUnderFpmTheRunFinishesAfterTheRedirectInTheSameRunFile(): void
    {
        $this->createPage(self::PATH, 'private', 'RM lombar', 'text');
        $this->backdatedDelete();
        $index = new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']);
        $runner = MaintenanceRunner::standard(new FileTree($this->dataRoot, $index), $index, new AuditLog($this->dataRoot . '/audit'), $this->dataRoot, 30);
        $owner = (new FlatFileUserStore($this->dataRoot))->find('owner');

        $post = (new AdminMaintenanceController($runner, detach: true))
            ->run(new Request('POST', '/admin/maintenance/trash:purge', body: 'mode=check&older_than=30'), 'trash:purge', $owner);

        self::assertSame(302, $post->status);
        self::assertNotNull($post->stream, 'the run waits for the response to be out');
        self::assertSame(1, preg_match('~\?run=(\d{8}-\d{6}-[0-9a-f]{6})#report$~', $post->headers['Location'], $m));
        self::assertSame('', $runner->load($m[1])?->finishedAt(), 'its file is there, not finished');
        $running = $this->request('GET', '/admin/data?run=' . $m[1], 'owner');
        self::assertStringContainsString('Still running', $running->body);
        self::assertStringContainsString('window.location.reload()', $running->body);

        ($post->stream)();

        $report = $runner->load($m[1]);
        self::assertNotNull($report);
        self::assertNotSame('', $report->finishedAt());
        self::assertSame(['would_purge' => 1], array_filter($report->summary()));
        self::assertCount(1, glob($this->dataRoot . '/maintenance/runs/*.json') ?: [], 'the report took the placeholder\'s place');
        $done = $this->request('GET', '/admin/data?run=' . $m[1], 'owner');
        self::assertStringNotContainsString('Still running', $done->body);
        self::assertStringContainsString('would purge', $done->body);
    }

    public function testARunThatNeverWroteItsReportIsShownAsStopped(): void
    {
        $file = $this->dataRoot . '/maintenance/runs/20260101-000000-abcdef.json';
        mkdir(\dirname($file), 0775, true);
        file_put_contents($file, (string) json_encode(['task' => 'trash:purge', 'mode' => 'check', 'actor' => 'owner', 'options' => [], 'started' => '2026-01-01T00:00:00+00:00', 'finished' => '']));

        $page = $this->request('GET', '/admin/data?run=20260101-000000-abcdef', 'owner');

        self::assertStringContainsString('stopped before writing its report', $page->body);
        self::assertStringNotContainsString('http-equiv="refresh"', $page->body);
        self::assertStringContainsString('did not finish', $page->body, 'and so in the recent runs');
    }

    private function backdatedDelete(): void
    {
        $this->storage()->delete(self::PATH, 'owner');
        // As the state database records it (D54): deleted 40 days ago
        (new \PDO('sqlite:' . $this->dataRoot . '/reporion.sqlite'))->prepare('UPDATE page SET trashed_at = ? WHERE trashed_at IS NOT NULL')
            ->execute([date('Y-m-d\TH:i:sP', time() - 40 * 86400)]);
    }

    private function storage(): FileTree
    {
        return new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']));
    }

    private function request(string $method, string $path, ?string $user, string $body = ''): Response
    {
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $params);

        return Kernel::boot($this->config)->handle(new Request(
            $method,
            $route,
            query: array_map('strval', $params),
            cookies: $user === null ? [] : ['reporion' => (new Session('test-secret', 'reporion', 3600, new FlatFileUserStore($this->dataRoot)))->issue($user)],
            body: $body,
        ));
    }
}
