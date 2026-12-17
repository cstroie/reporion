<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Controller;

use Reporion\Auth\User;
use Reporion\Exception\AiException;
use Reporion\Http\ApiResponse;
use Reporion\Http\Request;
use Reporion\Http\Response;
use Reporion\Index\IndexInterface;
use Reporion\Service\Ai\Action;
use Reporion\Service\Ai\Actions;
use Reporion\Service\Ai\AiConfig;
use Reporion\Service\Ai\Assistant;
use Reporion\Service\Ai\EgressGuard;
use Reporion\Service\Ai\ReportSummary;
use Reporion\Service\EditorPage;
use Reporion\Service\TagDictionary;
use Reporion\Storage\StorageInterface;
use Reporion\Support\Rads;
use Reporion\Support\TagList;
use Throwable;

/**
 * The assistant over HTTP (roadmap phase 15c):
 *
 * - `POST /api/v1/ai/complete {path, action, text | source: "page", label?, exam?, prompt?, with?, form? | document?, stream?}`
 *   A `path` with no page yet (the caller may write there) is the page `form` or `document` makes, never written.
 *   `with`, a pid: {history} is that one study of the patient's (the compare screen's Delta)
 *   for a caller who may write the page (404 otherwise, invariant 9).
 *   With `stream: true` the answer comes as Server-Sent Events
 *   (`event: delta` `{"text"}` … then `event: done` `{ms, usage, context,
 *   provider}` or `event: error` `{code, message}`); otherwise one JSON
 *   `{result, ms, usage, context, provider}`. It never writes to the page (A3).
 * - `GET /api/v1/ai/providers`: whether the assistant is on, and where it
 *   goes (host · model, and whether that is outside this network), for a
 *   signed-in user.
 */
final class AiController
{
    private const MAX_TEXT = 200_000;

    public function __construct(
        private readonly AiConfig $config,
        private readonly Actions $actions,
        private readonly Assistant $assistant,
        private readonly StorageInterface $storage,
        private readonly IndexInterface $index,
        // `tags` answers are mapped onto its spellings (Support\TagList)
        private readonly ?TagDictionary $tagDictionary = null,
        // The page an editor is open on, saved or not
        private readonly ?EditorPage $editorPage = null,
    ) {
    }

    public function complete(Request $request, ?User $principal): Response
    {
        $fields = $request->json();
        $path = \is_string($fields['path'] ?? null) ? trim($fields['path'], ': ') : '';
        // The page as stored, or before its first Save the page the editor is making (Service\EditorPage):
        // `form`, the editor's form as its autosave sends it, or `document`, a whole raw page (an API
        // caller trying a template on notes, 2026-10-24), gives such a page its frontmatter; `form` wins
        $page = $principal !== null && $path !== '' && $principal->canWrite($path)
            ? ($this->editorPage ?? new EditorPage($this->index, $this->storage))->resolve(
                $path,
                $principal,
                \is_string($fields['form'] ?? null) ? mb_substr($fields['form'], 0, 2 * self::MAX_TEXT) : '',
                \is_string($fields['document'] ?? null) ? mb_substr($fields['document'], 0, 2 * self::MAX_TEXT) : '',
            )
            : null;
        if ($page === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        if (!$this->config->isConfigured()) {
            return ApiResponse::error(503, 'not_configured', 'The assistant is not configured.');
        }
        $action = $this->actions->find($path, \is_string($fields['action'] ?? null) ? $fields['action'] : '');
        if ($action === null) {
            return ApiResponse::error(404, 'unknown_action', 'No such assistant action for this page.');
        }
        // `source: "page"`: the saved text rather than one the browser sends
        // (the report view's Summarize button has no textarea to send from)
        $fromPage = ($fields['source'] ?? null) === 'page';
        $text = $fromPage ? $page->body : (\is_string($fields['text'] ?? null) ? $fields['text'] : '');
        if (mb_strlen($text) > self::MAX_TEXT) {
            return ApiResponse::error(413, 'too_long', 'The text is too long for the assistant.');
        }
        $label = \is_string($fields['label'] ?? null) && preg_match('/^[\p{L}\p{N} ]{1,40}$/u', $fields['label']) === 1 ? $fields['label'] : 'text';
        // The report's summary: one phrase from every conclusion, each under its exam (Service\Ai\ReportSummary)
        if ($fromPage && $action->id === 'summary') {
            ['text' => $text, 'source' => $label] = ReportSummary::text($page);
        }
        $exam = \is_int($fields['exam'] ?? null) && $fields['exam'] > 0 ? $fields['exam'] : null;
        $custom = \is_string($fields['prompt'] ?? null) ? mb_substr($fields['prompt'], 0, 4000) : '';
        $with = \is_string($fields['with'] ?? null) && $fields['with'] !== '' ? mb_substr($fields['with'], 0, 64) : null;
        $run = fn (\Closure $emit): array => $this->assistant->run($action, $page, $text, $label, $exam, $custom, $principal, $request, $emit, $with);

        if (($fields['stream'] ?? false) !== true) {
            // Room for Assistant's retries
            @set_time_limit(Assistant::maxSeconds($this->config->longestTimeout()) + 30);
            try {
                $done = $run(static function (string $piece): void {
                });
            } catch (AiException $e) {
                return self::error($e);
            }

            return ApiResponse::json(['result' => $done['result']] + $this->parsed($action, $done['result'], $text) + self::details($done));
        }

        return Response::eventStream(function () use ($run, $action, $text): void {
            set_time_limit(Assistant::maxSeconds($this->config->longestTimeout()) + 30);
            $send = static function (string $event, array $data): void {
                echo 'event: ' . $event . "\n" . 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            };
            try {
                $done = $run(static fn (string $piece) => $send('delta', ['text' => $piece]));
                $send('done', $this->parsed($action, $done['result'], $text) + self::details($done));
            } catch (AiException $e) {
                $send('error', ['code' => $e->reason, 'message' => self::message($e)]);
            } catch (Throwable $e) {
                error_log(\sprintf('%s at %s:%d', $e::class, $e->getFile(), $e->getLine()));
                $send('error', ['code' => 'internal', 'message' => self::message(new AiException('internal'))]);
            }
        });
    }

    public function providers(Request $request, ?User $principal): Response
    {
        if ($principal === null) {
            return ApiResponse::error(404, 'not_found', 'Not found.');
        }
        $external = null;
        if ($this->config->endpoint !== '') {
            try {
                $external = (new EgressGuard())->isExternal($this->config->endpoint);
            } catch (AiException) {
                $external = null;
            }
        }

        return ApiResponse::json(['data' => $this->config->isConfigured() ? [[
            'type' => 'openai-compatible',
            'host' => (string) parse_url($this->config->endpoint, PHP_URL_HOST),
            'model' => $this->config->model,
            'external' => $external,
        ]] : []]);
    }

    /**
     * What an answer means for a field, said once here rather than in each
     * script: for `tags`, the list to store (Support\TagList: empty is none),
     * with the RADS categories the text states (Support\Rads, phase 34h)
     * added after the cap
     *
     * @return array{tags?: list<string>}
     */
    private function parsed(Action $action, string $result, string $text): array
    {
        return $action->id === 'tags' ? ['tags' => Rads::merge(TagList::parse($result, $this->tagDictionary?->all() ?? []), Rads::tags($text))] : [];
    }

    /**
     * What the rail's "Last call" shows: time, tokens, the model, tries, and the failover when the
     * first server could not answer. Counts and names only, never text.
     *
     * @param array{ms: int, usage: array<string, int>, contextSet: list<string>, provider: string, attempt: int, failover: ?array{from: string, to: string, reason: string}} $done
     *
     * @return array<string, mixed>
     */
    private static function details(array $done): array
    {
        return ['ms' => $done['ms'], 'usage' => $done['usage'], 'context' => $done['contextSet'], 'provider' => $done['provider'], 'attempt' => $done['attempt']]
            + ($done['failover'] !== null ? ['failover' => $done['failover']] : []);
    }

    public static function error(AiException $e): Response
    {
        $status = match ($e->reason) {
            'busy', 'rate_limited' => 429,
            'identifier_leak', 'no_template' => 422,
            'not_configured', 'egress_denied', 'egress_region', 'bad_endpoint' => 503,
            default => 502,
        };

        return ApiResponse::error($status, $e->reason, self::message($e));
    }

    /**
     * What the user reads: our sentence for the reason, then the server's
     * own words when it answered with an error: to the signed-in user who
     * sent the request only; the audit line keeps just the reason and status
     */
    public static function message(AiException $e): string
    {
        $key = 'ai.err.' . $e->reason;
        $message = t($key) !== $key ? t($key) : t('ai.err.provider_error');

        return $e->detail !== '' ? $message . ' (' . $e->detail . ')' : $message;
    }
}
