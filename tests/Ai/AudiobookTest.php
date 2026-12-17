<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Ai;

use Reporion\Audit\AuditLog;
use Reporion\Cli\LibraryAudiobookCommand;
use Reporion\Cli\Output;
use Reporion\Http\Request;
use Reporion\Index\Sqlite;
use Reporion\Kernel;
use Reporion\Service\Ai\Speaker;
use Reporion\Service\Library\Analyses;
use Reporion\Service\Library\Audiobook;
use Reporion\Storage\FileTree;
use Reporion\Tests\Http\HttpTestCase;

/** library:audiobook against the fake speech server; the book is made up */
final class AudiobookTest extends HttpTestCase
{
    private FakeServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new FakeServer();
        $this->config['ai'] = ['enabled' => true, 'servers' => [['endpoint' => $this->server->url, 'tiers' => ['normal' => ['model' => 'normal-model']]]], 'speech_server' => 1, 'speech_model' => 'tts-test', 'speech_voices' => 'narrator, other'];
        $this->createOwner();
        $storage = $this->storage();
        $storage->create('library:book2024', ['title' => 'A made-up book', 'visibility' => 'private', 'csl' => ['type' => 'book', 'title' => 'A made-up book'], 'children' => 'chapters'], "Contents.\n", 'owner');
        $storage->create('library:book2024:02-later', ['title' => 'Later', 'visibility' => 'private', 'sort' => 2, 'book' => 'book2024', 'csl' => ['type' => 'chapter']], "# Later\n\nThe second chapter [@abel2020].\n\n## References\n\n1. Not read.\n", 'owner');
        $storage->create('library:book2024:01-first', ['title' => 'First', 'visibility' => 'private', 'sort' => 1, 'book' => 'book2024', 'csl' => ['type' => 'chapter']], "The **first** chapter.\n", 'owner');
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        parent::tearDown();
    }

    private function storage(): FileTree
    {
        return new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']));
    }

    private function cookie(string $user): string
    {
        return (new \Reporion\Http\Session('test-secret', 'reporion', 3600, new \Reporion\Auth\FlatFileUserStore($this->dataRoot)))->issue($user);
    }

    /** @return array{0: int, 1: string} */
    private function exec(string ...$args): array
    {
        $storage = $this->storage();
        $index = new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations', patientSecret: (string) $this->config['auth']['session_secret']);
        $command = new LibraryAudiobookCommand(
            new Audiobook($storage, $index, new Analyses($storage, $index), 'library', $this->dataRoot . '/tmp', '/nonexistent/ffmpeg'),
            Speaker::fromConfig($this->config),
            new AuditLog($this->dataRoot . '/audit'),
        );
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $exit = $command->run($args, new Output($out, $err));
        rewind($out);
        rewind($err);

        return [$exit, stream_get_contents($out) . stream_get_contents($err)];
    }

    public function testABookIsReadChapterByChapterKeptBesideEachAndResumed(): void
    {
        [$exit, $text] = $this->exec('book2024', '--dry-run');
        self::assertSame(0, $exit, $text);
        self::assertSame([], @$this->server->speech(), 'a dry run sends nothing');
        self::assertMatchesRegularExpression('/1\s+would_read\s+First.*\n.*2\s+would_read\s+Later/', $text, 'in the chapters\' order');

        [$exit, $text] = $this->exec('book2024', '--chapters=2');
        self::assertSame(0, $exit, $text);
        $speech = $this->server->speech();
        self::assertSame(['Chapter 2.', 'Later.', 'The second chapter.'], array_column($speech, 'input'), 'the title, then the text: no repeated heading, citation or reference list');
        self::assertSame(['narrator', 'narrator', 'narrator'], array_column($speech, 'voice'));
        self::assertSame([0.85, 0.85, 0.85], array_column($speech, 'speed'), 'a little slower than normal by default');
        $kept = $this->storage()->read('library:book2024:02-later:audiobook');
        self::assertSame('wav', $kept->frontmatter['audio']['ext']);
        self::assertSame(Audiobook::PROMPT, $kept->frontmatter['analysis']['prompt']);

        self::assertSame(1, $this->exec('book2024', '--voice=3')[0], 'past the list of two');
        self::assertSame(1, $this->exec('book2024', '--speed=5')[0]);
        [$exit, $text] = $this->exec('book2024', '--voice=2', '--speed=0.8');
        self::assertSame(0, $exit, $text);
        $speech = \array_slice($this->server->speech(), 3);
        self::assertSame(['Chapter 1.', 'First.', 'The first chapter.'], array_column($speech, 'input'), 'the second chapter, already read, is kept');
        self::assertSame(['other', 'other', 'other'], array_column($speech, 'voice'), 'the second voice of the list');
        self::assertSame([0.8, 0.8, 0.8], array_column($speech, 'speed'));
        [$exit, $text] = $this->exec('book2024', '--voice=af_heart', '--force', '--chapters=1');
        self::assertSame(['af_heart', 'af_heart', 'af_heart'], array_column(\array_slice($this->server->speech(), 6), 'voice'), 'a name as the server knows it');

        $audio = Kernel::boot($this->config)->handle(new Request('GET', '/library/audio/' . $kept->pid, cookies: ['reporion' => $this->cookie('owner')]));
        self::assertSame([200, 'audio/wav'], [$audio->status, $audio->headers['Content-Type']]);
        $view = Kernel::boot($this->config)->handle(new Request('GET', '/library:book2024:02-later', cookies: ['reporion' => $this->cookie('owner')]))->body;
        self::assertStringContainsString('<audio controls preload="none" src="/library/audio/' . $kept->pid . '"></audio>', $view, 'played on the chapter\'s page');
    }

    public function testAPageIsReadByItsSectionsAndPlayedUnderItsText(): void
    {
        $storage = $this->storage();
        $storage->create('docs:novellas:tale', ['title' => 'Tale', 'visibility' => 'private'], "# TALE\n\n*A novella*\n\n---\n\n## 1. Morning\n\nThe tram is warm.\n\n## 2. Night\n\nThe glass is cold.\n", 'owner');
        $storage->create('reports:x:260101-name', ['title' => 'R', 'visibility' => 'private'], "# R\n\n## A\n\nx\n\n## B\n\ny\n", 'owner');

        [$exit, $text] = $this->exec('docs:novellas:tale');
        self::assertSame(0, $exit, $text);
        self::assertSame(['Tale.', 'A novella', 'Chapter 1.', 'Morning.', 'The tram is warm.', 'Chapter 2.', 'Night.', 'The glass is cold.'], array_column($this->server->speech(), 'input'), 'the opening, then each section: its heading, a pause, its text');
        foreach (['audiobook-00', 'audiobook-01', 'audiobook-02'] as $part) {
            self::assertSame('wav', $this->storage()->read('docs:novellas:tale:' . $part)->frontmatter['audio']['ext']);
        }

        [$exit] = $this->exec('docs:novellas:tale');
        self::assertSame([0, 8], [$exit, \count($this->server->speech())], 'nothing read twice');
        $storage->save('docs:novellas:tale', ['title' => 'Tale', 'visibility' => 'private'], "# TALE\n\n*A novella*\n\n---\n\n## 1. Morning\n\nThe tram is warm.\n\n## 2. Night\n\nThe glass is colder.\n", 1, 'owner');
        $this->exec('docs:novellas:tale');
        self::assertSame(['Chapter 2.', 'Night.', 'The glass is colder.'], array_column(\array_slice($this->server->speech(), 8), 'input'), 'only the section that changed');

        $view = Kernel::boot($this->config)->handle(new Request('GET', '/docs:novellas:tale', cookies: ['reporion' => $this->cookie('owner')]))->body;
        self::assertSame(3, substr_count($view, '<audio controls preload="none" src="/library/audio/'), 'a player a part');
        self::assertStringContainsString('data-audiobook', $view);
        self::assertStringContainsString('2. Night', $view);
        self::assertStringNotContainsString('audiobook-01', $view, 'the parts\' pages are not listed as children');

        [$exit, $text] = $this->exec('reports:x:260101-name');
        self::assertSame([1, true], [$exit, str_contains($text, 'never a report')]);
    }

    public function testNoSpeechModelOrNoSourceIsRefused(): void
    {
        [$exit, $text] = $this->exec('nosuch');
        self::assertSame([1, true], [$exit, str_contains($text, 'No page to read aloud')]);
        unset($this->config['ai']['speech_server']);
        [$exit, $text] = $this->exec('book2024');
        self::assertSame([1, true], [$exit, str_contains($text, 'No speech model')]);
    }
}
