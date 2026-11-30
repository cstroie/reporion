<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Index;

use Reporion\Auth\Grant;
use Reporion\Auth\GrantRole;
use Reporion\Auth\User;
use Reporion\Service\Library\PassageSearch;

/** A book chapter's hit is widened to its section, in reading order (D68); an article's is not */
final class BookPassagesTest extends IndexTestCase
{
    public function testAHitInABookChapterBringsItsSectionInReadingOrder(): void
    {
        [$index] = $this->newIndex();
        $para = static fn (string $w): string => str_repeat($w . ' sentence filler words here. ', 45);
        $body = "# Demyelinating disease\n\n## Multiple sclerosis\n\n" . $para('alpha') . "\n\n" . $para('gadolinium') . "\n\n" . $para('gamma') . "\n\n## ADEM\n\n" . $para('delta');
        $index->index($this->snapshot('c1', 'library:neuro:07-demy', ['book' => 'neuro', 'csl' => ['type' => 'chapter', 'title' => 'Demyelinating disease', 'container-title' => 'Neuroradiology']], $body));
        $index->index($this->snapshot('a1', 'library:art2020', ['csl' => ['title' => 'Article']], "# Article\n\n" . $para('alpha') . "\n\n" . $para('gadolinium') . "\n\n" . $para('gamma')));
        $reader = new User('reader', '', false, [new Grant('library', GrantRole::Viewer)], true, 'now', 'now');

        $found = (new PassageSearch(null, $index))->find([], ['c1'], ['gadolinium'], 100000, '', $reader);
        self::assertCount(1, $found['passages']);
        $text = $found['passages'][0]['text'];
        self::assertStringStartsWith('[Neuroradiology > Demyelinating disease > Multiple sclerosis]', $text);
        self::assertLessThan(strpos($text, 'gadolinium'), strpos($text, 'alpha'), 'reading order');
        self::assertGreaterThan(strpos($text, 'gadolinium'), strpos($text, 'gamma'));
        self::assertStringNotContainsString('delta', $text, 'not the next section');

        $small = (new PassageSearch(null, $index))->find([], ['c1'], ['gadolinium'], 1500, '', $reader);
        self::assertStringNotContainsString('alpha', $small['passages'][0]['text'], 'within the budget');

        $article = (new PassageSearch(null, $index))->find([], ['a1'], ['gadolinium'], 100000, '', $reader);
        self::assertStringNotContainsString('alpha', $article['passages'][0]['text'], 'an article is not widened');
    }
}
