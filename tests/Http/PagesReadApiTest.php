<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Http;

use Reporion\Auth\FlatFileUserStore;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\Session;
use Reporion\Index\Sqlite;
use Reporion\Kernel;
use Reporion\Storage\FileTree;

/**
 * GET /api/v1/pages and GET /api/v1/pages/{path}.
 */
final class PagesReadApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        $s = new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']));
        $s->create('reports:mri:mioveni:a', ['title' => 'MR private', 'visibility' => 'private', 'modality' => ['MR'], 'site' => 'mioveni', 'patient' => ['name' => 'TEST PATIENT']], 'a', 'owner');
        $s->create('reports:ct:mioveni:b', ['title' => 'CT public', 'visibility' => 'public', 'modality' => ['CT'], 'site' => 'mioveni', 'patient' => ['name' => 'OTHER PATIENT']], 'b', 'owner');
        $s->create('reports:mrix:c', ['title' => 'Lookalike ns', 'visibility' => 'private'], 'c', 'owner');
        $s->create('docs:guide', ['title' => 'Guide', 'visibility' => 'public'], 'g', 'owner');
    }

    public function testAnonymousListsPublicPagesOnly(): void
    {
        $data = $this->json(null, '/api/v1/pages')['data'];

        $titles = array_column($data, 'title');
        sort($titles);
        self::assertSame(['CT public', 'Guide'], $titles);
    }

    public function testFiltersAndPaging(): void
    {
        self::assertSame(['MR private'], array_column($this->json('owner', '/api/v1/pages', ['modality' => 'MR'])['data'], 'title'));
        self::assertSame(['MR private'], array_column($this->json('owner', '/api/v1/pages', ['ns' => 'reports:mri'])['data'], 'title'), 'ns covers sub-namespaces, not lookalike prefixes');
        self::assertCount(2, $this->json('owner', '/api/v1/pages', ['site' => 'mioveni'])['data']);

        $first = $this->json('owner', '/api/v1/pages', ['limit' => '3']);
        self::assertCount(3, $first['data']);
        self::assertSame(3, $first['page']['next']);
        $second = $this->json('owner', '/api/v1/pages', ['limit' => '3', 'offset' => '3']);
        self::assertCount(1, $second['data']);
        self::assertNull($second['page']['next']);
    }

    /** `fields=meta,body`: the listed pages' frontmatter and text, under the same listing predicate (invariant 6) */
    public function testFieldsAddTheListedPagesMetaAndBody(): void
    {
        $plain = $this->json('owner', '/api/v1/pages', ['ns' => 'reports:mri'])['data'][0];
        self::assertArrayNotHasKey('meta', $plain);
        self::assertArrayNotHasKey('body', $plain);

        $owner = $this->json('owner', '/api/v1/pages', ['ns' => 'reports', 'fields' => 'meta,body,html']);
        $byPath = array_column($owner['data'], null, 'path');
        self::assertSame('TEST PATIENT', $byPath['reports:mri:mioveni:a']['meta']['patient']['name']);
        self::assertSame("a\n", $byPath['reports:mri:mioveni:a']['body']);
        self::assertArrayNotHasKey('html', $byPath['reports:mri:mioveni:a'], 'only meta and body');

        $anonymous = $this->json(null, '/api/v1/pages', ['fields' => 'meta,body']);
        self::assertContains('reports:ct:mioveni:b', array_column($anonymous['data'], 'path'));
        self::assertNotContains('reports:mri:mioveni:a', array_column($anonymous['data'], 'path'), 'a private page is not listed');
        $public = array_column($anonymous['data'], null, 'path')['reports:ct:mioveni:b'];
        self::assertArrayNotHasKey('patient', $public['meta'], 'no patient block for an anonymous caller');
        self::assertSame("b\n", $public['body']);

        self::assertSame(['body'], array_values(array_diff(array_keys($this->json('owner', '/api/v1/pages', ['ns' => 'docs', 'fields' => 'body'])['data'][0]), array_keys($plain))));
    }

    public function testOnePageWithMetaBodyAndHtml(): void
    {
        $page = $this->json('owner', '/api/v1/pages/reports:mri:mioveni:a');

        self::assertSame('MR private', $page['meta']['title']);
        self::assertSame('TEST PATIENT', $page['meta']['patient']['name']);
        self::assertSame("a\n", $page['body']);
        self::assertSame("<p>a</p>\n", $page['html']);
        self::assertArrayNotHasKey('html', $this->json('owner', '/api/v1/pages/reports:mri:mioveni:a', ['render' => '0']));
    }

    public function testAnonymousGets404ForPrivateAndNoPatientBlockForPublic(): void
    {
        self::assertSame(404, $this->request(null, '/api/v1/pages/reports:mri:mioveni:a')->status);

        $public = $this->json(null, '/api/v1/pages/reports:ct:mioveni:b');
        self::assertArrayNotHasKey('patient', $public['meta']);
    }

    /** A report template's problems for the Create action (Support\TemplateLint): in the API for a signed-in caller, and as one notice in the page view */
    public function testATemplateCarriesItsLintForASignedInCaller(): void
    {
        $s = new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']));
        $s->create('templates:ct:cap', ['visibility' => 'public'], "# Cap\n\n## CT Cerebral\n\nSistem ventricular [normal / modificări] — simetric.\n", 'owner');
        $s->create('templates:ct:clean', ['visibility' => 'public'], "# Cap\n\n## CT Cerebral\n\n[Sistem ventricular normal. / Sistem ventricular dilatat.]\n", 'owner');

        $lint = $this->json('owner', '/api/v1/pages/templates:ct:cap', ['render' => '0'])['lint'];
        self::assertSame(['dash', 'vague'], array_column($lint, 'code'));
        self::assertSame(5, $lint[0]['line']);
        self::assertStringContainsString('a dash', $lint[0]['message']);
        self::assertSame([], $this->json('owner', '/api/v1/pages/templates:ct:clean', ['render' => '0'])['lint']);
        self::assertArrayNotHasKey('lint', $this->json(null, '/api/v1/pages/templates:ct:cap', ['render' => '0']), 'not for an anonymous reader');
        self::assertArrayNotHasKey('lint', $this->json('owner', '/api/v1/pages/docs:guide', ['render' => '0']), 'not for other pages');

        self::assertStringContainsString('This template has 2 problem(s)', $this->request('owner', '/templates:ct:cap')->body);
        self::assertStringNotContainsString('This template has', $this->request(null, '/templates:ct:cap')->body);
    }

    /** @param array<string, string> $query */
    private function request(?string $username, string $path, array $query = []): Response
    {
        $cookies = $username === null ? [] : ['reporion' => (new Session('test-secret', 'reporion', 3600, new FlatFileUserStore($this->dataRoot)))->issue($username)];

        return Kernel::boot($this->config)->handle(new Request('GET', $path, query: $query, cookies: $cookies));
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function json(?string $username, string $path, array $query = []): array
    {
        $response = $this->request($username, $path, $query);
        self::assertSame(200, $response->status, $path);

        return json_decode($response->body, true);
    }
}
