<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Index;

use Reporion\Support\PatientKey;

/**
 * TODO 13, D11's escape hatch: an explicit `patient.key` on the page wins
 * over the cnp-derived key, so Service\PatientMerge confirming a possible
 * match (Controller\PatientMergeController) actually links the two pages
 * at the next index pass. Deleting the field goes back to the computed key
 * no separate conf/patient_merges.json.
 */
final class PatientKeyOverrideTest extends IndexTestCase
{
    public function testAnExplicitKeyOverridesTheCnpDerivedOne(): void
    {
        [$index, $path] = $this->newIndex();
        $index->index($this->snapshot('p1', 'reports:mri:mioveni:a', [
            'title' => 'Ionescu Maria',
            'patient' => ['name' => 'Ionescu Maria', 'born' => 1974, 'sex' => 'F', 'cnp' => '2740101123456', 'key' => 'shared-key'],
        ], 'body', ['visibility' => 'public']));

        $row = $this->fetchOne($path, "SELECT patient_key, patient_key_weak FROM pages WHERE pid = 'p1'");

        self::assertSame('shared-key', $row['patient_key']);
        self::assertSame(PatientKey::weak('Ionescu Maria', 1974, 'F'), $row['patient_key_weak'], 'the weak key is still computed, only the strong slot is overridden');
    }

    public function testTheOverrideLinksTwoOtherwiseUnmatchedPages(): void
    {
        [$index, ] = $this->newIndex();
        $index->index($this->snapshot('p1', 'reports:mri:mioveni:a', [
            'title' => 'Ionescu Maria',
            'patient' => ['name' => 'Ionescu Maria', 'born' => 1974, 'sex' => 'F', 'cnp' => '2740101123456'],
        ], 'body a', ['visibility' => 'public']));
        // Confirmed as the same patient: given p1's own strong key
        $index->index($this->snapshot('p2', 'reports:ct:mioveni:b', [
            'title' => 'Maria Ionescu',
            'patient' => ['name' => 'Maria Ionescu', 'born' => 1975, 'sex' => 'F', 'key' => hash('sha256', '2740101123456')],
        ], 'body b', ['visibility' => 'public']));

        $linked = $index->findByPatientKey(hash('sha256', '2740101123456'), null);
        $pids = array_column($linked, 'pid');
        sort($pids);

        self::assertSame(['p1', 'p2'], $pids, 'both pages now resolve under the same strong key');
    }

    /** D11 amended 2026-12-17: with a secret the index keeps HMAC-wrapped keys, never the plain sha256 */
    public function testWithASecretTheIndexHoldsKeyedValuesOnly(): void
    {
        [$index, $path] = $this->newIndex('instance-secret');
        $index->index($this->snapshot('p1', 'reports:mri:mioveni:a', [
            'title' => 'Ionescu Maria',
            'patient' => ['name' => 'Ionescu Maria', 'born' => 1974, 'sex' => 'F', 'cnp' => '2740101123456'],
        ], 'body', ['visibility' => 'public']));

        $row = $this->fetchOne($path, "SELECT patient_key, patient_key_weak FROM pages WHERE pid = 'p1'");

        $plain = (string) PatientKey::strong('2740101123456');
        self::assertSame(PatientKey::keyed($plain, 'instance-secret'), $row['patient_key']);
        self::assertStringStartsWith(PatientKey::KEYED, (string) $row['patient_key']);
        self::assertStringNotContainsString($plain, (string) $row['patient_key']);
        self::assertStringStartsWith(PatientKey::KEYED, (string) $row['patient_key_weak']);
        // Callers still pass the plain hash (NewReport, Recall, …) or the keyed one read back (Timeline)
        self::assertSame(['p1'], array_column($index->findByPatientKey($plain, null), 'pid'));
        self::assertSame(['p1'], array_column($index->findByPatientKey((string) $row['patient_key'], null), 'pid'));
        self::assertSame(['p1'], array_column($index->findByPatientKey(PatientKey::weak('Ionescu Maria', 1974, 'F'), null), 'pid'));
    }

    /** A `patient.key` override written before keying (a plain sha256 on disk) still links to its source */
    public function testALegacyPlainOverrideStillLinksUnderTheSecret(): void
    {
        [$index, $path] = $this->newIndex('instance-secret');
        $index->index($this->snapshot('p1', 'reports:mri:mioveni:a', [
            'title' => 'Ionescu Maria',
            'patient' => ['name' => 'Ionescu Maria', 'born' => 1974, 'sex' => 'F', 'cnp' => '2740101123456'],
        ], 'body a', ['visibility' => 'public']));
        $index->index($this->snapshot('p2', 'reports:ct:mioveni:b', [
            'title' => 'Maria Ionescu',
            'patient' => ['name' => 'Maria Ionescu', 'born' => 1975, 'sex' => 'F', 'key' => hash('sha256', '2740101123456')],
        ], 'body b', ['visibility' => 'public']));

        $pids = array_column($index->findByPatientKey(hash('sha256', '2740101123456'), null), 'pid');
        sort($pids);

        self::assertSame(['p1', 'p2'], $pids);
    }

    public function testKeyingIsIdempotentAndOffWithoutASecret(): void
    {
        $keyed = PatientKey::keyed('abc', 's');

        self::assertSame($keyed, PatientKey::keyed($keyed, 's'));
        self::assertNotSame($keyed, PatientKey::keyed('abc', 'other'));
        self::assertSame('abc', PatientKey::keyed('abc', ''));
    }
}
