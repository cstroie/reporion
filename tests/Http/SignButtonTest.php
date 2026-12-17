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
 * The page's Sign button: GET/POST /{path}/sign (Controller\SignController)
 * over the same Service\Signing as the API: a draft report the caller
 * may write, the reviewed revision only, required fields first.
 */
final class SignButtonTest extends HttpTestCase
{
    private const PATH = 'reports:mri:mioveni:260923-popescu-ana';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createOwner();
        $users = new FlatFileUserStore($this->dataRoot);
        $users->create('mihai', 'x', false, [new Grant('reports:mri', GrantRole::Editor)]);
        $users->create('ana', 'x', false, [new Grant('reports:mri', GrantRole::Viewer)]);
        $this->makeRadiologist('ana'); // a radiologist reading, not writing
        // Only a radiologist signs (D37, amended 2026-10-13), or sees a report at all (D47): 'dan'
        // holds the same grant but is not one; 'boss' is an owner who is not one
        $users->create('dan', 'x', false, [new Grant('reports:mri', GrantRole::Editor)]);
        $users->create('boss', 'x', true);
        $this->makeRadiologist('owner');
        $this->makeRadiologist('mihai');
    }

    /**
     * An owner who is not a radiologist sees the report but is not offered signing: the sign
     * screen and the POST are a 403: nothing is signed. An editor who is not one does not see the
     * report at all (D47): 404 everywhere, as for anyone without a grant.
     */
    public function testAnAccountThatIsNotARadiologistIsNotOfferedSigning(): void
    {
        $this->storage()->create(self::PATH, self::completeMeta(), 'Text.', 'owner');

        self::assertStringNotContainsString('href="/' . self::PATH . '/sign"', $this->as('boss', 'GET', '/' . self::PATH)->body);
        $form = $this->as('boss', 'GET', '/' . self::PATH . '/sign');
        self::assertSame(403, $form->status);
        self::assertStringContainsString(t('err.403.body'), $form->body);
        self::assertStringContainsString('href="/' . self::PATH . '"', $form->body, 'a way back to the report');

        $post = $this->as('boss', 'POST', '/' . self::PATH . '/sign', 'base_rev=1');
        self::assertSame(403, $post->status);
        self::assertSame('draft', $this->storage()->read(self::PATH)->status);

        self::assertSame(404, $this->as('dan', 'GET', '/' . self::PATH)->status);
        self::assertSame(404, $this->as('dan', 'GET', '/' . self::PATH . '/sign')->status);
        self::assertSame(404, $this->as('dan', 'POST', '/' . self::PATH . '/sign', 'base_rev=1')->status);
        self::assertSame('draft', $this->storage()->read(self::PATH)->status);
    }

    public function testADraftReportShowsTheButtonAndASignedOneDoesNot(): void
    {
        $this->storage()->create(self::PATH, self::completeMeta(), 'Text.', 'owner');

        self::assertStringContainsString('href="/' . self::PATH . '/sign"', $this->as('mihai', 'GET', '/' . self::PATH)->body);
        self::assertStringNotContainsString('/sign"', $this->as('ana', 'GET', '/' . self::PATH)->body, 'a viewer cannot sign');

        $this->storage()->sign(self::PATH, 'owner', []);
        self::assertStringNotContainsString('href="/' . self::PATH . '/sign"', $this->as('mihai', 'GET', '/' . self::PATH)->body);
    }

    public function testAnEditorSignsTheReviewedRevisionAsThemselves(): void
    {
        $this->storage()->create(self::PATH, self::completeMeta(), 'Text.', 'owner');

        $form = $this->as('mihai', 'GET', '/' . self::PATH . '/sign');
        self::assertSame(200, $form->status);
        self::assertStringContainsString('name="base_rev" value="1"', $form->body);

        $signed = $this->as('mihai', 'POST', '/' . self::PATH . '/sign', 'base_rev=1&parafa=+X123+');
        self::assertSame(302, $signed->status);
        self::assertSame('/' . self::PATH, $signed->headers['Location']);

        $record = $this->storage()->read(self::PATH);
        self::assertSame('signed', $record->status);
        self::assertSame(1, $record->rev, 'signing writes no revision');
        self::assertSame('mihai', $record->meta['signatures'][0]['by']);
        self::assertSame('X123', $record->meta['signatures'][0]['parafa']);

        $audit = (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson');
        self::assertStringContainsString('"page.sign"', $audit);
        self::assertStringNotContainsString('popescu', $audit, 'invariant 8: no patient path in the audit');
    }

    public function testTheSignScreenStartsWithTheStampCodeOfTheProfile(): void
    {
        $this->storage()->create(self::PATH, self::completeMeta(), 'Text.', 'owner');
        $users = new FlatFileUserStore($this->dataRoot);
        $users->save($users->find('mihai')->with(stamp: 'P-4471'));

        self::assertStringContainsString('name="parafa" value="P-4471"', $this->as('mihai', 'GET', '/' . self::PATH . '/sign')->body);
        self::assertStringContainsString('name="parafa" value=""', $this->as('owner', 'GET', '/' . self::PATH . '/sign')->body, 'an account with no stamp code starts empty');
    }

    public function testTheCheckBeforeSigningWarnsAndIsAuditedAsCounts(): void
    {
        $body = "## IRM genunchi stâng\n\n### Descriere\n\nGenunchi stâng: menisc fisurat.\n\n### Concluzii\n\nFisură meniscală dreaptă.\n";
        $this->storage()->create(self::PATH, self::completeMeta(), $body, 'owner');

        $form = $this->as('mihai', 'GET', '/' . self::PATH . '/sign')->body;
        self::assertStringContainsString('Check before signing', $form);
        self::assertStringContainsString('names the left side; the conclusion only the right', $form);
        self::assertStringContainsString('name="presign_ai"', $form);
        self::assertStringNotContainsString('data-presign hidden', $form, 'no presign prompt page: no assistant part');
        self::assertStringContainsString('<button class="btn btn-primary" type="submit" data-sign-submit>', $form, 'a warning never takes the button away');

        self::assertSame(302, $this->as('mihai', 'POST', '/' . self::PATH . '/sign', 'base_rev=1&presign_ai=2')->status);
        $audit = (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson');
        self::assertMatchesRegularExpression('/"page\.presign".*"rules":2.*"ai":2/', $audit);
        self::assertStringNotContainsString('Fisură', $audit, 'counts, never words');
    }

    public function testTheSummaryAndTagsPanelOffersTheRulesWhenThereIsNoAssistant(): void
    {
        $body = "## IRM genunchi\n\n### Concluzii\n\nFisura meniscala. BI-RADS 4a.\n";
        $this->storage()->create(self::PATH, self::completeMeta() + ['tags' => ['genunchi']], $body, 'owner');

        $form = $this->as('mihai', 'GET', '/' . self::PATH . '/sign')->body;
        self::assertStringContainsString('Summary and tags', $form);
        self::assertStringContainsString('value="genunchi"', $form, 'the report\'s own tags');
        self::assertStringContainsString('"aiSummary":false', $form);
        self::assertStringContainsString('"ruleSummary":"Fisura meniscala', $form, 'the conclusion\'s first sentence');
        self::assertStringContainsString('rads:birads-4a', $form);
        self::assertStringContainsString('js/presign-meta.js', $form);
    }

    public function testThePanelIsOfferedWhileRequiredFieldsAreMissingAndReloadsOnSave(): void
    {
        $this->storage()->create(self::PATH, ['title' => 'x', 'visibility' => 'private'], 'Text.', 'owner');

        $form = $this->as('mihai', 'GET', '/' . self::PATH . '/sign')->body;
        self::assertStringContainsString('Summary and tags', $form, 'a required summary is filled here');
        self::assertStringContainsString('"reload":true', $form);
        self::assertStringNotContainsString('/sign" method="post"', $form, 'still nothing to sign');
    }

    public function testARevisionSavedMeanwhileIsNotSigned(): void
    {
        $this->storage()->create(self::PATH, self::completeMeta(), 'Text.', 'owner');
        $this->storage()->save(self::PATH, self::completeMeta(), 'Text, amended.', 1, 'owner');

        $response = $this->as('mihai', 'POST', '/' . self::PATH . '/sign', 'base_rev=1');

        self::assertSame(409, $response->status);
        self::assertStringContainsString('name="base_rev" value="2"', $response->body);
        self::assertSame('draft', $this->storage()->read(self::PATH)->status);
    }

    public function testMissingRequiredFieldsAreListedAndNothingIsSigned(): void
    {
        $meta = self::completeMeta();
        unset($meta['indication']);
        $this->storage()->create(self::PATH, $meta, 'Text.', 'owner');

        $form = $this->as('owner', 'GET', '/' . self::PATH . '/sign');
        self::assertSame(200, $form->status);
        self::assertStringContainsString('Indication', $form->body);
        self::assertStringNotContainsString('/sign" method="post"', $form->body);

        self::assertSame(422, $this->as('owner', 'POST', '/' . self::PATH . '/sign', 'base_rev=1')->status);
        self::assertSame('draft', $this->storage()->read(self::PATH)->status);
    }

    public function testAMultiExamReportSignsOnceItsExamsAreWhole(): void
    {
        $meta = ['exams' => [['title' => 'IRM genunchi drept'], ['title' => 'IRM genunchi stâng']]] + self::completeMeta();
        $whole = "# Popescu Ana\n\n## IRM genunchi drept\n\nA.\n\n### Concluzii\n\nB.\n\n## IRM genunchi stâng\n\nC.\n\n### Concluzii\n\nD.\n";
        $this->storage()->create(self::PATH, $meta, str_replace("C.\n\n### Concluzii", 'C.', $whole), 'owner');

        $page = $this->as('owner', 'GET', '/' . self::PATH)->body;
        self::assertStringContainsString('<div class="wk-notice wk-notice-warn" role="alert"><i class="ph ph-warning" aria-hidden="true"></i><div>' . "\n" . 'Exam 2 has no conclusion', $page, 'said on the page');
        self::assertLessThan(strpos($page, '<div class="wk-docbody">'), strpos($page, 'Exam 2 has no conclusion'), 'above the report, not in its text');
        $form = $this->as('owner', 'GET', '/' . self::PATH . '/sign');
        self::assertStringContainsString('A conclusion (### Concluzii) in exam 2', $form->body);
        self::assertSame(422, $this->as('owner', 'POST', '/' . self::PATH . '/sign', 'base_rev=1')->status);

        $this->storage()->save(self::PATH, $meta, $whole, 1, 'owner');
        self::assertSame(302, $this->as('owner', 'POST', '/' . self::PATH . '/sign', 'base_rev=2')->status);
        self::assertSame('signed', $this->storage()->read(self::PATH)->status, 'one signature for the file');
    }

    public function testOnlyWritersAndOnlyReportsGet404Otherwise(): void
    {
        $this->storage()->create(self::PATH, self::completeMeta(), 'Text.', 'owner');
        $this->storage()->create('reports:mri:mioveni', ['title' => 'Mioveni', 'visibility' => 'private'], 'Site page.', 'owner');

        self::assertSame(404, $this->as('ana', 'GET', '/' . self::PATH . '/sign')->status);
        self::assertSame(404, $this->as('ana', 'POST', '/' . self::PATH . '/sign', 'base_rev=1')->status);
        self::assertSame(404, Kernel::boot($this->config)->handle(new Request('GET', '/' . self::PATH . '/sign'))->status);
        self::assertSame(404, $this->as('owner', 'GET', '/reports:mri:mioveni/sign')->status);
        self::assertSame('draft', $this->storage()->read(self::PATH)->status);
    }

    /** @return array<string, mixed> */
    private static function completeMeta(): array
    {
        return [
            'title' => 'Popescu Ana',
            'visibility' => 'private',
            'modality' => ['MR'],
            'region' => ['neuro'],
            'site' => 'mioveni',
            'study_date' => '2026-09-23',
            'summary' => 'Fara leziuni.',
            'indication' => 'Cefalee.',
            'patient' => ['name' => 'Popescu Ana'],
        ];
    }

    private function storage(): FileTree
    {
        return new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']));
    }

    private function as(string $username, string $method, string $path, string $body = ''): Response
    {
        $cookie = (new Session('test-secret', 'reporion', 3600, new FlatFileUserStore($this->dataRoot)))->issue($username);

        return Kernel::boot($this->config)->handle(new Request($method, $path, cookies: ['reporion' => $cookie], body: $body));
    }
}
