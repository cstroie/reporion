<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Support;

use PHPUnit\Framework\TestCase;
use Reporion\Support\SourcePassages;

final class SourcePassagesTest extends TestCase
{
    public function testEachPassageCarriesTheHeadingsInForce(): void
    {
        $para = str_repeat('Lorem ipsum dolor sit amet consectetur. ', 20);
        $text = "# Neuro\n\n## Demyelination\n\n" . $para . "\n\n### MRI protocol\n\n" . $para . "\n\n## Infection\n\n" . $para;
        $passages = SourcePassages::cut($text);
        $sections = array_column($passages, 'section');

        self::assertSame('Neuro > Demyelination', $sections[0]);
        self::assertContains('Neuro > Demyelination > MRI protocol', $sections);
        self::assertSame('Neuro > Infection', end($sections));
    }

    public function testTextWithoutHeadingsHasNoSection(): void
    {
        self::assertSame('', SourcePassages::cut('Just a short text.')[0]['section']);
    }

    public function testTheTextOfEachPassageIsUnchanged(): void
    {
        $text = "# A\n\n" . str_repeat('Word word word. ', 200);
        foreach (SourcePassages::cut($text) as $p) {
            self::assertStringContainsString(trim($p['text']), $text . "\n\n");
        }
    }
}
