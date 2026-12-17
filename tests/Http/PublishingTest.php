<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\Grant;
use Reporion\Auth\GrantRole;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\Session;
use Reporion\Index\Sqlite;
use Reporion\Kernel;
use Reporion\Storage\FileTree;

/**
 * PATCH /api/v1/pages/{path}/meta and GET/POST /{path}/visibility
 * D16's acknowledged publish, and signed reports refused.
 */
final class PublishingTest extends HttpTestCase
{
    private const PATH = 'reports:mri:mioveni:260923-test-subject';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        (new FlatFileUserStore($this->dataRoot))->create('ana', 'x', false, [new Grant('reports:mri', GrantRole::Viewer)]);
        $this->storage()->create(self::PATH, ['title' => 'RM', 'visibility' => 'private', 'patient' => ['name' => 'TEST SUBJECT', 'born' => 1970]], 'body', 'owner');
    }

    public function testMetaChangesAreOneNewRevisionAndStatusIsNeverSetThisWay(): void
    {
        $response = $this->api('owner', ['meta' => ['visibility' => 'unlisted', 'tags' => ['a'], 'status' => 'signed'], 'base_rev' => 1, 'acknowledge' => true]);

        self::assertSame(200, $response->status);
        $page = $this->storage()->read(self::PATH);
        self::assertSame(2, $page->rev);
        self::assertSame('unlisted', $page->visibility);
        self::assertSame(['a'], $page->frontmatter['tags']);
        self::assertSame('draft', $page->status);
    }

    /** The sign screen's summary and tags: the same revision changed in place, the rev unchanged */
    public function testAMinorMetaChangeOverwritesTheRevisionInsteadOfAddingOne(): void
    {
        $response = $this->api('owner', ['meta' => ['summary' => 'Un rezumat.', 'tags' => ['a', 'b']], 'base_rev' => 1, 'minor' => true]);

        self::assertSame(200, $response->status);
        self::assertSame(1, json_decode($response->body, true)['rev']);
        $page = $this->storage()->read(self::PATH);
        self::assertSame(1, $page->rev, 'no new revision');
        self::assertSame('Un rezumat.', $page->frontmatter['summary']);
        self::assertSame(['a', 'b'], $page->frontmatter['tags']);
    }

    /** The API's `note` is the revision's note; with a visibility change it follows `visibility: …` (D16) */
    public function testAMetaChangeCarriesTheCallersNote(): void
    {
        $this->api('owner', ['meta' => ['tags' => ['a']], 'base_rev' => 1, 'note' => '  Etichete   noi ']);
        $this->api('owner', ['meta' => ['visibility' => 'unlisted'], 'base_rev' => 2, 'note' => 'pentru colegi', 'acknowledge' => true]);
        $this->api('owner', ['meta' => ['tags' => ['b']], 'base_rev' => 3]);

        $revlog = $this->storage()->read(self::PATH)->revlog;
        self::assertSame('Etichete noi', $revlog[1]['note']);
        self::assertSame('visibility: unlisted · pentru colegi', $revlog[2]['note']);
        self::assertSame('metadata', $revlog[3]['note']);
    }

    public function testGoingPublicNeedsAcknowledgementAndIsAudited(): void
    {
        $first = $this->api('owner', ['meta' => ['visibility' => 'public'], 'base_rev' => 1]);

        self::assertSame(409, $first->status);
        $payload = json_decode($first->body, true);
        self::assertSame('acknowledge_required', $payload['error']['code']);
        self::assertTrue($payload['preview']['pathLooksPersonal']);
        self::assertContains('patient.name', $payload['preview']['hiddenPatientFields']);
        self::assertSame('private', $this->storage()->read(self::PATH)->visibility);

        self::assertSame(200, $this->api('owner', ['meta' => ['visibility' => 'public'], 'base_rev' => 1, 'acknowledge' => true])->status);
        self::assertSame('public', $this->storage()->read(self::PATH)->visibility);
        self::assertStringContainsString('"action":"page.publish"', (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson'));
    }

    /** A report made unlisted is readable by anyone with its address: the same acknowledgement (D16, 2026-12-17) */
    public function testAReportGoingUnlistedNeedsAcknowledgementAndIsAudited(): void
    {
        $first = $this->api('owner', ['meta' => ['visibility' => 'unlisted'], 'base_rev' => 1]);

        self::assertSame(409, $first->status);
        self::assertSame('acknowledge_required', json_decode($first->body, true)['error']['code']);
        self::assertSame('private', $this->storage()->read(self::PATH)->visibility);

        self::assertSame(200, $this->api('owner', ['meta' => ['visibility' => 'unlisted'], 'base_rev' => 1, 'acknowledge' => true])->status);
        self::assertSame('unlisted', $this->storage()->read(self::PATH)->visibility);
        self::assertStringContainsString('"visibility":"unlisted"', (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson'));
    }

    /** An ordinary page (no report path, no patient block) still goes unlisted without the step */
    public function testAnOrdinaryPageGoesUnlistedWithoutAcknowledgement(): void
    {
        $this->storage()->create('wiki:notes', ['title' => 'Notes', 'visibility' => 'private'], 'body', 'owner');

        $response = $this->as('owner', 'PATCH', '/api/v1/pages/wiki:notes/meta', (string) json_encode(['meta' => ['visibility' => 'unlisted'], 'base_rev' => 1]));

        self::assertSame(200, $response->status);
        self::assertSame('unlisted', $this->storage()->read('wiki:notes')->visibility);
    }

    public function testTheBrowserFlowConfirmsBeforeMakingAReportUnlisted(): void
    {
        $confirm = $this->as('owner', 'POST', '/' . self::PATH . '/visibility', 'visibility=unlisted&base_rev=1');
        self::assertSame(200, $confirm->status);
        self::assertStringContainsString('data-ack-unlisted', $confirm->body);
        self::assertStringContainsString(htmlspecialchars(t('vis.err_ack_unlisted'), ENT_QUOTES), $confirm->body);
        self::assertSame('private', $this->storage()->read(self::PATH)->visibility);

        $done = $this->as('owner', 'POST', '/' . self::PATH . '/visibility', 'visibility=unlisted&base_rev=1&acknowledge=1');
        self::assertSame(302, $done->status);
        self::assertSame('unlisted', $this->storage()->read(self::PATH)->visibility);
    }

    /** POST and PUT can carry `visibility` too: a patient page is held there as on PATCH meta (D16, 2026-12-17) */
    public function testTheApisCreateAndSaveHoldAPatientPageForTheAcknowledgement(): void
    {
        $path = 'reports:mri:mioveni:260924-other-subject';
        $meta = ['title' => 'RM', 'visibility' => 'unlisted', 'patient' => ['name' => 'OTHER SUBJECT']];

        $held = $this->as('owner', 'POST', '/api/v1/pages', (string) json_encode(['path' => $path, 'meta' => $meta, 'body' => 'b']));
        self::assertSame(409, $held->status);
        self::assertSame('acknowledge_required', json_decode($held->body, true)['error']['code']);
        self::assertSame(201, $this->as('owner', 'POST', '/api/v1/pages', (string) json_encode(['path' => $path, 'meta' => $meta, 'body' => 'b', 'acknowledge' => true]))->status);

        $put = ['meta' => ['title' => 'RM', 'visibility' => 'public', 'patient' => ['name' => 'TEST SUBJECT', 'born' => 1970]], 'body' => 'body', 'base_rev' => 1];
        self::assertSame(409, $this->as('owner', 'PUT', '/api/v1/pages/' . self::PATH, (string) json_encode($put))->status);
        self::assertSame('private', $this->storage()->read(self::PATH)->visibility);
        self::assertSame(200, $this->as('owner', 'PUT', '/api/v1/pages/' . self::PATH, (string) json_encode($put + ['acknowledge' => true]))->status);
        self::assertSame('public', $this->storage()->read(self::PATH)->visibility);
        self::assertSame(2, substr_count((string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson'), '"page.publish"'));
    }

    public function testSignedReportsAreRefusedAndNonWritersGet404(): void
    {
        $this->storage()->sign(self::PATH, 'owner', []);

        $signed = $this->api('owner', ['meta' => ['visibility' => 'unlisted'], 'base_rev' => 1]);
        self::assertSame(409, $signed->status);
        self::assertSame('signed', json_decode($signed->body, true)['error']['code']);
        self::assertSame(404, $this->api('ana', ['meta' => ['visibility' => 'unlisted'], 'base_rev' => 1])->status);
        self::assertSame('signed', $this->storage()->read(self::PATH)->status);
    }

    public function testTheBrowserFlowConfirmsBeforePublishing(): void
    {
        $confirm = $this->as('owner', 'POST', '/' . self::PATH . '/visibility', 'visibility=public&base_rev=1');
        self::assertSame(200, $confirm->status);
        self::assertStringContainsString(t('vis.personal_path'), htmlspecialchars_decode($confirm->body, ENT_QUOTES));
        self::assertStringContainsString('name="acknowledge"', $confirm->body);
        self::assertStringContainsString(htmlspecialchars(t('vis.err_ack'), ENT_QUOTES), $confirm->body);
        self::assertMatchesRegularExpression('/value="public" checked/', $confirm->body);
        self::assertSame('private', $this->storage()->read(self::PATH)->visibility);

        $done = $this->as('owner', 'POST', '/' . self::PATH . '/visibility', 'visibility=public&base_rev=1&acknowledge=1');
        self::assertSame(302, $done->status);
        self::assertSame('public', $this->storage()->read(self::PATH)->visibility);
    }

    public function testASignedReportsVisibilityScreenPointsAtDuplicating(): void
    {
        $this->storage()->sign(self::PATH, 'owner', []);

        $form = $this->as('owner', 'GET', '/' . self::PATH . '/visibility');

        self::assertStringContainsString('/new?from=', $form->body);
        self::assertStringNotContainsString('name="visibility"', $form->body);
    }

    private function storage(): FileTree
    {
        return new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']));
    }

    /** @param array<string, mixed> $body */
    private function api(string $username, array $body): Response
    {
        return $this->as($username, 'PATCH', '/api/v1/pages/' . self::PATH . '/meta', (string) json_encode($body));
    }

    private function as(string $username, string $method, string $path, string $body = ''): Response
    {
        $cookie = (new Session('test-secret', 'reporion', 3600, new FlatFileUserStore($this->dataRoot)))->issue($username);

        return Kernel::boot($this->config)->handle(new Request($method, $path, cookies: ['reporion' => $cookie], body: $body));
    }
}
