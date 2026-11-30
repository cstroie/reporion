<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Controller;

use Reporion\Auth\User;
use Reporion\Exception\AiException;
use Reporion\Exception\LibraryException;
use Reporion\Exception\PageNotFoundException;
use Reporion\Exception\RevisionConflictException;
use Reporion\Http\ApiResponse;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Index\IndexInterface;
use Reporion\Service\Ai\AiConfig;
use Reporion\Service\Ai\Assistant;
use Reporion\Audit\AuditLog;
use Reporion\Service\Library\Analyses;
use Reporion\Service\Library\AudioOverview;
use Reporion\Support\AudioScript;
use Reporion\Service\Library\Compose;
use Reporion\Service\Library\KeptAnswers;
use Reporion\Service\Library\LibraryAsk;
use Reporion\Service\Library\NotebookAsk;
use Reporion\Storage\PageRecord;
use Reporion\Service\Library\SourceAnalysis;
use Reporion\Service\Library\Studio;
use Reporion\Http\TemplateLintText;
use Reporion\Support\ReportPath;
use Reporion\Storage\FileTree;
use Reporion\Support\LibrarySource;

/**
 * The assistant on the library (docs/library.md, phase 5):
 *
 * - `POST /api/v1/library/{pid}/analyze {task, stream?}`: one analysis of a source
 *   (Service\Library\SourceAnalysis). `stream: true` answers as server-sent events (`progress`
 *   {step, steps} before each request, then `done` {result, parts, requests, ms, provider} or
 *   `error` {code, message}) so a long source does not look dead to the web server; otherwise
 *   one JSON document. Shown, never written; applying the summary is the page's own metadata
 *   change (D8).
 *
 * - `POST /api/v1/notebook/ask {path, question}`: Ask the notebook (Service\Library\NotebookAsk): the
 *   answer from the notebook's own text and the sources it cites that the caller may read,
 *   `[@key, p. N]` citations of sent sources only. A report, or a page naming a patient, is no
 *   notebook (404, as the EPUB and groff exports). An editor of the notebook and of the library.
 *
 * - `POST /api/v1/notebook/studio {path, task, questions?, topic?, stream?}`: one Studio text of a notebook
 *   (Service\Library\Studio, docs/library.md phase 6): overview, glossary, faq, timeline, compare
 *   (`questions`: the table's columns, a list or one per line), check, template (`topic`: the exam
 *   and subject in the writer's words, steering the search when the sources do not fit). Streamed as
 *   analyze; `done` carries {task, result, template?, notices, sources, whole, focused, passages, requests, dropped, ms,
 *   provider}. The same gate as Ask the notebook. Shown, never written: the template page is made
 *   by the writer through `POST /api/v1/pages` (D8).
 *
 * An editor of the source's namespace only (the owner's rule: the assistant is for editors), any
 * other caller 404; the profile is the one serving the source's own path (D15).
 */
final class LibraryAiController
{
    public function __construct(
        private readonly AiConfig $config,
        private readonly Assistant $assistant,
        private readonly SourceAnalysis $analysis,
        private readonly NotebookAsk $notebooks,
        private readonly Studio $studio,
        private readonly string $libraryNamespace,
        private readonly FileTree $storage,
        private readonly IndexInterface $index,
        private readonly ?Analyses $analyses = null,
        private readonly ?AuditLog $audit = null,
        // The audio overview (phase 8): null when no speech model is set in Admin → AI
        private readonly ?AudioOverview $audio = null,
        // Ask the library (2026-11-02)
        private readonly ?LibraryAsk $library = null,
    ) {
    }

    /**
     * POST /api/v1/library/ask {question, history?, stream?, source?}: a question answered from every library
     * source the caller can read (LibraryAsk), or from the one whose pid `source` is (Ask this paper), never reports; an editor of the library only, others
     * 404; `history` the last turns [{question, answer}] the browser kept
     */
    public function askLibrary(Request $request, ?User $principal): Response
    {
        if ($principal === null || $this->library === null || !$principal->canWrite($this->libraryNamespace)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!$this->config->isConfigured() || !$this->library->available()) {
            return ApiResponse::error(503, 'not_configured', t('library.ask.unavailable'));
        }
        $fields = $request->json();
        $question = \is_string($fields['question'] ?? null) ? trim($fields['question']) : '';
        if ($question === '' || mb_strlen($question) > self::MAX_QUESTION) {
            return ApiResponse::error(422, 'invalid_question', t('notebook.err_question'));
        }
        $history = [];
        foreach (\is_array($fields['history'] ?? null) ? \array_slice(array_values($fields['history']), -LibraryAsk::TURNS) : [] as $turn) {
            if (\is_array($turn) && \is_string($turn['question'] ?? null) && \is_string($turn['answer'] ?? null)) {
                $history[] = ['question' => mb_substr($turn['question'], 0, self::MAX_QUESTION), 'answer' => mb_substr($turn['answer'], 0, 4000)];
            }
        }
        // Ask this paper (2026-11-15): `source` is the pid of one source the caller reads; the question stays in it.
        // Ask this book (D68, 2026-11-30): a book's head stands for its chapters the caller reads
        $sources = null;
        if (\is_string($fields['source'] ?? null)) {
            $row = $this->index->findByPid($fields['source'], $principal);
            $path = $row !== null ? (string) $row['path'] : '';
            if ($row === null || !str_starts_with($path, $this->libraryNamespace . ':') || substr_count($path, ':') !== substr_count($this->libraryNamespace, ':') + 1) {
                return ApiResponse::error(404, 'not_found', 'Not found.');
            }
            $sources = [['key' => substr($path, \strlen($this->libraryNamespace) + 1), 'path' => $path, 'pid' => (string) $row['pid'], 'title' => (string) $row['title']]];
            $meta = json_decode((string) ($row['meta_json'] ?? ''), true);
            if (\is_array($meta) && LibrarySource::isBook($meta) && $this->index instanceof \Reporion\Index\Sqlite) {
                $sources = [];
                foreach ($this->index->sourcePids($path, $principal) as $pid) {
                    $chapter = $this->index->findByPid($pid, $principal);
                    if ($chapter !== null) {
                        $sources[] = ['key' => substr((string) $chapter['path'], \strlen($this->libraryNamespace) + 1), 'path' => (string) $chapter['path'], 'pid' => $pid, 'title' => (string) $chapter['title']];
                    }
                }
                if ($sources === []) {
                    return ApiResponse::error(404, 'not_found', 'Not found.');
                }
            }
        }
        $library = $this->library;

        return $this->answered($request, ($fields['stream'] ?? false) === true, fn (?\Closure $event): array => $library->ask($question, $history, $principal, $request, $event, $sources));
    }

    /** Whether Studio can read a script aloud: a speech model is set */
    public function speaks(): bool
    {
        return $this->audio !== null;
    }

    /**
     * The result kept as the page's analysis named by its prompt (Service\Library\Analyses: the
     * owner's decision, 2026-10-31), the writer's revision, audited as theirs with the prompt as
     * `assisted`; a failure to keep it is said, never the end of the answer
     *
     * @param array<string, mixed> $extra
     *
     * @return ?array{path: string, href: string, created: bool}
     */
    private function keep(PageRecord $of, string $prompt, string $label, string $text, User $by, string $provider, ?Request $request, array $extra = [], ?string $from = null): ?array
    {
        if ($this->analyses === null || trim($text) === '') {
            return null;
        }
        try {
            $saved = $this->analyses->save($of, $prompt, $label, $text, $by, $provider, $extra, $from);
        } catch (\Throwable $e) {
            error_log(\sprintf('reporion: analysis not kept: %s at %s:%d', $e::class, $e->getFile(), $e->getLine()));

            return null;
        }
        if ($saved === null) {
            return null;
        }
        $this->audit?->record($saved['created'] ? 'page.create' : 'page.save', $by->username, $request, $saved['pid'], $saved['path'], $saved['rev'], extra: ['assisted' => [$prompt]]);

        return ['path' => $saved['path'], 'href' => ($request?->basePath ?? '') . '/' . $saved['path'], 'created' => $saved['created']];
    }

    public function analyze(Request $request, string $pid, ?User $principal): Response
    {
        $row = $principal !== null ? $this->index->findByPid($pid, $principal) : null;
        if ($principal === null || $row === null || !$principal->canWrite((string) $row['path'])) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        try {
            $page = $this->storage->read((string) $row['path']);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!LibrarySource::isSource($page->frontmatter)) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!$this->config->isConfigured()) {
            return ApiResponse::error(503, 'not_configured', t('ai.err.not_configured'));
        }
        $fields = $request->json();
        $task = \is_string($fields['task'] ?? null) ? $fields['task'] : '';
        if (!isset(SourceAnalysis::TASKS[$task]) || !\in_array($task, $this->analysis->available($page->path), true)) {
            return ApiResponse::error(422, 'unknown_task', t('library.ai.unknown_task'));
        }
        if ($task === 'audio' && $this->audio === null) {
            return ApiResponse::error(422, 'unknown_task', t('studio.audio_off'));
        }
        try {
            $plan = $this->analysis->plan($page, $task);
        } catch (LibraryException) {
            return ApiResponse::error(413, 'too_long', t('library.ai.too_long', [(string) SourceAnalysis::MAX_PARTS]));
        }
        // Every request has the Assistant's retries: room for all of them
        $seconds = $plan['requests'] * Assistant::maxSeconds($this->config->longestTimeout()) + 60
            // The audio overview's turns (2026-11-19), each a speech request after the script
            + ($task === 'audio' ? AudioScript::MAX_TURNS * ($this->config->longestTimeout() + 15) : 0);
        $basePath = $request->basePath;
        $run = function (\Closure $progress, ?\Closure $speaking = null) use ($task, $page, $principal, $request, $basePath): array {
            $done = $this->analysis->run($task, $page, $principal, $request, $progress);
            // The audio overview of one source: read aloud as Studio's is, a failure keeps the script
            $extra = [];
            $done['audio'] = null;
            $done['notices'] = [];
            if ($task === 'audio' && $this->audio !== null && trim($done['result']) !== '') {
                try {
                    $made = $this->audio->make($done['result'], $speaking ?? static function (int $step, int $steps): void {
                    });
                    $extra['audio'] = $this->storage->storeOriginal($made['bytes'], $made['ext']) + ['seconds' => $made['seconds'], 'turns' => $made['turns']];
                    if ($made['cut']) {
                        $done['notices'][] = t('studio.audio_cut');
                    }
                } catch (AiException $e) {
                    $done['notices'][] = t('studio.audio_failed', [AiController::message($e)]);
                }
            }
            $done['saved'] = $this->keep($page, SourceAnalysis::TASKS[$task], t('library.ai.' . $task), $done['result'], $principal, $done['provider'], $request, $extra, $done['from']);
            if (isset($extra['audio']) && $done['saved'] !== null) {
                $kept = $this->index->findByPath($done['saved']['path'], $principal);
                $done['audio'] = $kept !== null ? ['href' => $basePath . '/library/audio/' . $kept['pid'], 'seconds' => $extra['audio']['seconds'], 'ext' => $extra['audio']['ext']] : null;
            }

            return $done;
        };

        if (($fields['stream'] ?? false) !== true) {
            @set_time_limit($seconds);
            try {
                $done = $run(static function (int $step, int $steps): void {
                });
            } catch (AiException $e) {
                return AiController::error($e);
            } catch (LibraryException $e) {
                return ApiResponse::error($e->reason === LibraryException::TOO_LARGE ? 413 : 422, $e->reason, t('library.ai.' . ($e->reason === LibraryException::TOO_LARGE ? 'too_long' : 'no_text'), [(string) SourceAnalysis::MAX_PARTS]));
            }

            return ApiResponse::json(['data' => $done]);
        }

        return Response::eventStream(function () use ($run, $seconds): void {
            set_time_limit($seconds);
            $send = static function (string $event, array $data): void {
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            };
            try {
                $done = $run(
                    static fn (int $step, int $steps) => $send('progress', ['step' => $step, 'steps' => $steps]),
                    static fn (int $step, int $steps) => $send('speaking', ['step' => $step, 'steps' => $steps]),
                );
                $send('done', $done);
            } catch (AiException $e) {
                $send('error', ['code' => $e->reason, 'message' => AiController::message($e)]);
            } catch (LibraryException $e) {
                $send('error', ['code' => $e->reason, 'message' => t('library.ai.' . ($e->reason === LibraryException::TOO_LARGE ? 'too_long' : 'no_text'), [(string) SourceAnalysis::MAX_PARTS])]);
            } catch (\Throwable $e) {
                error_log(\sprintf('%s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $send('error', ['code' => 'internal', 'message' => AiController::message(new AiException('internal'))]);
            }
        });
    }

    /** The longest question */
    public const MAX_QUESTION = 1000;

    public function askNotebook(Request $request, ?User $principal): Response
    {
        $fields = $request->json();
        $path = \is_string($fields['path'] ?? null) ? trim($fields['path'], ': ') : '';
        $page = $principal !== null && $path !== '' ? $this->notebook($path, $principal) : null;
        if ($principal === null || $page === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!$this->config->isConfigured() || !$this->notebooks->available($page->path)) {
            return ApiResponse::error(503, 'not_configured', t('notebook.unavailable'));
        }
        $question = \is_string($fields['question'] ?? null) ? trim($fields['question']) : '';
        if ($question === '' || mb_strlen($question) > self::MAX_QUESTION) {
            return ApiResponse::error(422, 'invalid_question', t('notebook.err_question'));
        }

        return $this->answered($request, ($fields['stream'] ?? false) === true, fn (?\Closure $event): array => $this->notebooks->ask($page, $question, $principal, $request, $event));
    }

    /**
     * POST /api/v1/notebook/keep {path, question, answer} (2026-11-11): an answer of Ask the
     * notebook kept in the notebook's `answers` page (KeptAnswers), the writer's revision, audited
     * as theirs with `assisted: answers`; the same gate as the ask (others 404); 422 for a bad or
     * patient text, 409 when another keep came first or the page there is not a kept-answers page
     */
    public function keepAnswer(Request $request, ?User $principal): Response
    {
        $fields = $request->json();
        $path = \is_string($fields['path'] ?? null) ? trim($fields['path'], ': ') : '';
        $page = $principal !== null && $path !== '' ? $this->notebook($path, $principal) : null;
        if ($principal === null || $page === null || $this->analyses === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $question = \is_string($fields['question'] ?? null) ? $fields['question'] : '';
        $answer = \is_string($fields['answer'] ?? null) ? $fields['answer'] : '';
        try {
            $saved = (new KeptAnswers($this->analyses))->keep($page, $question, $answer, array_column($this->notebooks->cited($page, $principal), 'key'), $principal);
        } catch (LibraryException $e) {
            return ApiResponse::error(422, $e->reason, $e->reason === LibraryException::PATIENT_DATA ? t('notebook.err_keep_patient') : t('notebook.err_keep'));
        } catch (RevisionConflictException) {
            return ApiResponse::error(409, 'conflict', t('notebook.err_keep_conflict'));
        }
        if ($saved === null) {
            return ApiResponse::error(409, 'conflict', t('notebook.err_keep_conflict'));
        }
        $this->audit?->record($saved['created'] ? 'page.create' : 'page.save', $principal->username, $request, $saved['pid'], $saved['path'], $saved['rev'], extra: ['assisted' => [KeptAnswers::PROMPT]]);

        return ApiResponse::json(['data' => ['path' => $saved['path'], 'href' => $request->basePath . '/' . $saved['path'], 'rev' => $saved['rev'], 'created' => $saved['created'], 'dropped' => $saved['dropped']]], $saved['created'] ? 201 : 200);
    }

    /**
     * POST /api/v1/notebook/compose {path} (2026-11-11): the notebook's draft put together from
     * what is kept (Compose: its sources' key points, summaries or abstracts, its Studio texts,
     * its kept answers), no model asked, nothing written: the browser hands it to the editor.
     * The same gate as the ask (others 404)
     */
    public function compose(Request $request, ?User $principal): Response
    {
        $fields = $request->json();
        $path = \is_string($fields['path'] ?? null) ? trim($fields['path'], ': ') : '';
        $page = $principal !== null && $path !== '' ? $this->notebook($path, $principal) : null;
        if ($principal === null || $page === null || $this->analyses === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }

        return ApiResponse::json(['data' => (new Compose($this->storage, $this->analyses, $this->notebooks))->draft($page, $principal)]);
    }

    /**
     * An ask's answer (Ask the notebook, Ask the library): JSON when it is done, or with
     * `stream: true` server-sent events as it goes (2026-11-02): `progress` {step:
     * terms|searching|answering}, `sources` (the passages chosen, linked, before the model is
     * asked), `delta` {text} (the answer's pieces), then `done` (the answer as kept: a citation
     * of a key not sent taken out, so it replaces what was streamed) or `error`
     *
     * @param \Closure(?\Closure): array<string, mixed> $run
     */
    private function answered(Request $request, bool $stream, \Closure $run): Response
    {
        // The search words, then the answer, each with the Assistant's retries
        $seconds = 2 * Assistant::maxSeconds($this->config->longestTimeout()) + 60;
        $linked = static function (array $sources) use ($request): array {
            foreach ($sources as $i => $source) {
                $sources[$i]['href'] = $request->basePath . '/' . $source['path'];
            }

            return $sources;
        };
        if (!$stream) {
            @set_time_limit($seconds);
            try {
                $done = $run(null);
            } catch (AiException $e) {
                return AiController::error($e);
            }

            return ApiResponse::json(['data' => ['sources' => $linked($done['sources'])] + $done]);
        }

        return Response::eventStream(function () use ($run, $seconds, $linked): void {
            set_time_limit($seconds);
            $send = static function (string $event, array $data): void {
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            };
            try {
                $done = $run(static function (string $event, array $data) use ($send, $linked): void {
                    $send($event, $event === 'sources' ? ['sources' => $linked($data['sources'])] + $data : $data);
                });
                $send('done', ['sources' => $linked($done['sources'])] + $done);
            } catch (AiException $e) {
                $send('error', ['code' => $e->reason, 'message' => AiController::message($e)]);
            } catch (\Throwable $e) {
                error_log(\sprintf('%s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $send('error', ['code' => 'internal', 'message' => AiController::message(new AiException('internal'))]);
            }
        });
    }

    public function studio(Request $request, ?User $principal): Response
    {
        $fields = $request->json();
        $path = \is_string($fields['path'] ?? null) ? trim($fields['path'], ': ') : '';
        $page = $principal !== null && $path !== '' ? $this->notebook($path, $principal) : null;
        if ($principal === null || $page === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!$this->config->isConfigured()) {
            return ApiResponse::error(503, 'not_configured', t('ai.err.not_configured'));
        }
        $task = \is_string($fields['task'] ?? null) ? $fields['task'] : '';
        if (!isset(Studio::TASKS[$task]) || !\in_array($task, $this->studio->available($page->path), true)) {
            return ApiResponse::error(422, 'unknown_task', t('studio.unknown_task'));
        }
        if ($task === 'audio' && $this->audio === null) {
            return ApiResponse::error(422, 'unknown_task', t('studio.audio_off'));
        }
        $questions = [];
        if ($task === 'compare') {
            try {
                $questions = Studio::questions($fields['questions'] ?? null);
            } catch (LibraryException) {
                return ApiResponse::error(422, 'invalid_questions', t('studio.err_questions', [(string) Studio::MAX_QUESTIONS, (string) Studio::MAX_QUESTION]));
            }
        }
        $topic = '';
        if ($task === 'template') {
            try {
                $topic = Studio::topic($fields['topic'] ?? null);
            } catch (LibraryException) {
                return ApiResponse::error(422, 'invalid_topic', t('studio.err_topic', [(string) Studio::MAX_QUESTION]));
            }
        }
        try {
            $plan = $this->studio->plan($task, $page, $principal, $topic);
        } catch (LibraryException $e) {
            return match ($e->reason) {
                LibraryException::TOO_LARGE => ApiResponse::error(413, 'too_long', t($task === 'check' ? 'studio.too_long_check' : 'studio.too_long', [(string) Studio::MAX_REQUESTS])),
                LibraryException::NO_TEXT => ApiResponse::error(422, 'no_text', t('studio.no_page_text')),
                LibraryException::TOOL_MISSING => ApiResponse::error(503, 'not_configured', t('studio.no_part_prompt')),
                default => ApiResponse::error(422, 'no_sources', t('studio.no_sources')),
            };
        }
        $seconds = $plan['requests'] * Assistant::maxSeconds($this->config->longestTimeout()) + 60
            // The audio overview's turns, each a speech request after the script
            + ($task === 'audio' ? AudioScript::MAX_TURNS * ($this->config->longestTimeout() + 15) : 0);
        $basePath = $request->basePath;
        $run = function (\Closure $progress, ?\Closure $speaking = null) use ($task, $plan, $page, $principal, $request, $questions, $basePath): array {
            $done = $this->studio->run($plan, $page, $principal, $request, $questions, $progress);
            foreach ($done['sources'] as $i => $source) {
                $done['sources'][$i]['href'] = $basePath . '/' . $source['path'];
            }
            if ($done['template'] !== null) {
                $done['template']['problems'] = array_map(static fn (array $p): string => TemplateLintText::message($p), $done['template']['problems']);
                $done['template']['reference'] = $page->path;
            }
            $extra = [
                'language' => $page->frontmatter['language'] ?? null,
                'citation_style' => $page->frontmatter['citation_style'] ?? null,
            ];
            // The audio overview: the script read aloud, the file beside the library's originals; a failure keeps the script
            $done['audio'] = null;
            if ($task === 'audio' && $this->audio !== null && trim($done['result']) !== '') {
                try {
                    $made = $this->audio->make($done['result'], $speaking ?? static function (int $step, int $steps): void {
                    });
                    $extra['audio'] = $this->storage->storeOriginal($made['bytes'], $made['ext']) + ['seconds' => $made['seconds'], 'turns' => $made['turns']];
                    if ($made['cut']) {
                        $done['notices'][] = t('studio.audio_cut');
                    }
                } catch (AiException $e) {
                    $done['notices'][] = t('studio.audio_failed', [AiController::message($e)]);
                }
            }
            // Kept beside the notebook, reading as it reads (its language, its citation style)
            $done['saved'] = $this->keep($page, Studio::TASKS[$task], t('studio.' . $task), $done['result'], $principal, $done['provider'], $request, $extra);
            if (isset($extra['audio']) && $done['saved'] !== null) {
                $kept = $this->index->findByPath($done['saved']['path'], $principal);
                $done['audio'] = $kept !== null ? ['href' => $basePath . '/library/audio/' . $kept['pid'], 'seconds' => $extra['audio']['seconds'], 'ext' => $extra['audio']['ext']] : null;
            }

            return $done;
        };

        if (($fields['stream'] ?? false) !== true) {
            @set_time_limit($seconds);
            try {
                $done = $run(static function (int $step, int $steps): void {
                });
            } catch (AiException $e) {
                return AiController::error($e);
            }

            return ApiResponse::json(['data' => $done]);
        }

        return Response::eventStream(function () use ($run, $seconds): void {
            set_time_limit($seconds);
            $send = static function (string $event, array $data): void {
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            };
            try {
                $send('done', $run(
                    static fn (int $step, int $steps) => $send('progress', ['step' => $step, 'steps' => $steps]),
                    static fn (int $step, int $steps) => $send('speaking', ['step' => $step, 'steps' => $steps]),
                ));
            } catch (AiException $e) {
                $send('error', ['code' => $e->reason, 'message' => AiController::message($e)]);
            } catch (\Throwable $e) {
                error_log(\sprintf('%s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $send('error', ['code' => 'internal', 'message' => AiController::message(new AiException('internal'))]);
            }
        });
    }

    /**
     * POST /api/v1/notebook/audio {path, stream?}: the kept audio overview of a notebook read aloud
     * again, from the script as the kept `{path}:studio-audio` page holds it now (the writer may
     * have edited it) and the speech model and voices of Admin → AI as they are now: after a failure,
     * or new voices. No script request; a new revision of the kept page with the new file, the old
     * file left in place. Same gate as Studio (404); no speech model: 422 `unknown_task`; no kept
     * script: 404; a signed page: 409
     */
    public function audioAgain(Request $request, ?User $principal): Response
    {
        $fields = $request->json();
        $path = \is_string($fields['path'] ?? null) ? trim($fields['path'], ': ') : '';
        $page = $principal !== null && $path !== '' ? $this->notebook($path, $principal) : null;
        // A notebook's Studio overview, or (2026-11-19) a library source's own
        $prompt = $page !== null && LibrarySource::isSource($page->frontmatter) ? SourceAnalysis::TASKS['audio'] : Studio::TASKS['audio'];
        $row = $page !== null ? $this->index->findByPath(Analyses::pathFor($page->path, $prompt), $principal) : null;
        if ($principal === null || $page === null || $row === null || $this->analyses === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if ($this->audio === null) {
            return ApiResponse::error(422, 'unknown_task', t('studio.audio_off'));
        }
        try {
            $kept = $this->storage->read((string) $row['path']);
        } catch (PageNotFoundException) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!Analyses::isAnalysis($kept->frontmatter) || trim($kept->body) === '') {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if ($kept->status === 'signed') {
            return ApiResponse::error(409, 'conflict', t('studio.audio_signed'));
        }
        $seconds = AudioScript::MAX_TURNS * ($this->config->longestTimeout() + 15) + 60;
        $basePath = $request->basePath;
        $audio = $this->audio;
        $run = function (\Closure $speaking) use ($audio, $kept, $principal, $request, $basePath, $prompt): array {
            $notices = [];
            // A failure replaces nothing: the earlier file, if any, stays
            $made = $audio->make($kept->body, $speaking);
            if ($made['cut']) {
                $notices[] = t('studio.audio_cut');
            }
            $file = $this->storage->storeOriginal($made['bytes'], $made['ext']) + ['seconds' => $made['seconds'], 'turns' => $made['turns']];
            $saved = $this->storage->save($kept->path, ['audio' => $file] + $kept->frontmatter, $kept->body, $kept->rev, $principal->username, 'assisted: ' . $prompt . ' (read aloud again)');
            $this->audit?->record('page.save', $principal->username, $request, $saved->pid, $saved->path, $saved->rev, extra: ['assisted' => [$prompt]]);

            return ['audio' => ['href' => $basePath . '/library/audio/' . $saved->pid, 'seconds' => $file['seconds'], 'ext' => $file['ext']], 'notices' => $notices];
        };

        if (($fields['stream'] ?? false) !== true) {
            @set_time_limit($seconds);
            try {
                return ApiResponse::json(['data' => $run(static function (int $step, int $steps): void {
                })]);
            } catch (AiException $e) {
                return AiController::error($e);
            } catch (RevisionConflictException) {
                return ApiResponse::error(409, 'conflict', t('studio.audio_changed'));
            }
        }

        return Response::eventStream(function () use ($run, $seconds): void {
            set_time_limit($seconds);
            $send = static function (string $event, array $data): void {
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            };
            try {
                $send('done', $run(static fn (int $step, int $steps) => $send('speaking', ['step' => $step, 'steps' => $steps])));
            } catch (AiException $e) {
                $send('error', ['code' => $e->reason, 'message' => AiController::message($e)]);
            } catch (RevisionConflictException) {
                $send('error', ['code' => 'conflict', 'message' => t('studio.audio_changed')]);
            } catch (\Throwable $e) {
                error_log(\sprintf('%s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $send('error', ['code' => 'internal', 'message' => AiController::message(new AiException('internal'))]);
            }
        });
    }

    /**
     * The notebook a caller may ask: a page they read and write, never a report or a page naming
     * a patient, by someone who also writes in the library (the owner's rule for the assistant)
     */
    public function notebook(string $path, User $principal): ?\Reporion\Storage\PageRecord
    {
        if (ReportPath::isReport($path) || !$principal->canWrite($path) || !$principal->canWrite($this->libraryNamespace)) {
            return null;
        }
        $row = $this->index->findByPath($path, $principal);
        if ($row === null) {
            return null;
        }
        try {
            $page = $this->storage->read((string) $row['path']);
        } catch (PageNotFoundException) {
            return null;
        }

        // A saved analysis is no notebook of its own
        return isset($page->frontmatter['patient']) || ReportPath::isReport($page->path) || Analyses::isAnalysis($page->frontmatter) ? null : $page;
    }
}
