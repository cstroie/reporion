<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Plugin;

use Reporion\Auth\FlatFileUserStore;
use Reporion\Auth\Grant;
use Reporion\Auth\GrantRole;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Http\Session;
use Reporion\Index\Sqlite;
use Reporion\Kernel;
use Reporion\Storage\FileTree;
use Reporion\Plugin\Loader;
use Reporion\Tests\Http\HttpTestCase;
use Reporion\Tests\Support\CnpTest;


/**
 * "Start from a DICOM file" (plugins/dicom, GET|POST /x/dicom/file): the file
 * sent as the request body, kept under data/tmp/dicom until the guided form
 * has read it, and removed by that read. The files are built here (invariant
 * 10); names and CNPs are made up.
 */
final class DicomFileTest extends HttpTestCase
{
    private const UID = '1.2.826.0.1.3680043.2.1125.9.1';

    private string $cnp;

    protected function setUp(): void
    {
        parent::setUp();
        Loader::registerAutoload(\dirname(__DIR__, 2) . '/plugins', 'dicom');
        $this->cnp = CnpTest::make(2, '800115');
        $this->config['sites'] = [
            'mioveni' => ['name' => 'Spital Test', 'accession_code' => 'MV', 'devices' => ['MV-MR-01' => ['name' => 'Mioveni MR 1.5', 'pacs' => ['SIEMENS Aera / MRMV01']]]],
            'scuc' => ['name' => 'Alt Spital', 'accession_code' => 'SC', 'devices' => ['SC-MR-01' => ['name' => 'Alt MR', 'pacs' => ['SIEMENS Aera / MRSC01']]]],
        ];
        $this->config['plugins'] = ['enabled' => ['dicom'], 'settings' => ['dicom' => []]];
        $users = new FlatFileUserStore($this->dataRoot);
        $users->create('owner', password_hash('x', PASSWORD_ARGON2ID), true);
        $this->makeRadiologist('owner');
        $users->create('viewer', password_hash('x', PASSWORD_ARGON2ID), false, [new Grant('reports', GrantRole::Viewer)]);
    }

    private function dicom(string $sex = 'F', string $station = 'MRMV01', string $serial = ''): string
    {
        return DicomHeaderTest::file('1.2.840.10008.1.2.1',
            DicomHeaderTest::ex(0x0008, 0x0005, 'CS', 'ISO_IR 100')
            . DicomHeaderTest::ex(0x0008, 0x0020, 'DA', '20260928')
            . DicomHeaderTest::ex(0x0008, 0x0030, 'TM', '101500')
            . DicomHeaderTest::ex(0x0008, 0x0050, 'SH', 'MV26777')
            . DicomHeaderTest::ex(0x0008, 0x0060, 'CS', 'MR')
            . DicomHeaderTest::ex(0x0008, 0x0070, 'LO', 'SIEMENS')
            . DicomHeaderTest::ex(0x0008, 0x1010, 'SH', $station)
            . DicomHeaderTest::ex(0x0008, 0x1090, 'LO', 'Aera')
            . DicomHeaderTest::ex(0x0008, 0x1030, 'LO', 'IRM CEREBRAL NATIV')
            . ($serial !== '' ? DicomHeaderTest::ex(0x0018, 0x1000, 'LO', $serial) : '')
            . DicomHeaderTest::ex(0x0010, 0x0010, 'PN', 'IONESCU^MARIA')
            . DicomHeaderTest::ex(0x0010, 0x0020, 'LO', $this->cnp)
            . DicomHeaderTest::ex(0x0010, 0x0040, 'CS', $sex)
            . DicomHeaderTest::ex(0x0020, 0x000D, 'UI', self::UID)
            . DicomHeaderTest::ex(0x7FE0, 0x0010, 'OW', str_repeat('p', 64)));
    }

    private function send(?string $user, string $method, string $path, string $body = ''): Response
    {
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $params);
        $cookies = $user !== null ? ['reporion' => (new Session('test-secret', 'reporion', 3600, new FlatFileUserStore($this->dataRoot)))->issue($user)] : [];

        $response = Kernel::boot($this->config)->handle(new Request($method, $route, query: array_map('strval', $params), cookies: $cookies, body: $body));

        // A guided "Create" opens the editor; its first Save writes the report (2026-10-10)
        return $user !== null ? $this->savedIfOpened($response, $cookies['reporion']) : $response;
    }

    /** @return list<string> */
    private function stored(): array
    {
        return array_map('basename', glob($this->dataRoot . '/tmp/dicom/*') ?: []);
    }

    public function testTheFileIsKeptUntilTheFormReadsItAndThenRemoved(): void
    {
        $up = $this->send('owner', 'POST', '/x/dicom/file', $this->dicom());

        self::assertSame(201, $up->status);
        $url = (string) json_decode($up->body, true)['url'];
        self::assertMatchesRegularExpression('#^/new\?prefill=dicom-file&ref=[0-9a-f]{32}$#', $url);
        self::assertCount(1, $this->stored(), 'kept in data/tmp until used');
        self::assertStringNotContainsString('IONESCU', (string) file_get_contents($this->dataRoot . '/audit/' . date('Y-m') . '.ndjson'), 'no patient data in the audit trail');

        $form = $this->send('owner', 'GET', $url);

        self::assertSame(200, $form->status);
        foreach (['value="Ionescu Maria"', 'value="' . $this->cnp . '"', 'value="2026-09-28"', 'value="10:15"', 'value="Irm Cerebral Nativ"',
            'name="study_uid" value="' . self::UID . '"', 'name="pacs_accession" value="MV26777"'] as $needle) {
            self::assertStringContainsString($needle, $form->body);
        }
        self::assertSame([], $this->stored(), 'removed once read');

        $again = $this->send('owner', 'GET', $url);
        self::assertStringNotContainsString('IONESCU', $again->body, 'a file is used once');
    }

    public function testTheOwnersDebugPanelShowsWhatDicomHeaderReadsAndOnlyWhenSwitchedOn(): void
    {
        $off = $this->formFor($this->dicom());
        self::assertStringNotContainsString('wk-debug', $off, 'Admin → Settings → Debug is off by default');

        $this->config['debug'] = ['panels' => true];
        $on = $this->formFor($this->dicom());
        self::assertMatchesRegularExpression('#<details class="wk-debug">(?!.*\bopen\b).*dicom:header \(uploaded file\).*patient\.name\s+PatientName\s+filled\s+IONESCU#s', $on);
        self::assertMatchesRegularExpression('#StudyInstanceUID\s+filled\s+' . preg_quote(self::UID, '#') . '#', $on);
    }

    private function formFor(string $dicom): string
    {
        $url = (string) json_decode($this->send('owner', 'POST', '/x/dicom/file', $dicom)->body, true)['url'];

        return $this->send('owner', 'GET', $url)->body;
    }

    public function testAScannerAnOwnerLinkedToADeviceGivesTheSiteAndTheDevice(): void
    {
        $form = $this->formFor($this->dicom(station: 'MRSC01'));

        self::assertStringContainsString('<option value="scuc" selected>', $form);
        self::assertMatchesRegularExpression('#value="SC-MR-01" data-site="scuc"[^>]* selected#', $form);
        self::assertStringNotContainsString('<option value="mioveni" selected>', $form);
    }

    public function testAnInstitutionTextGivesTheSiteAndTheDeviceWhenNoScannerIsLinked(): void
    {
        $this->config['sites']['scuc']['devices']['SC-CT-01'] = ['name' => 'Alt CT', 'inst' => ['Somatom16']];
        $dicom = $this->dicom(station: 'UNKNOWN9');
        // InstitutionName (0008,0080) before the Manufacturer element
        $dicom = str_replace(DicomHeaderTest::ex(0x0008, 0x0070, 'LO', 'SIEMENS'), DicomHeaderTest::ex(0x0008, 0x0070, 'LO', 'SIEMENS') . DicomHeaderTest::ex(0x0008, 0x0080, 'LO', 'SPITAL TEST/Somatom16'), $dicom);

        $form = $this->formFor($dicom);

        self::assertStringContainsString('name="pacs_institution" value="SPITAL TEST/Somatom16"', $form);
        self::assertStringContainsString('<option value="scuc" selected>', $form);
        self::assertMatchesRegularExpression('#value="SC-CT-01" data-site="scuc"[^>]* selected#', $form);

        // Two sites claiming the text: the form decides
        $this->config['sites']['mioveni']['devices']['MV-CT-01'] = ['name' => 'Mioveni CT', 'inst' => ['somatom']];
        $two = $this->formFor($dicom);
        self::assertStringNotContainsString('<option value="scuc" selected>', $two);
        self::assertStringNotContainsString('<option value="mioveni" selected>', $two);
    }

    public function testAScannerNoSiteKnowsLeavesTheSiteToTheForm(): void
    {
        $form = $this->formFor($this->dicom(station: 'UNKNOWN9'));

        self::assertStringContainsString('value="Ionescu Maria"', $form);
        self::assertStringNotContainsString('<option value="scuc" selected>', $form);
        self::assertStringNotContainsString('<option value="mioveni" selected>', $form);
        self::assertDoesNotMatchRegularExpression('#value="[A-Z]{2}-MR-01" data-site="[a-z]+"[^>]* selected#', $form);
    }

    public function testTheSameScannerNameAtTwoSitesDoesNotPickOne(): void
    {
        $this->config['sites']['scuc']['devices']['SC-MR-02'] = ['name' => 'Alt MR 2', 'pacs' => ['SIEMENS Aera / MRMV01']];

        $form = $this->formFor($this->dicom(station: 'MRMV01'));

        self::assertStringNotContainsString('<option value="mioveni" selected>', $form);
        self::assertStringNotContainsString('<option value="scuc" selected>', $form);
    }

    public function testTheScannerIsKeptOnTheReportAndAnOwnerCanThenLinkIt(): void
    {
        $form = $this->formFor($this->dicom(station: 'NEWSCAN1'));
        self::assertStringContainsString('name="pacs_device" value="SIEMENS Aera / NEWSCAN1"', $form);

        $created = $this->send('owner', 'POST', '/new', http_build_query([
            'guided' => '1', 'action' => 'create', 'name' => 'IONESCU Maria', 'cnp' => $this->cnp, 'date' => '2026-09-28', 'time' => '10:15',
            'modality' => 'MR', 'site' => 'mioveni', 'regions' => ['neuro'], 'title' => 'IRM cerebral',
            'study_uid' => self::UID, 'pacs_accession' => 'MV26777', 'pacs_device' => "SIEMENS Aera / NEWSCAN1\x07",
        ]));
        self::assertSame(302, $created->status);
        $page = (new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret'])))->read('reports:mri:mioveni:260928-ionescu-maria');
        self::assertSame('SIEMENS Aera / NEWSCAN1', $page->frontmatter['pacs_device'], 'bounded text, no control characters');

        $tab = $this->send('owner', 'GET', '/x/dicom/study/' . $page->pid);
        self::assertStringContainsString('SIEMENS Aera / NEWSCAN1', $tab->body, "the PACS tab's Scanner box has a name to link");
        $linked = $this->send('owner', 'POST', '/x/dicom/device/' . $page->pid, http_build_query(['as' => 'new', 'code' => 'MV-MR-02', 'name' => 'Mioveni MR 3T']));
        self::assertSame(302, $linked->status);

        // From now on the same scanner's files give the site and the device
        $next = $this->formFor($this->dicom(station: 'NEWSCAN1'));
        self::assertMatchesRegularExpression('#value="MV-MR-02" data-site="mioveni"[^>]* selected#', $next);
    }

    public function testAnUnlinkedScannerIsSaidOnTheFormAndItsSerialRidesAlong(): void
    {
        $form = $this->formFor($this->dicom(station: 'NEWSCAN1', serial: '181840'));

        self::assertStringContainsString('name="pacs_device" value="SIEMENS Aera / NEWSCAN1 · SN 181840"', $form);
        self::assertStringNotContainsString('name="pacs_institution"', $form, 'a file without InstitutionName keeps none');
        self::assertStringContainsString('matched no site&#039;s devices', $form, 'no site known: every site was checked, the site is the user\'s to pick');
        self::assertStringNotContainsString('is not one of', $form);
        self::assertStringContainsString('adds a new one', $form, 'an owner is told the PACS tab can add the device');

        // A scanner that is linked says nothing
        self::assertStringNotContainsString('matched no site', $this->formFor($this->dicom(station: 'MRMV01')));
    }

    public function testLinkingKeepsTheSerialAndARenamedStationIsStillThatDevice(): void
    {
        $created = $this->send('owner', 'POST', '/new', http_build_query([
            'guided' => '1', 'action' => 'create', 'name' => 'IONESCU Maria', 'cnp' => $this->cnp, 'date' => '2026-09-28', 'time' => '10:15',
            'modality' => 'MR', 'site' => 'mioveni', 'regions' => ['neuro'], 'title' => 'IRM cerebral',
            'study_uid' => self::UID, 'pacs_accession' => 'MV26777', 'pacs_device' => 'SIEMENS Aera / NEWSCAN1 · SN 181840', 'pacs_institution' => "Medima Health Calarasi\x07",
        ]));
        self::assertSame(302, $created->status);
        $page = (new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret'])))->read('reports:mri:mioveni:260928-ionescu-maria');
        self::assertSame('SIEMENS Aera / NEWSCAN1 · SN 181840', $page->frontmatter['pacs_device']);
        self::assertSame('Medima Health Calarasi', $page->frontmatter['pacs_institution'], 'kept, bounded text');
        self::assertSame(self::UID, $page->frontmatter['exams'][0]['study_uid'], 'the report is linked to its study from the start');
        self::assertSame('MV26777', $page->frontmatter['exams'][0]['pacs_accession']);

        $this->send('owner', 'POST', '/x/dicom/device/' . $page->pid, http_build_query(['as' => 'new', 'code' => 'MV-MR-02', 'name' => 'Mioveni MR 3T']));

        // The same station, and the same serial under another station name
        self::assertMatchesRegularExpression('#value="MV-MR-02" data-site="mioveni"[^>]* selected#', $this->formFor($this->dicom(station: 'NEWSCAN1')));
        self::assertMatchesRegularExpression('#value="MV-MR-02" data-site="mioveni"[^>]* selected#', $this->formFor($this->dicom(station: 'RENAMED7', serial: '181840')));
        // Another serial under an unknown station is not it
        self::assertDoesNotMatchRegularExpression('#value="MV-MR-02" data-site="mioveni"[^>]* selected#', $this->formFor($this->dicom(station: 'RENAMED7', serial: '999')));
    }

    public function testTheBodyPartAndTheSeriesAreTheFallbackForTheExamTitleAndRegion(): void
    {
        $study = DicomHeaderTest::ex(0x0008, 0x1030, 'LO', 'IRM CEREBRAL NATIV');
        $bare = str_replace($study, DicomHeaderTest::ex(0x0008, 0x103E, 'LO', 'AAknee_scout') . DicomHeaderTest::ex(0x0018, 0x0015, 'CS', 'KNEE'), $this->dicom());
        $form = $this->formFor($bare);

        self::assertStringContainsString('value="Knee"', $form, 'the body part names the exam when nothing else does');
        self::assertMatchesRegularExpression('#value="msk" checked#', $form);

        // No body part: the series, its underscores read as spaces
        $series = $this->formFor(str_replace($study, DicomHeaderTest::ex(0x0008, 0x103E, 'LO', 'AAknee_scout'), $this->dicom()));
        self::assertStringContainsString('value="Aaknee Scout"', $series);
        self::assertDoesNotMatchRegularExpression('#value="[a-z-]+" checked#', $series);

        // The study description still wins
        self::assertStringContainsString('value="Irm Cerebral Nativ"', $this->formFor($this->dicom()));
    }

    public function testSomethingThatIsNotDicomIsRefusedAndNotKept(): void
    {
        $up = $this->send('owner', 'POST', '/x/dicom/file', str_repeat('x', 400));

        self::assertSame(422, $up->status);
        self::assertSame([], $this->stored());
        self::assertSame(422, $this->send('owner', 'POST', '/x/dicom/file', '')->status);
    }

    public function testOnlyCallersWhoCreateReportsSeeItAndTheNewReportFormOffersIt(): void
    {
        foreach (['viewer', null] as $user) {
            self::assertSame(404, $this->send($user, 'GET', '/x/dicom/file')->status);
            self::assertSame(404, $this->send($user, 'POST', '/x/dicom/file', $this->dicom())->status);
        }
        self::assertSame([], $this->stored());

        $page = $this->send('owner', 'GET', '/x/dicom/file');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('type="file"', $page->body);

        $new = $this->send('owner', 'GET', '/new');
        self::assertStringContainsString('/x/dicom/file', $new->body);
        self::assertStringContainsString('/x/dicom/worklist', $new->body, 'the worklist button is still there: a slot holds a list');
    }

    public function testAFileThatWasNotReadInTimeIsGoneAndNobodyElseCanGuessIt(): void
    {
        $url = (string) json_decode($this->send('owner', 'POST', '/x/dicom/file', $this->dicom())->body, true)['url'];
        $file = (glob($this->dataRoot . '/tmp/dicom/*') ?: [''])[0];
        touch($file, time() - 7200);

        $form = $this->send('owner', 'GET', $url);

        self::assertStringNotContainsString('IONESCU', $form->body);
        self::assertSame([], $this->stored());
        self::assertSame(404, $this->send('owner', 'GET', '/new?prefill=dicom-file&ref=../../index')->status, 'a token that is not one finds nothing');
    }
}
