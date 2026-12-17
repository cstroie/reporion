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
use Reporion\Kernel;

/**
 * GET/POST /{path}/edit, end to end through the real Kernel
 * (Controller\EditorController): the write UI gap this closes.
 */
final class EditorTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        $this->createPage('reports:mri:mioveni:a', 'private', 'v1 title', 'v1 body');
    }

    public function testOwnerSeesTheRawDocumentInTheTextareaInRawMode(): void
    {
        $response = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit', ['raw' => '1']);

        self::assertSame(200, $response->status);
        self::assertStringContainsString('v1 title', $response->body);
        self::assertStringContainsString('v1 body', $response->body);
        self::assertStringContainsString('name="base_rev" value="1"', $response->body);
        self::assertStringContainsString('<textarea class="wk-ta wk-mono" name="document"', $response->body);
    }

    public function testOwnerSeesTheDetailsPanelByDefault(): void
    {
        $response = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('id="editor-details"', $response->body);
        self::assertStringContainsString('value="v1 title"', $response->body);
        self::assertStringContainsString('<textarea class="wk-ta wk-mono" name="body"', $response->body);
        self::assertStringNotContainsString('<textarea class="wk-ta wk-mono" name="document"', $response->body);
        self::assertStringContainsString('v1 body', $response->body, 'the body textarea holds only the body');
    }

    public function testEditorShowsNoInertOrFakeControls(): void
    {
        $response = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit');

        // No CDN on a VPN-only instance (D12); the preview is the server's renderer, no second parser (D17 amended 2026-10-15)
        self::assertStringNotContainsString('cdn.jsdelivr.net', $response->body);
        self::assertStringNotContainsString('marked.js', $response->body);
        self::assertStringNotContainsString('markdown-preview.js', $response->body);
        self::assertStringContainsString('/assets/js/render-client.js', $response->body);
        self::assertStringContainsString('/assets/js/editor-sync.js', $response->body);
        // D15: no AI rail while no provider is configured
        // (the rail itself stays for the local Tools; only the assistant's actions and script go)
        self::assertStringNotContainsString('data-ai-action', $response->body);
        self::assertStringNotContainsString('js/editor-ai.js', $response->body);
        // Nothing reads this; "sign on save" would claim a signature that never happens
        self::assertStringNotContainsString('name="sign"', $response->body);
    }

    /**
     * "Minor edit" (invariant 3's one exception, Storage\FileTree::saveMinor())
     * shows for an existing, unsigned page: nothing to squash into on a
     * page's first save (base_rev 0), and a signed revision's bytes can
     * never change under its signature (D3).
     */
    public function testMinorEditCheckboxShowsForAnExistingUnsignedPageOnly(): void
    {
        $response = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit');
        self::assertStringContainsString('name="minor"', $response->body);

        $index = new \Reporion\Index\Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations');
        (new \Reporion\Storage\FileTree($this->dataRoot, $index))->sign('reports:mri:mioveni:a', 'owner', []);
        $signedResponse = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit');
        self::assertStringNotContainsString('name="minor"', $signedResponse->body);
    }

    /**
     * The editor is full-bleed (design/mockup/WikiEditor.dc.html): no page
     * header and no tab row. Cancel in the save bar goes back to the
     * report, and a crumbs line carries the path, the revision it will
     * write, and the island's save status.
     */
    public function testTheEditorHasNoPageTabsAndCancelGoesBackToTheReport(): void
    {
        $response = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit');

        self::assertStringNotContainsString('wk-pagetabs', $response->body);
        self::assertStringNotContainsString('wk-pagehead', $response->body);
        self::assertStringContainsString('<body class="wk wk-read wk-editing', $response->body);
        self::assertStringContainsString('<main class="wk-panes" data-pad="edit">', $response->body);
        self::assertMatchesRegularExpression('#<div class="wk-savebar">.*<a class="btn btn-secondary" href="/reports:mri:mioveni:a"><i class="ph ph-x" aria-hidden="true"></i>' . preg_quote(t('editor.cancel'), '#') . '</a>#s', $response->body);
        preg_match('#<div class="wk-crumbs wk-mono wk-edit-crumbs">.*?\n</div>#s', $response->body, $m);
        self::assertNotEmpty($m);
        self::assertStringContainsString('<b>reports:mri:mioveni:a</b>', $m[0]);
        self::assertStringContainsString(t('editor.rev_next', [1, 2]), $m[0]);
        self::assertStringContainsString('id="editor-status"', $m[0]);
        self::assertStringContainsString('href="/reports:mri:mioveni:a/edit?raw=1"', $m[0]);
        // Metadata, right of Raw edit: swaps the Details form in for the text; no Save of its own
        self::assertMatchesRegularExpression('#edit\?raw=1".*</a>\n<button type="button" class="btn btn-secondary btn-sm" id="editor-meta-toggle"#s', $m[0]);
        preg_match('#id="editor-details".*id="editor-body"#s', $response->body, $meta);
        self::assertNotEmpty($meta);
        self::assertStringNotContainsString('type="submit"', $meta[0], 'one Save, in the save bar, for text and metadata alike');

        $raw = $this->ownerRequest('GET', '/reports:mri:mioveni:a/edit?raw=1');
        self::assertStringNotContainsString('editor-meta-toggle', $raw->body, 'raw mode has no Metadata form');
    }

    /** A page not written yet opens the editor for a writer (decided 2026-09-27); nobody else learns anything */
    public function testAnUnknownPathOpensANewPageOnlyForAWriter(): void
    {
        self::assertSame(200, $this->ownerRequest('GET', '/reports:mri:mioveni:does-not-exist/edit')->status);
        self::assertSame(404, Kernel::boot($this->config)->handle(new Request('GET', '/reports:mri:mioveni:does-not-exist/edit'))->status, 'anonymous');
        self::assertSame(404, $this->ownerRequest('GET', '/reports:mri:/edit')->status, 'not a page path');
        $this->createViewer('ana', 'reports:mri');
        self::assertSame(404, $this->authenticatedGet('ana', '/reports:mri:mioveni:does-not-exist/edit')->status, 'a viewer cannot create');
        self::assertSame(404, $this->ownerSubmit('/reports:mri:mioveni:does-not-exist/edit', ['document' => 'x', 'base_rev' => 1])->status, 'only base_rev 0 creates');
    }

    public function testAnonymousCannotSeeTheEditForm(): void
    {
        $response = Kernel::boot($this->config)->handle(new Request('GET', '/reports:mri:mioveni:a/edit'));

        self::assertSame(404, $response->status);
    }

    public function testViewerWithGrantCannotSeeTheEditForm(): void
    {
        $this->createViewer('ana', 'reports:mri');

        $response = $this->authenticatedGet('ana', '/reports:mri:mioveni:a/edit');

        self::assertSame(404, $response->status);
    }

    public function testSavingANewDocumentWritesANewRevisionAndRedirects(): void
    {
        $document = "---\ntitle: v2\nvisibility: private\n---\n\nv2 body\n";

        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1, 'note' => 'correction'], ['raw' => '1']);

        self::assertSame(302, $response->status);
        self::assertSame('/reports:mri:mioveni:a', $response->headers['Location']);

        $followUp = $this->ownerRequest('GET', '/reports:mri:mioveni:a');
        self::assertStringContainsString('v2 body', $followUp->body);
    }

    /**
     * A report saved with no summary gets its conclusion's first sentence
     * (Support\ConclusionSummary); one that has a summary keeps it.
     */
    public function testSavingAReportWithoutASummaryTakesItFromTheConclusion(): void
    {
        $path = 'reports:mri:mioveni:260101-test-a';
        $this->storage()->create($path, ['title' => 'TEST', 'visibility' => 'private'], "draft\n", 'owner');
        $body = "## RM cerebral\n\n### Concluzii\n\nFără leziuni active. Control la 6 luni.\n";

        $this->ownerSubmit('/' . $path . '/edit', ['document' => "---\ntitle: TEST\nvisibility: private\n---\n\n" . $body, 'base_rev' => 1], ['raw' => '1']);
        self::assertSame('Fără leziuni active.', $this->storage()->read($path)->frontmatter['summary']);

        $this->ownerSubmit('/' . $path . '/edit', ['document' => "---\ntitle: TEST\nvisibility: private\nsummary: Scris de medic.\n---\n\n" . $body, 'base_rev' => 2], ['raw' => '1']);
        self::assertSame('Scris de medic.', $this->storage()->read($path)->frontmatter['summary']);
    }

    /**
     * Same CRLF bug as tests/Http/NewPageTest.php's: DocumentFormat::parse()
     * is shared by both controllers, so every real browser save through the
     * editor was hitting it too, not just page creation.
     * http_build_query() in the other tests here produces LF, which is why
     * the suite didn't catch this before: the raw body here keeps the CRLF.
     */
    public function testSavingWithCrlfLineEndingsFromABrowserSucceeds(): void
    {
        $document = "---\r\ntitle: v2\r\nvisibility: private\r\n---\r\n## v2";

        $response = Kernel::boot($this->config)->handle(new Request(
            'POST',
            '/reports:mri:mioveni:a/edit',
            query: ['raw' => '1'],
            cookies: ['reporion' => $this->issueCookie('owner')],
            body: 'document=' . rawurlencode($document) . '&base_rev=1',
        ));

        self::assertSame(302, $response->status, 'expected a redirect, not the form re-rendered with an error');
        self::assertSame('/reports:mri:mioveni:a', $response->headers['Location']);
    }

    public function testEditorWithGrantCanSaveInTheirNamespace(): void
    {
        $this->createEditor('mihai', 'reports:mri');
        $document = "---\ntitle: v2\nvisibility: private\n---\n\nv2 body\n";

        $response = $this->authenticatedSubmit('mihai', '/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(302, $response->status);
    }

    public function testEditorWithoutGrantCannotSave(): void
    {
        $this->createEditor('mihai', 'reports:ct');
        $document = "---\ntitle: v2\nvisibility: private\n---\n\nv2 body\n";

        $response = $this->authenticatedSubmit('mihai', '/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(404, $response->status);
    }

    public function testViewerWithGrantCannotSave(): void
    {
        $this->createViewer('ana', 'reports:mri');
        $document = "---\ntitle: v2\nvisibility: private\n---\n\nv2 body\n";

        $response = $this->authenticatedSubmit('ana', '/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(404, $response->status);
    }

    public function testAnonymousCannotSave(): void
    {
        $document = "---\ntitle: v2\nvisibility: private\n---\n\nv2 body\n";

        $response = Kernel::boot($this->config)->handle(new Request(
            'POST',
            '/reports:mri:mioveni:a/edit',
            query: ['raw' => '1'],
            body: http_build_query(['document' => $document, 'base_rev' => 1])
        ));

        self::assertSame(404, $response->status);

        // Anonymous denial must not have written anything either.
        $unchanged = $this->ownerRequest('GET', '/reports:mri:mioveni:a');
        self::assertStringContainsString('v1 body', $unchanged->body);
    }

    public function testMalformedDocumentReRendersWithAnErrorAndKeepsTheTypedText(): void
    {
        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['document' => "---\ntitle: x\n\nno frontmatter end at all", 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('no frontmatter end at all', $response->body, 'the invalid text must not be lost');

        $unchanged = $this->ownerRequest('GET', '/reports:mri:mioveni:a');
        self::assertStringContainsString('v1 body', $unchanged->body, 'a parse failure must not write anything');
    }

    public function testInvalidYamlFrontmatterReRendersWithAnErrorAndKeepsTheTypedText(): void
    {
        $document = "---\ntitle: [unterminated\n---\n\nbody\n";

        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('unterminated', $response->body);
    }

    public function testFrontmatterThatIsNotAMappingReRendersWithAnError(): void
    {
        $document = "---\n- just\n- a\n- list\n---\n\nbody\n";

        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('YAML mapping', $response->body);
    }

    /**
     * The no-JavaScript conflict path: the submitted text must not be
     * lost, and the server's actual current document must be shown for
     * comparison: without either, a stale save is just a silent no-op
     * from the editor's point of view.
     */
    public function testStaleBaseRevReRendersWithTheTypedTextAndTheCurrentServerDocument(): void
    {
        // Someone else's edit lands first.
        $this->ownerSubmit('/reports:mri:mioveni:a/edit', [
            'document' => "---\ntitle: v2\nvisibility: private\n---\n\nv2 server body\n",
            'base_rev' => 1,
        ], ['raw' => '1']);

        $stale = $this->ownerSubmit('/reports:mri:mioveni:a/edit', [
            'document' => "---\ntitle: my edit\nvisibility: private\n---\n\nmy typed body\n",
            'base_rev' => 1,
        ], ['raw' => '1']);

        self::assertSame(409, $stale->status);
        self::assertStringContainsString('"unsaved":true', $stale->body, 'the editor must not take the refused text for saved');
        self::assertStringContainsString('my typed body', $stale->body, 'the conflicting submission must not be lost');
        self::assertStringContainsString('v2 server body', $stale->body, 'the current server document must be shown for comparison');
        self::assertStringContainsString('name="base_rev" value="2"', $stale->body, 'a resubmit must target the now-current revision');

        // And the stale attempt must not have overwritten the real save.
        $unchanged = $this->ownerRequest('GET', '/reports:mri:mioveni:a');
        self::assertStringContainsString('v2 server body', $unchanged->body);
    }

    public function testCuratedSaveMergesFieldsAndKeepsWhatWasNotShown(): void
    {
        $index = new \Reporion\Index\Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 2) . '/migrations');
        (new \Reporion\Storage\FileTree($this->dataRoot, $index))->save('reports:mri:mioveni:a', ['title' => 'v1 title', 'visibility' => 'private', 'custom_key' => 'kept forever'], 'v1 body', 1, 'owner');

        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', [
            'body' => 'v2 body',
            'fm' => ['title' => 'v2 title'],
            'fm_shown' => ['title', 'tags', 'template', 'summary'],
            'base_rev' => 2,
        ]);

        self::assertSame(302, $response->status);
        $fm = $this->storage()->read('reports:mri:mioveni:a')->frontmatter;
        self::assertSame('v2 title', $fm['title']);
        self::assertSame('kept forever', $fm['custom_key'], 'a field the form never mentioned is untouched');
        self::assertArrayNotHasKey('tags', $fm, 'shown but empty: cleared');
        self::assertSame("v2 body\n", $this->storage()->read('reports:mri:mioveni:a')->body);
    }

    public function testABodyThatLooksLikeAWholeDocumentIsRefused(): void
    {
        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', [
            'body' => "---\ntitle: sneaky\n---\n\nbody",
            'fm' => ['title' => 'v1 title'],
            'fm_shown' => ['title'],
            'base_rev' => 1,
        ]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString(t('details.err_body_looks_like_document'), $response->body);
        self::assertSame("v1 body\n", $this->storage()->read('reports:mri:mioveni:a')->body, 'nothing was written');
    }

    public function testCuratedModeShowsVisibilityAccessionAndExtraFieldsReadOnly(): void
    {
        $path = 'reports:mri:mioveni:260927-test-report';
        $this->createPage($path, 'private', 'TEST Report', 'body');
        $index = new \Reporion\Index\Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 2) . '/migrations');
        (new \Reporion\Storage\FileTree($this->dataRoot, $index))->save($path, ['title' => 'TEST Report', 'visibility' => 'private', 'accession' => 'MV-MR-26-0001', 'weird_field' => 'x'], 'body', 1, 'owner');

        $response = $this->ownerRequest('GET', '/' . $path . '/edit');

        self::assertMatchesRegularExpression('/<input type="radio" name="visibility" value="private" checked>/', $response->body);
        self::assertStringContainsString('class="wk-vispick"', $response->body);
        self::assertStringContainsString('MV-MR-26-0001', $response->body);
        self::assertStringContainsString('weird_field', $response->body);
        self::assertStringContainsString(t('details.raw_link'), $response->body);
    }

    /**
     * Roadmap phase 26: each exam's template `checklist` in the rail, even
     * with no AI provider; the ticks never reach a form.
     */
    public function testTheRailListsEachExamsTemplateChecklist(): void
    {
        $storage = $this->storage();
        $storage->create('templates:mri:genunchi', ['title' => 'IRM Genunchi', 'visibility' => 'private', 'checklist' => ['# Menisci', 'Menisc medial | menisc medial']], "Genunchi.\n", 'owner');
        $storage->create('templates:mri:umar', ['title' => 'IRM Umăr', 'visibility' => 'private', 'checklist' => "Coafa rotatorilor | supraspinos\n"], "Umăr.\n", 'owner');
        $path = 'reports:mri:mioveni:260927-test-unu';
        $storage->create($path, [
            'title' => 'TEST Patient Unu', 'visibility' => 'private',
            'exams' => [['title' => 'IRM genunchi', 'template' => 'templates:mri:genunchi'], ['title' => 'IRM umăr', 'template' => 'templates:mri:umar'], ['title' => 'IRM cot']],
        ], "# TEST Patient Unu\n\n## IRM genunchi\n\n## IRM umăr\n\n## IRM cot\n", 'owner');

        $body = $this->ownerRequest('GET', '/' . $path . '/edit')->body;

        self::assertStringContainsString('id="editor-checklist"', $body);
        self::assertStringContainsString('data-exam="0"', $body);
        self::assertStringContainsString('data-exam="1"', $body);
        self::assertStringNotContainsString('data-exam="2"', $body, 'an exam without a template has no list');
        self::assertStringContainsString('Menisc medial', $body);
        self::assertStringContainsString('Coafa rotatorilor', $body);
        self::assertStringContainsString('js/editor-checklist.js', $body);
        self::assertStringNotContainsString('name="check', $body, 'ticks are never posted');
        self::assertStringNotContainsString('id="ai-dialog"', $body, 'no AI without a provider');
    }

    public function testNoChecklistWithoutATemplateOrOutsideTemplates(): void
    {
        $storage = $this->storage();
        $storage->create('reports:mri:mioveni:not-a-template', ['title' => 'X', 'visibility' => 'private', 'checklist' => ['Secret item']], "x\n", 'owner');
        $path = 'reports:mri:mioveni:260927-test-doi';
        $storage->create($path, ['title' => 'TEST Patient Doi', 'visibility' => 'private', 'template' => 'reports:mri:mioveni:not-a-template'], "x\n", 'owner');

        foreach (['/reports:mri:mioveni:a/edit', '/' . $path . '/edit'] as $url) {
            $body = $this->ownerRequest('GET', $url)->body;
            self::assertStringNotContainsString('editor-checklist', $body, $url);
            self::assertStringNotContainsString('Secret item', $body, $url);
        }
    }

    private function storage(): \Reporion\Storage\FileTree
    {
        return new \Reporion\Storage\FileTree($this->dataRoot, new \Reporion\Index\Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 2) . '/migrations'));
    }

    public function testAnExamAddedInTheEditorGetsItsAccessionOnSave(): void
    {
        $this->config['sites'] = ['mioveni' => ['name' => 'Spital Test', 'accession_code' => 'MV']];
        $path = 'reports:mri:mioveni:260927-test-unu';
        $single = "---\ntitle: 'TEST Patient Unu'\nvisibility: private\nmodality: [MR]\nsite: mioveni\nstudy_date: '2026-09-27'\naccession: MV-MR-26-0005\npatient:\n  name: 'TEST Patient Unu'\n---\n\n";
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        $this->ownerSubmit('/' . $path . '/edit', ['document' => $single . "# TEST Patient Unu\n\n## IRM cerebral\n", 'base_rev' => 1], ['raw' => '1']);

        // What the editor posts after its first Add exam: exams listed, no numbers
        $multi = str_replace("accession: MV-MR-26-0005\n", "accession: MV-MR-26-0005\nexams:\n  -\n    title: 'IRM cerebral'\n  -\n    title: 'IRM coloană cervicală'\n", $single)
            . "# TEST Patient Unu\n\n## IRM cerebral\n\n### Concluzii\n\n## IRM coloană cervicală\n\n### Concluzii\n";
        self::assertSame(302, $this->ownerSubmit('/' . $path . '/edit', ['document' => $multi, 'base_rev' => 2], ['raw' => '1'])->status);

        $fm = (new \Reporion\Storage\FileTree($this->dataRoot, new \Reporion\Index\Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 2) . '/migrations')))->read($path)->frontmatter;
        self::assertArrayNotHasKey('accession', $fm, 'numbers are the exams\' own: no copy at the top level');
        self::assertSame(['MV-MR-26-0005', 'MV-MR-26-0006'], array_column($fm['exams'], 'accession'), 'the new exam numbered after what is on disk');
    }

    public function testAnUnquotedStudyDateStillNumbersANewExam(): void
    {
        $this->config['sites'] = ['mioveni' => ['name' => 'Spital Test', 'accession_code' => 'MV']];
        $path = 'reports:mri:mioveni:260927-test-doi';
        $this->createPage($path, 'private', 'TEST Patient Doi', 'x');
        // As typed by hand: YAML reads an unquoted date as a timestamp
        $document = "---\ntitle: 'TEST Patient Doi'\nvisibility: private\nmodality: [MR]\nsite: mioveni\nstudy_date: 2026-09-27\nexams:\n  -\n    title: A\n  -\n    title: B\n---\n\n## A\n\n## B\n";
        self::assertSame(302, $this->ownerSubmit('/' . $path . '/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1'])->status);

        $fm = (new \Reporion\Storage\FileTree($this->dataRoot, new \Reporion\Index\Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 2) . '/migrations')))->read($path)->frontmatter;
        self::assertSame(['MV-MR-26-0001', 'MV-MR-26-0002'], array_column($fm['exams'], 'accession'));
    }

    public function testEditLinkAppearsOnThePageViewForACallerWhoCanWrite(): void
    {
        $response = $this->ownerRequest('GET', '/reports:mri:mioveni:a');

        self::assertStringContainsString('/reports:mri:mioveni:a/edit', $response->body);
    }

    public function testEditLinkIsAbsentForAViewer(): void
    {
        $this->createViewer('ana', 'reports:mri');

        $response = $this->authenticatedGet('ana', '/reports:mri:mioveni:a');

        self::assertStringNotContainsString('/reports:mri:mioveni:a/edit', $response->body);
    }

    private function createEditor(string $username, string $namespace): void
    {
        (new FlatFileUserStore($this->dataRoot))->create(
            $username,
            password_hash('x', PASSWORD_ARGON2ID),
            false,
            [new Grant($namespace, GrantRole::Editor)]
        );
        if (str_starts_with($namespace, 'reports')) {
            $this->makeRadiologist($username); // patient pages are a radiologist's (D47)
        }
    }

    private function createViewer(string $username, string $namespace): void
    {
        (new FlatFileUserStore($this->dataRoot))->create(
            $username,
            password_hash('x', PASSWORD_ARGON2ID),
            false,
            [new Grant($namespace, GrantRole::Viewer)]
        );
    }

    /** @param array<string, string> $query */
    public function testTheMetadataViewChangesVisibilityWithTheSave(): void
    {
        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['body' => 'v1 body', 'base_rev' => 1, 'visibility' => 'unlisted']);

        self::assertSame(302, $response->status);
        self::assertSame('unlisted', $this->pageVisibility('reports:mri:mioveni:a'));
    }

    public function testPublicFromTheMetadataViewNeedsTheAcknowledgement(): void
    {
        $refused = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['body' => 'v2 body', 'base_rev' => 1, 'visibility' => 'public']);

        self::assertSame(422, $refused->status);
        self::assertStringContainsString('data-open="visibility"', $refused->body);
        self::assertStringContainsString('name="acknowledge"', $refused->body);
        self::assertMatchesRegularExpression('/value="public" checked/', $refused->body);
        self::assertStringContainsString('v2 body', $refused->body, 'the text being edited is kept');
        self::assertSame('private', $this->pageVisibility('reports:mri:mioveni:a'));

        $done = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['body' => 'v2 body', 'base_rev' => 1, 'visibility' => 'public', 'acknowledge' => '1']);

        self::assertSame(302, $done->status);
        self::assertSame('public', $this->pageVisibility('reports:mri:mioveni:a'));
        self::assertStringContainsString('"action":"page.publish"', (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson'));
    }

    /** A report (path or patient block) made unlisted asks for the same acknowledgement (D16, 2026-12-17) */
    public function testAReportGoingUnlistedFromTheMetadataViewNeedsTheAcknowledgement(): void
    {
        $path = 'reports:mri:mioveni:260101-test-subject';
        $this->createPage($path, 'private', 'TEST SUBJECT', 'v1 body');

        $refused = $this->ownerSubmit('/' . $path . '/edit', ['body' => 'v2 body', 'base_rev' => 1, 'visibility' => 'unlisted']);

        self::assertSame(422, $refused->status);
        self::assertStringContainsString('data-ack-unlisted', $refused->body);
        self::assertStringContainsString(htmlspecialchars(t('vis.err_ack_unlisted'), ENT_QUOTES), $refused->body);
        self::assertSame('private', $this->pageVisibility($path));

        $done = $this->ownerSubmit('/' . $path . '/edit', ['body' => 'v2 body', 'base_rev' => 1, 'visibility' => 'unlisted', 'acknowledge' => '1']);

        self::assertSame(302, $done->status);
        self::assertSame('unlisted', $this->pageVisibility($path));
        self::assertStringContainsString('"visibility":"unlisted"', (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson'));
    }

    public function testRawModeCannotMakeAPagePublic(): void
    {
        $document = "---\ntitle: v2\nvisibility: public\n---\n\nv2 body\n";

        $response = $this->ownerSubmit('/reports:mri:mioveni:a/edit', ['document' => $document, 'base_rev' => 1], ['raw' => '1']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString(htmlspecialchars(t('vis.err_raw_public'), ENT_QUOTES), $response->body);
        self::assertSame('private', $this->pageVisibility('reports:mri:mioveni:a'));
    }

    public function testTheMetadataViewHasACardPerExam(): void
    {
        $path = 'reports:mri:mioveni:260927-test-multi';
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        $this->storage()->save($path, ['title' => 'TEST Patient Unu', 'visibility' => 'private', 'site' => 'mioveni', 'exams' => [
            ['title' => 'IRM genunchi drept', 'modality' => 'MR', 'region' => ['msk'], 'study_date' => '2026-09-27T09:00:00+03:00', 'accession' => 'MV-MR-26-0001', 'protocol' => 'knee'],
            ['title' => 'IRM genunchi stâng', 'modality' => 'MR', 'region' => ['msk'], 'study_date' => '2026-09-27T09:30:00+03:00', 'accession' => 'MV-MR-26-0002'],
        ]], "# TEST Patient Unu\n\n## IRM genunchi drept\n\nA.\n\n## IRM genunchi stâng\n\nB.\n", 1, 'owner');

        $page = $this->ownerRequest('GET', '/' . $path . '/edit')->body;

        self::assertStringContainsString('name="body"', $page, 'the Metadata view, not raw mode, for a multi-exam report');
        self::assertSame(3, substr_count($page, '<section class="wk-examcard"'), 'two cards and the blank one Add exam copies');
        self::assertStringContainsString('data-exam-id="__new__"', $page);
        self::assertStringContainsString('name="fm[exams][1][title]" value="IRM genunchi stâng"', $page);
        self::assertStringContainsString('MV-MR-26-0002', $page);
        self::assertStringContainsString('template data-exam-blank', $page);
    }

    public function testCardsReorderEditAndRemoveExams(): void
    {
        $path = 'reports:mri:mioveni:260927-test-multi';
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        // The current format: the report's modality and day, each exam's time, region and template
        $this->storage()->save($path, ['title' => 'TEST Patient Unu', 'visibility' => 'private', 'site' => 'mioveni', 'modality' => ['MR'], 'study_date' => '2026-09-27', 'exams' => [
            ['title' => 'A', 'time' => '09:00', 'region' => ['msk'], 'template' => 'templates:mri:a', 'accession' => 'MV-MR-26-0001', 'field_strength' => '3T'],
            ['title' => 'B', 'time' => '09:30', 'region' => ['msk'], 'template' => 'templates:mri:b', 'accession' => 'MV-MR-26-0002'],
            ['title' => 'C', 'time' => '10:00', 'region' => ['spine'], 'template' => 'templates:mri:c', 'accession' => 'MV-MR-26-0003'],
        ]], "# N\n\n## A\n\n## B\n\n## C\n", 1, 'owner');
        $card = static fn (string $title, string $region, string $time, string $template): array => ['title' => $title, 'region' => [$region], 'time' => $time, 'template' => $template];
        $shown = static fn (string $id): array => array_map(static fn (string $k): string => 'exams.' . $id . '.' . $k, ['title', 'time', 'region', 'protocol', 'template']);

        $response = $this->ownerSubmit('/' . $path . '/edit', [
            'body' => "# N\n\n## C\n\n## A bis\n", 'base_rev' => 2,
            'fm' => ['exam_order' => ['2', '0'], 'exams' => ['2' => $card('C', 'spine', '10:00', 'templates:mri:c'), '0' => $card('A bis', 'neuro', '9:05', 'templates:mri:a')]],
            'fm_shown' => ['exam_order', ...$shown('2'), ...$shown('0')],
        ]);

        self::assertSame(302, $response->status);
        $fm = $this->storage()->read($path)->frontmatter;
        self::assertSame(['C', 'A bis'], array_column($fm['exams'], 'title'), 'in the posted order, B removed');
        self::assertSame(['MV-MR-26-0003', 'MV-MR-26-0001'], array_column($fm['exams'], 'accession'), 'each keeps its number');
        self::assertSame(['10:00', '09:05'], array_column($fm['exams'], 'time'), 'a time is H:i');
        self::assertSame(['templates:mri:c', 'templates:mri:a'], array_column($fm['exams'], 'template'), 'each exam keeps its own template');
        self::assertSame('3T', $fm['exams'][1]['field_strength'], 'a field the card does not show is kept');
        self::assertSame(['MR'], $fm['modality'], 'the report\'s modality is not on the cards');
        self::assertSame('2026-09-27', (string) $fm['study_date']);
        self::assertSame(['spine', 'neuro'], \Reporion\Support\Exams::regions($fm));
        self::assertSame('C + A bis', \Reporion\Support\Exams::title($fm));
        foreach (['exam_title', 'region', 'accession', 'template'] as $copy) {
            self::assertArrayNotHasKey($copy, $fm, $copy . ' is never copied to the top level');
        }
    }

    public function testTheMetadataViewShowsAReportSectionAndEachExamItsOwnFields(): void
    {
        $path = 'reports:mri:mioveni:260927-test-form';
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        $this->storage()->save($path, ['visibility' => 'private', 'site' => 'mioveni', 'modality' => ['MR'], 'study_date' => '2026-09-27', 'patient' => ['name' => 'TEST Patient Unu'],
            'exams' => [['title' => 'A', 'time' => '09:00', 'template' => 'templates:mri:a'], ['title' => 'B', 'time' => '09:40']]], "# N\n\n## A\n\n## B\n", 1, 'owner');

        $page = $this->ownerRequest('GET', '/' . $path . '/edit')->body;
        $report = substr($page, (int) strpos($page, 'id="details-report-h"'), (int) strpos($page, 'id="details-patient-h"') - (int) strpos($page, 'id="details-report-h"'));

        foreach (['fm[site]', 'fm[modality]', 'fm[study_date]', 'fm[device]'] as $name) {
            self::assertStringContainsString('name="' . $name . '"', $report, $name . ' in the Report section');
        }
        self::assertStringNotContainsString('name="fm[title]"', $report, 'the page\'s own fields stay above');
        self::assertStringContainsString('name="fm[exams][1][time]" value="09:40"', $page);
        self::assertStringContainsString('<input class="input" type="time" name="fm[exams][0][time]" value="09:00">', $page, 'a time input');
        self::assertDoesNotMatchRegularExpression('/name="fm\[exams\]\[\d+\]\[(modality|device|study_date)\]"/', $page, 'no shared field on a card');
        self::assertMatchesRegularExpression('/name="fm\[exams\]\[1\]\[template\]"><option value="" selected>No template<\/option>/', $page);
        self::assertStringContainsString(htmlspecialchars(t('details.exam_no_template'), ENT_QUOTES), $page, 'exam B is told it has no template');
        self::assertStringContainsString('"examTemplates":["templates:mri:a",""]', $page, 'each exam\'s template, for the toolbar\'s picker');
        self::assertMatchesRegularExpression('/data-exam-id="__new__".*name="fm\[exams\]\[__new__\]\[template\]"><option value="" selected>No template/s', $page, 'a new card starts with no template');
    }

    public function testTheReportsSharedFieldsAreEditedOnTheReportNotOnAnExam(): void
    {
        $path = 'reports:mri:mioveni:260927-test-shared';
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        // An older multi-exam report: a modality, a day and a time on every exam
        $this->rewriteAsOlder($path, ['title' => 'TEST Patient Unu', 'visibility' => 'private', 'site' => 'mioveni', 'exams' => [
            ['title' => 'A', 'modality' => 'MR', 'study_date' => '2026-09-27T09:00:00+03:00', 'device' => 'mv-mr1', 'template' => 'templates:mri:a'],
            ['title' => 'B', 'modality' => 'MR', 'study_date' => '2026-09-27T09:40:00+03:00', 'device' => 'mv-mr1', 'template' => 'templates:mri:b'],
        ]], "# N\n\n## A\n\n## B\n");

        $page = $this->ownerRequest('GET', '/' . $path . '/edit')->body;
        self::assertStringContainsString('name="fm[study_date]" value="2026-09-27"', $page, 'the report\'s day, read from the older shape');
        self::assertStringNotContainsString('name="fm[exams][0][study_date]"', $page);
        self::assertStringNotContainsString('name="fm[exams][0][modality]"', $page);
        self::assertStringContainsString('name="fm[exams][1][time]" value="09:40"', $page, 'each exam\'s own time');

        $response = $this->ownerSubmit('/' . $path . '/edit', [
            'body' => "# N\n\n## A\n\n## B\n", 'base_rev' => 1,
            'fm' => ['study_date' => '2026-09-28', 'exam_order' => ['0', '1'], 'exams' => ['0' => ['title' => 'A', 'time' => '09:00', 'template' => 'templates:mri:a'], '1' => ['title' => 'B', 'time' => '09:40', 'template' => 'templates:mri:b']]],
            'fm_shown' => ['study_date', 'exam_order', 'exams.0.title', 'exams.0.time', 'exams.0.template', 'exams.1.title', 'exams.1.time', 'exams.1.template'],
        ]);

        self::assertSame(302, $response->status);
        $fm = $this->storage()->read($path)->frontmatter;
        self::assertSame('2026-09-28', (string) $fm['study_date']);
        self::assertSame(['MR'], $fm['modality'], 'lifted to the report on this save');
        self::assertSame('mv-mr1', $fm['device']);
        self::assertSame(['09:00', '09:40'], array_column($fm['exams'], 'time'));
        foreach ($fm['exams'] as $exam) {
            self::assertArrayNotHasKey('modality', $exam);
            self::assertArrayNotHasKey('study_date', $exam);
            self::assertArrayNotHasKey('device', $exam);
        }
    }

    public function testANewCardGetsItsAccessionOnSave(): void
    {
        $path = 'reports:mri:mioveni:260927-test-multi';
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        $this->storage()->save($path, ['title' => 'TEST Patient Unu', 'visibility' => 'private', 'site' => 'mioveni', 'exam_title' => 'A', 'modality' => ['MR'], 'study_date' => '2026-09-27', 'accession' => 'MV-MR-26-0007', 'protocol' => 'std'], "# N\n\n## A\n", 1, 'owner');
        $shown = static fn (string $id): array => array_map(static fn (string $k): string => 'exams.' . $id . '.' . $k, ['title', 'modality', 'region', 'study_date', 'device', 'protocol', 'template']);

        $this->ownerSubmit('/' . $path . '/edit', [
            'body' => "# N\n\n## A\n\n## B\n", 'base_rev' => 2,
            'fm' => ['exam_order' => ['0', 'n1'], 'exams' => [
                '0' => ['title' => 'A', 'modality' => 'MR', 'region' => ['msk'], 'study_date' => '2026-09-27', 'protocol' => ''],
                'n1' => ['title' => 'B', 'modality' => 'MR', 'region' => ['spine'], 'study_date' => '2026-09-27'],
            ]],
            'fm_shown' => ['exam_order', ...$shown('0'), ...$shown('n1')],
        ]);

        $fm = $this->storage()->read($path)->frontmatter;
        self::assertSame('MV-MR-26-0007', $fm['exams'][0]['accession']);
        self::assertNotSame($fm['exams'][0]['accession'], $fm['exams'][1]['accession']);
        self::assertMatchesRegularExpression('/^[A-Z]+-MR-26-\d{4}$/', (string) $fm['exams'][1]['accession'], 'the new exam numbered on save (D20)');
        self::assertArrayNotHasKey('protocol', $fm['exams'][0], 'cleared in its card, not refilled from the old top level');
        self::assertArrayNotHasKey('protocol', $fm);
    }

    public function testANewExamMovedFirstNeverTakesTheOldExamsNumber(): void
    {
        $path = 'reports:mri:mioveni:260927-test-multi';
        $this->createPage($path, 'private', 'TEST Patient Unu', 'x');
        $this->storage()->save($path, ['title' => 'TEST Patient Unu', 'visibility' => 'private', 'site' => 'mioveni', 'exam_title' => 'A', 'modality' => ['MR'], 'study_date' => '2026-09-27', 'accession' => 'MV-MR-26-0007'], "# N\n\n## A\n", 1, 'owner');
        $shown = static fn (string $id): array => array_map(static fn (string $k): string => 'exams.' . $id . '.' . $k, ['title', 'modality', 'region', 'study_date']);

        $this->ownerSubmit('/' . $path . '/edit', [
            'body' => "# N\n\n## B\n\n## A\n", 'base_rev' => 2,
            'fm' => ['exam_order' => ['n1', '0'], 'exams' => [
                'n1' => ['title' => 'B', 'modality' => 'MR', 'region' => ['spine'], 'study_date' => '2026-09-27'],
                '0' => ['title' => 'A', 'modality' => 'MR', 'region' => ['msk'], 'study_date' => '2026-09-27'],
            ]],
            'fm_shown' => ['exam_order', ...$shown('n1'), ...$shown('0')],
        ]);

        $fm = $this->storage()->read($path)->frontmatter;
        self::assertSame('MV-MR-26-0007', $fm['exams'][1]['accession'], 'A keeps its number');
        self::assertNotSame('MV-MR-26-0007', $fm['exams'][0]['accession'] ?? '', 'B gets a new one (D20)');
    }

    private function pageVisibility(string $path): string
    {
        $index = new \Reporion\Index\Sqlite($this->dataRoot . '/index.sqlite', \dirname(__DIR__, 2) . '/migrations');

        return (new \Reporion\Storage\FileTree($this->dataRoot, $index))->read($path)->visibility;
    }

    private function ownerRequest(string $method, string $path, array $query = []): Response
    {
        return $this->authenticatedGet('owner', $path, $method, $query);
    }

    /** @param array<string, string> $query */
    private function authenticatedGet(string $username, string $path, string $method = 'GET', array $query = []): Response
    {
        return Kernel::boot($this->config)->handle(new Request($method, $path, query: $query, cookies: ['reporion' => $this->issueCookie($username)]));
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $query
     */
    private function ownerSubmit(string $path, array $fields, array $query = []): Response
    {
        return $this->authenticatedSubmit('owner', $path, $fields, $query);
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $query
     */
    private function authenticatedSubmit(string $username, string $path, array $fields, array $query = []): Response
    {
        return Kernel::boot($this->config)->handle(new Request(
            'POST',
            $path,
            query: $query,
            cookies: ['reporion' => $this->issueCookie($username)],
            body: http_build_query($fields),
        ));
    }

    private function issueCookie(string $username): string
    {
        return (new Session(
            (string) $this->config['auth']['session_secret'],
            (string) $this->config['auth']['session_name'],
            (int) $this->config['auth']['session_lifetime'],
            new FlatFileUserStore($this->dataRoot),
        ))->issue($username);
    }
}
