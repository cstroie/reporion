<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Ai;

use PHPUnit\Framework\TestCase;
use Reporion\Service\Ai\Redactor;

/**
 * What de-identification takes out of a report before it leaves (D15, Ai\Context):
 * the learned patient (name, CNP, path), any CNP-shaped number, and since
 * 2026-12-17 contact details in the report's own text, while measurements,
 * dates and codes stay as written.
 */
final class RedactorTest extends TestCase
{
    private const PATH = 'reports:mri:site:260101-popescu-ana';

    private function redactor(): Redactor
    {
        $redactor = new Redactor();
        $redactor->learn(['patient' => ['name' => 'Popescu Ana', 'cnp' => '2800115123458']], self::PATH, "# Popescu Ana\n");

        return $redactor;
    }

    public function testTheLearnedPatientAndAnyCnpAreTakenOut(): void
    {
        $out = $this->redactor()->redact("Pacienta Popescu Ana, CNP 2800115123458, fiica 1900101123452.\nVezi " . self::PATH . '.');

        self::assertStringNotContainsString('Popescu', $out);
        self::assertStringNotContainsString('2800115123458', $out);
        self::assertStringNotContainsString('1900101123452', $out, 'a CNP never learned is still one');
        self::assertStringNotContainsString(self::PATH, $out);
        self::assertStringContainsString('[pacient]', $out);
        self::assertFalse($this->redactor()->leaks($out));
    }

    public function testContactDetailsInTheReportTextAreTakenOut(): void
    {
        $text = "Trimis de dr. X, tel. 0722 123 456, sau +40 21 318 0001, email dr.x@spital.ro.\n"
            . "Aparținător: Str. Mihai Eminescu 12, bl. A3, ap. 4.";

        $out = (new Redactor())->redact($text);

        self::assertStringNotContainsString('0722', $out);
        self::assertStringNotContainsString('318 0001', $out);
        self::assertStringNotContainsString('spital.ro', $out);
        self::assertStringNotContainsString('Eminescu', $out);
        self::assertSame(2, substr_count($out, '[telefon]'));
        self::assertStringContainsString('[email]', $out);
        self::assertStringContainsString('[adresă]', $out);
    }

    /** A report is full of numbers that are not contacts: none of them is touched */
    public function testMeasurementsDatesAndCodesStayAsWritten(): void
    {
        $text = "Leziune 12 x 15 x 21 mm, SUV 4.5; comparativ cu 01.02.2024-03.04.2024 și 2024-05-06.\n"
            . "Valori: 10 12 14 16 18 20. Doza 0.5 mg/kg. ICD J18.9. Nivel C5-C6.";

        self::assertSame($text, (new Redactor())->redact($text));
    }

    /** Text from outside the wiki (an epicrisis) gets the wider scrub: any long run of digits */
    public function testTheWiderScrubTakesAnyLongNumber(): void
    {
        self::assertSame('ID [telefon]', Redactor::scrubContacts('ID 123 456 789 012'));
        self::assertSame('ID 123 456 789 012', Redactor::scrubReportContacts('ID 123 456 789 012'));
    }
}
