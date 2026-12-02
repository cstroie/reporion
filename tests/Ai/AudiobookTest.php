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
        return new FileTree($this->dataRoot, new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations'));
    }

    private function cookie(string $user): string
    {
        return (new \Reporion\Http\Session('test-secret', 'reporion', 3600, new \Reporion\Auth\FlatFileUserStore($this->dataRoot)))->issue($user);
    }

    /** @return array{0: int, 1: string} */
    private function exec(string ...$args): array
    {
        $storage = $this->storage();
        $index = new Sqlite((string) $this->config['paths']['index'], \dirname(__DIR__, 2) . '/migrations');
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
        self::assertSame(['2. Later.', 'The second chapter.'], array_column($speech, 'input'), 'the title, then the text: no repeated heading, citation or reference list');
        self::assertSame(['narrator', 'narrator'], array_column($speech, 'voice'));
        $kept = $this->storage()->read('library:book2024:02-later:audiobook');
        self::assertSame('wav', $kept->frontmatter['audio']['ext']);
        self::assertSame(Audiobook::PROMPT, $kept->frontmatter['analysis']['prompt']);

        [$exit, $text] = $this->exec('book2024', '--voice=other');
        self::assertSame(0, $exit, $text);
        $speech = \array_slice($this->server->speech(), 2);
        self::assertSame(['1. First.', 'The first chapter.'], array_column($speech, 'input'), 'the second chapter, already read, is kept');
        self::assertSame(['other', 'other'], array_column($speech, 'voice'));

        $audio = Kernel::boot($this->config)->handle(new Request('GET', '/library/audio/' . $kept->pid, cookies: ['reporion' => $this->cookie('owner')]));
        self::assertSame([200, 'audio/wav'], [$audio->status, $audio->headers['Content-Type']]);
        $view = Kernel::boot($this->config)->handle(new Request('GET', '/library:book2024:02-later', cookies: ['reporion' => $this->cookie('owner')]))->body;
        self::assertStringContainsString('<audio controls preload="none" src="/library/audio/' . $kept->pid . '"></audio>', $view, 'played on the chapter\'s page');
    }

    public function testNoSpeechModelOrNoSourceIsRefused(): void
    {
        [$exit, $text] = $this->exec('nosuch');
        self::assertSame([1, true], [$exit, str_contains($text, 'No library source')]);
        unset($this->config['ai']['speech_server']);
        [$exit, $text] = $this->exec('book2024');
        self::assertSame([1, true], [$exit, str_contains($text, 'No speech model')]);
    }
}
