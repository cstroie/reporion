<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Service\Ai;

use DateTimeImmutable;
use Reporion\Auth\User;
use Reporion\Exception\AiException;
use Reporion\Index\IndexInterface;
use Reporion\Service\Checklists;
use Reporion\Service\PriorStudy;
use Reporion\Service\TagDictionary;
use Reporion\Storage\PageRecord;
use Reporion\Storage\StorageInterface;
use Reporion\Support\Citation;
use Reporion\Support\Conclusion;
use Reporion\Support\Exams;
use Reporion\Support\MetaText;
use Reporion\Support\PageTitle;
use Reporion\Support\ReportName;
use Reporion\Support\ReportPath;
use RuntimeException;

/**
 * The one place a prompt is put together (D15). An action's placeholders
 * are filled from the report and what it points to: its template, its
 * first prior, examples: each only if the caller can read it (invariant
 * 6), each de-identified (Redactor), and the result checked once more
 * before it may leave: an identifier still in it and nothing is sent
 * (`identifier_leak`, invariant 8). No frontmatter is ever sent, not the
 * report's, not a template's, prior's or prompt page's: pages go in by
 * their body, and every text is stripped of any `---` block besides.
 *
 * Placeholders (DokuLLM's, and the report's details): {text} {template} {checklist}
 * {previous} {previous_date} (the first of `priors`, else: phase 34c: the
 * patient's latest earlier report of the same modality and region) {current_date} {current_time} {snippets}
 * {examples} {exam} {modality} {region} {age} {sex} {prompt} {action}
 * {history}: the patient's other reports the caller can read, the latest
 * HISTORY_MAX, oldest first, each with its date and exam (2026-10-07, the
 * timeline's `evolution` prompt). With none, `evolution` is not sent at
 * all: its answer is NO_HISTORY, said here (2026-10-08). With a `$with`
 * pid (the report-vs-prior compare, phase 17a) only that one study, and
 * only when it is among them: another patient's or an unreadable one
 * counts as none.
 * {language}: the language reports are written in (D26), for prompts
 * ported from DokuLLM.
 * {vocabulary}: the tag dictionary's tags (Admin → Tags), comma separated,
 * for the `tags` prompt to choose from (2026-10-08).
 * {diff}: the same text as {text}, by the name the `commit` prompt uses:
 * the change a Save is about to write (Support\CommitDiff, 2026-10-10).
 * {recall}: the passages of finished reports the caller can read that
 * describe the line in {text}, their own first, never this patient's,
 * de-identified (Service\Recall, D50: the `recall-expand` and
 * `recall-missing` prompts, 2026-10-18).
 *
 * Text that is data: the report, a template, a prior, an example: has its
 * `<` and `>` escaped (`&lt;` `&gt;`) before it goes in (2026-10-08): a page
 * that is itself a prompt, or a report with `<report>` in it, cannot open
 * or close the prompt's own blocks. Assistant turns them back in the
 * answer. Placeholders are filled in one pass: a `{language}` inside a
 * report is never replaced.
 *
 * Every user message about a report starts with the patient header: age and sex, the
 * indication, the exam in front: whatever the prompt page asks for. Never
 * the name, not even its initials (D1). Not `commit`'s: a revision note is
 * about the change, and its small model is better without (2026-10-10).
 */
final class Context
{
    /** The most of the patient's other reports {history} takes, the latest */
    public const HISTORY_MAX = 8;

    /** The language of report content (D26), for {language} */
    public const LANGUAGE = 'Romanian';

    /** `evolution`'s answer when the patient has no other report to compare with */
    public const NO_HISTORY = 'Date imagistice insuficiente pentru evaluarea evoluției.';

    public function __construct(
        private readonly StorageInterface $storage,
        private readonly IndexInterface $index,
        private readonly ?Examples $examples = null,
        private readonly ?TagDictionary $tags = null,
        /** {recall}: passages for one line (Service\Recall, D50) */
        private readonly ?Examples $recall = null,
        // The library's language for a notebook or source with no `language` of its own (Admin → Library)
        private readonly string $libraryLanguage = 'ro',
    ) {
    }

    /**
     * @param string $text      what the editor sends: the selection, the exam in front, or the text
     * @param string $textLabel what that is, for "Context sent" ("exam 2", "selection", "text")
     * @param ?int   $exam      the exam in front on a multi-exam report (1-based), for {exam}
     * @param ?string $with     narrows {history} to this one study's pid
     *
     * @throws AiException identifier_leak, or no_template: the prompt uses {template} and the exam has none to read
     */
    public function build(Action $action, PageRecord $page, string $text, ?User $principal, string $textLabel = 'text', ?int $exam = null, string $customPrompt = '', ?string $with = null): Prompt
    {
        $fm = $page->frontmatter;
        $redactor = new Redactor();
        $redactor->learn($fm, $page->path, $page->body);
        $contextSet = [$textLabel];

        // The exam in front: its own template and region. The modality and the day are the report's:
        // every exam of a report shares them (Support\Exams)
        $all = Exams::of($fm);
        $own = $all[max(0, ($exam ?? 1) - 1)] ?? $all[0];
        $shared = Exams::report($fm);
        $examValue = static fn (string $key): mixed => $own[$key] ?? null;

        $vars = [
            'text' => $redactor->redact($text, $fm),
            'action' => $action->id,
            'current_date' => $shared['date'] ?: date('Y-m-d'),
            'current_time' => date('H:i'),
            'language' => self::LANGUAGE,
            'exam' => $this->exam($fm, $exam),
            'modality' => implode(', ', $shared['modality']),
            'region' => implode(', ', array_map('strval', (array) ($examValue('region') ?? []))),
            'age' => $this->age($fm),
            'sex' => match (\is_array($fm['patient'] ?? null) ? ($fm['patient']['sex'] ?? '') : '') {
                'F' => 'feminin',
                'M' => 'masculin',
                default => '',
            },
        ];

        $wants = static fn (string $name): bool => str_contains($action->prompt, '{' . $name . '}') || str_contains($action->system, '{' . $name . '}');

        $vars['template'] = '( fără șablon )';
        if ($wants('template')) {
            // A prompt that asks for the template is not sent without one: the exam names none, or the
            // page is gone or not the caller's to read (nothing reaches a model)
            $template = $this->readable(MetaText::text($examValue('template')), $principal);
            if ($template === null) {
                throw new AiException('no_template');
            }
            $redactor->learn($template->frontmatter, $template->path);
            $vars['template'] = $redactor->redact($template->body, $template->frontmatter);
            $contextSet[] = 'template';
        }

        // Phase 26: the exam in front's template checklist: a template's words, no patient in them
        $vars['checklist'] = '( fără listă de verificare )';
        if ($wants('checklist')) {
            $list = (new Checklists($this->storage, $this->index))->textFor($fm, max(0, ($exam ?? 1) - 1), $principal);
            if ($list !== '') {
                $vars['checklist'] = $redactor->redact($list);
                $contextSet[] = 'checklist';
            }
        }

        // The patient's other studies, asked of the index once for {previous} and {history} both
        $studies = null;
        $patientStudies = function () use (&$studies, $page, $principal): array {
            return $studies ??= $this->patientStudies($page, $principal);
        };

        $vars['previous'] = '( fără examinare anterioară )';
        $vars['previous_date'] = '';
        if ($wants('previous')) {
            $priors = new PriorStudy($this->storage, $this->index);
            $prior = $priors->named($page, $principal);
            $label = 'prior';
            // No prior named in `priors`: the patient's latest earlier report of
            // the same modality and region the caller can read (phase 34c): said
            // as `prior (auto)`, so the rail shows which kind was used
            if ($prior === null) {
                $prior = $priors->auto($page, $patientStudies(), $own);
                $label = 'prior (auto)';
            }
            if ($prior !== null) {
                $redactor->learn($prior->frontmatter, $prior->path, $prior->body);
                $vars['previous'] = $redactor->redact($prior->body, $prior->frontmatter);
                $vars['previous_date'] = MetaText::date($prior->frontmatter['study_date'] ?? null, 'Y-m-d');
                $contextSet[] = $label;
            }
        }

        $vars['history'] = '( fără examinări anterioare )';
        if ($wants('history')) {
            $blocks = $this->history($page, $patientStudies(), $redactor, $with);
            if ($blocks !== []) {
                $vars['history'] = implode("\n", $blocks);
                $contextSet[] = \count($blocks) . ' priors';
            } elseif ($action->id === 'evolution') {
                // One study is no evolution: nothing to ask a model
                return new Prompt('', '', [$textLabel, 'no priors'], $action->model, self::NO_HISTORY, $action->maxTokens, $action->timeout);
            }
        }

        $vars['examples'] = '( fără exemple )';
        if ($wants('examples')) {
            $blocks = [];
            foreach ((array) ($fm['ai_examples'] ?? []) as $examplePath) {
                $example = \is_string($examplePath) ? $this->readable($examplePath, $principal) : null;
                if ($example !== null) {
                    $redactor->learn($example->frontmatter, $example->path, $example->body);
                    $blocks[] = '<exemplu id="' . (\count($blocks) + 1) . '">' . "\n" . self::escape($redactor->redact($example->body, $example->frontmatter)) . "\n</exemplu>";
                }
            }
            if ($blocks !== []) {
                $vars['examples'] = implode("\n", $blocks);
                $contextSet[] = \count($blocks) . ' examples';
            }
        }

        // The words other reports are searched by: the de-identified text, its placeholders taken out,
        // so the patient's own name is never a search term (it found their namesakes' reports first)
        $searchText = (string) preg_replace('/\[\p{L}+\]/u', ' ', $vars['text']);

        $vars['snippets'] = '( fără exemple )';
        if ($wants('snippets') && $this->examples !== null) {
            $snippets = $this->examples->for($page, $searchText, $principal, $redactor);
            if ($snippets !== []) {
                $vars['snippets'] = implode("\n", array_map(static fn (string $s, int $i): string => '<exemplu id="' . ($i + 1) . '">' . "\n" . self::escape($s) . "\n</exemplu>", $snippets, array_keys($snippets)));
                $contextSet[] = \count($snippets) . ' snippets';
            }
        }

        // D50: the passages that describe the line in {text}, the doctor's own first
        $vars['recall'] = '( fără pasaje )';
        if ($wants('recall') && $this->recall !== null) {
            $passages = $this->recall->for($page, $searchText, $principal, $redactor);
            if ($passages !== []) {
                $vars['recall'] = implode("\n", array_map(static fn (string $s, int $i): string => '<exemplu id="' . ($i + 1) . '">' . "\n" . self::escape($s) . "\n</exemplu>", $passages, array_keys($passages)));
                $contextSet[] = \count($passages) . ' recalled';
            }
        }

        $vars['vocabulary'] = '( fără vocabular )';
        if ($wants('vocabulary') && ($terms = array_keys($this->tags?->all() ?? [])) !== []) {
            $vars['vocabulary'] = implode(', ', array_map('strval', $terms));
            $contextSet[] = \count($terms) . ' vocabulary tags';
        }

        $vars['prompt'] = $redactor->redact($customPrompt);
        $vars['diff'] = $vars['text'];

        // A report's header only: a poem or a how-to has no patient and no exam
        $header = ReportPath::isReport($page->path) && $action->id !== 'commit' ? $this->header($fm, $vars, $redactor) : '';
        if ($header !== '') {
            $contextSet[] = 'patient details';
        }

        // A prompt page's body carries no frontmatter; a pasted-in block goes too
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = $header . self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        // The final guard: nothing identifying leaves, whatever the prompt pages say
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, ['header' => $header] + $vars);
        if ($late) {
            $contextSet[] = 'identifier removed at the last check';
        }
        $contextSet[] = 'no patient identifiers';

        return new Prompt($system, $user, $contextSet, $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * The final guard (invariant 8): an identifier learned from any source
     * still in the prompt (an older report's name, learned after the parts
     * before it were de-identified) is taken out of the whole prompt again,
     * which is then sent: the doctor cannot fix a snippet they never see.
     * Refused only when a second pass still finds one (leak()).
     *
     * @param array<string, mixed> $vars the placeholders' values
     *
     * @return array{0: string, 1: string, 2: bool} system, user, whether the second pass was needed
     *
     * @throws AiException identifier_leak
     */
    private static function lastCheck(Redactor $redactor, string $system, string $user, array $vars, bool $near = false): array
    {
        $leaks = static fn (string $t): bool => $near ? $redactor->leaksNear($t) : $redactor->leaks($t);
        if (!$leaks($system . "\n" . $user)) {
            return [$system, $user, false];
        }
        $clean = static fn (string $t): string => $near ? $redactor->redactNear($redactor->redact($t)) : $redactor->redact($t);
        [$system, $user] = [$clean($system), $clean($user)];
        if ($leaks($system . "\n" . $user)) {
            throw self::leak($redactor, $system . "\n" . $user, $vars, $near);
        }

        return [$system, $user, true];
    }

    /**
     * A request refused by the final guard, saying what was found and where:
     * the identifier as written, and the {placeholder} that brought it in
     * (else the prompt page's own text). That detail is shown only to the
     * user who asked (AiException::$detail): never audited or logged, since
     * it is a patient's name or number (invariant 8).
     *
     * @param array<string, mixed> $vars the placeholders' values
     */
    private static function leak(Redactor $redactor, string $text, array $vars, bool $near = false): AiException
    {
        $find = static fn (string $t): ?string => $near ? $redactor->leakedNear($t) : $redactor->leaked($t);
        $found = $find($text);
        $where = '';
        foreach ($vars as $name => $value) {
            if ($found !== null && \is_string($value) && $find($value) !== null && mb_stripos($value, $found) !== false) {
                $where = (string) $name;
                break;
            }
        }
        $detail = $found === null ? '' : ($where === ''
            ? t('ai.err.identifier_leak_prompt', [$found])
            : t($where === 'header' ? 'ai.err.identifier_leak_header' : 'ai.err.identifier_leak_in', [$found, $where]));

        return new AiException('identifier_leak', 'The prompt still held a patient identifier; nothing was sent', detail: $detail);
    }

    /**
     * "patient: 46y, female / indication: … / exam: …", each line only when known, then a blank line
     *
     * @param array<string, mixed>  $fm
     * @param array<string, string> $vars
     */
    private function header(array $fm, array $vars, Redactor $redactor): string
    {
        $sex = match (\is_array($fm['patient'] ?? null) ? ($fm['patient']['sex'] ?? '') : '') {
            'F' => 'female',
            'M' => 'male',
            default => '',
        };
        $patient = implode(', ', array_filter([$vars['age'] !== '' ? $vars['age'] . 'y' : '', $sex], static fn (string $s): bool => $s !== ''));
        $indication = trim((string) preg_replace('/\s+/u', ' ', $redactor->redact(Redactor::withoutFrontmatter(MetaText::text($fm['indication'] ?? null)), $fm)));
        $lines = array_filter([
            'patient' => $patient,
            'indication' => $indication,
            'exam' => $vars['exam'],
        ], static fn (string $s): bool => $s !== '');

        return $lines === [] ? '' : implode("\n", array_map(static fn (string $k, string $v): string => $k . ': ' . self::escape($v), array_keys($lines), $lines)) . "\n\n";
    }

    /** Placeholders whose value Context wraps in its own tags (each body escaped there), or the user's own words */
    private const UNESCAPED = ['history', 'examples', 'snippets', 'recall', 'prompt', 'question', 'sources'];

    /** @param array<string, string> $vars */
    private static function fill(string $template, array $vars): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static fn (array $m): string => \in_array($m[1], self::UNESCAPED, true) ? ($vars[$m[1]] ?? '') : self::escape($vars[$m[1]] ?? ''), $template);
    }

    /**
     * tags:review's prompt (2026-10-15): the tag vocabulary, no report.
     * {tags} is one tag per line with its page count, {vocabulary} the
     * dictionary's tags, {language} as ever. A tag is data typed by people
     * and models, so one that may name a patient never goes: a word of it
     * is a name word of a report's path (D1: `{yymmdd}-{name}`), or the
     * Redactor finds an identifier's shape in it (a CNP, an accession, a
     * report page name). Those are left out and counted in the context set
     * (`N tags withheld`); nothing about them is sent.
     *
     * @param array<string, int> $counts tag → pages, the tags to send
     *
     * @throws AiException identifier_leak, or no_template: the prompt uses {template} and the exam has none to read
     */
    public function vocabulary(Action $action, array $counts): Prompt
    {
        $names = $this->patientWords();
        $redactor = new Redactor();
        $lines = [];
        $withheld = 0;
        foreach ($counts as $tag => $n) {
            $tag = (string) $tag;
            $words = array_map(Redactor::fold(...), preg_split('/[^\p{L}]+/u', $tag, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if (array_intersect_key(array_flip($words), $names) !== [] || $redactor->redact($tag) !== $tag) {
                ++$withheld;
                continue;
            }
            $lines[] = $tag . ' (' . $n . ')';
        }
        $terms = array_keys($this->tags?->all() ?? []);
        $vars = [
            'tags' => implode("\n", $lines),
            'vocabulary' => $terms !== [] ? implode(', ', array_map('strval', $terms)) : '( fără vocabular )',
            'language' => self::LANGUAGE,
            'action' => $action->id,
        ];
        $contextSet = [\count($lines) . ' tags'];
        if ($withheld > 0) {
            $contextSet[] = $withheld . ' tags withheld';
        }
        $system = self::fill(Redactor::withoutFrontmatter($action->system), $vars);
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        if ($redactor->redact($vars['tags']) !== $vars['tags']) {
            throw new AiException('identifier_leak', 'The prompt still held a patient identifier; nothing was sent');
        }
        $contextSet[] = 'no patient identifiers';

        return new Prompt($system, $user, $contextSet, $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * Ask the archive's request (D53, 2026-10-19): a question and the
     * passages Service\ArchiveAsk found for it, about no one report.
     * {question} is the question; {sources} the passages as
     * `<source id="n" date="YYYY-MM-DD">` blocks, the numbers the answer
     * cites and the screen links. Each passage is de-identified by its own
     * report (Redactor::learn(), as {recall}); the question by all of them,
     * and a word of it that is a name word of a report's path (D1) goes as
     * `[nume]`: a question may name a patient, the prompt never does. The
     * final guard as ever: an identifier left and nothing is sent.
     *
     * @param list<array{n: int, path: string, text: string, study_date: ?string}> $sources
     * @param list<array{n: int, text: string, date: ?string, names: list<string>, cnp: string}> $passages texts from outside the wiki (the `ask.sources` hook: HippoBridge), numbered after $sources;
     *                                                                                          de-identified by the name and CNP each carries
     *
     * @throws AiException identifier_leak, or no_template: the prompt uses {template} and the exam has none to read
     */
    public function archive(Action $action, string $question, array $sources, array $passages = []): Prompt
    {
        // What the outside texts name is learned before anything is redacted
        [$redactor, $outside] = self::deidentifyPassages($passages);
        $blocks = [];
        foreach ($sources as $source) {
            $record = $this->study($source['path']);
            if ($record === null) {
                continue;
            }
            $redactor->learn($record->frontmatter, $record->path, $record->body);
            $text = trim($redactor->redact($source['text'], $record->frontmatter));
            if ($text === '') {
                continue;
            }
            $date = $source['study_date'] !== null ? ' date="' . self::escape($source['study_date']) . '"' : '';
            $blocks[] = '<source id="' . $source['n'] . '"' . $date . ">\n" . self::escape($text) . "\n</source>";
        }
        foreach ($outside as $passage) {
            $date = $passage['date'] !== null ? ' date="' . self::escape($passage['date']) . '"' : '';
            $blocks[] = '<source id="' . $passage['n'] . '"' . $date . ">\n" . self::escape($passage['text']) . "\n</source>";
        }

        return $this->archivePrompt($action, $question, $redactor, $blocks);
    }

    /**
     * Workup's synthesis (D63): the report's findings, conclusion and indication, and the four
     * gathered blocks numbered `[block.item]`, de-identified: the Redactor learns this report and
     * every report a block quotes before anything is redacted, then the prompt is checked for a
     * leak (nothing sent then). The guide's rows are public and go as they are. Placeholders:
     * {findings} {conclusion} {indication} {exam} {age} {sex} {blocks} {language} {current_date}.
     *
     * @param array<string, mixed> $facts  Service\Workup\Workup::facts()
     * @param array<string, mixed> $blocks Service\Workup\Workup::gather()
     *
     * @throws AiException identifier_leak
     */
    public function workup(Action $action, PageRecord $page, array $facts, array $blocks): Prompt
    {
        $redactor = new Redactor();
        $redactor->learn($page->frontmatter, $page->path, $page->body);
        foreach ([...$blocks['context']['studies'], ...$blocks['similar']] as $item) {
            $record = $this->study($item['path']);
            if ($record !== null) {
                $redactor->learn($record->frontmatter, $record->path, $record->body);
            }
        }
        $clean = fn (string $text): string => self::escape(trim(Redactor::scrubContacts($redactor->redact($text, $page->frontmatter))));
        $out = [];
        $lines = [];
        foreach ($blocks['library'] as $i => $p) {
            $lines[] = '[1.' . ($i + 1) . '] ' . ($p['key'] !== null ? '[@' . $p['key'] . '] ' : '') . self::escape($p['title']) . ($p['page'] !== null ? ' (p. ' . $p['page'] . ')' : '') . ': ' . $clean($p['text']);
        }
        $out[] = "<block id=\"1\" name=\"library\">\n" . ($lines !== [] ? implode("\n", $lines) : '(nimic)') . "\n</block>";
        $lines = [];
        foreach ($blocks['context']['studies'] as $i => $s) {
            $lines[] = '[2.' . ($i + 1) . '] ' . self::escape(trim($s['date'] . ' ' . $s['exam'])) . ($s['status'] === 'archived' ? ' (HIS)' : '') . ': ' . $clean($s['text']);
        }
        $out[] = "<block id=\"2\" name=\"context\">\n" . ($lines !== [] ? implode("\n", $lines) : '(niciun alt examen)') . "\n</block>";
        $lines = [];
        foreach ($blocks['similar'] as $i => $s) {
            $lines[] = '[3.' . ($i + 1) . '] ' . self::escape((string) ($s['modality'] ?? '')) . ': ' . $clean($s['text']) . ($s['conclusion'] !== '' ? ' — Concluzie: ' . $clean($s['conclusion']) : '');
        }
        $out[] = "<block id=\"3\" name=\"similar\">\n" . ($lines !== [] ? implode("\n", $lines) : '(nimic)') . "\n</block>";
        $lines = [];
        $n = 0;
        foreach ($blocks['next']['guide'] as $g) {
            $rows = array_map(static fn (array $x): string => '  - ' . $x['exam'] . ': ' . $x['indication'] . ($x['grade'] !== '' ? ' (' . $x['grade'] . ')' : '') . (($x['this'] ?? false) ? ' ← acest examen' : ''), $g['exams']);
            $comment = array_values(array_filter(array_column($g['exams'], 'comment')))[0] ?? '';
            $lines[] = '[4.' . ++$n . '] Ghid: ' . self::escape($g['chapter'] . ' — ' . $g['title']) . "\n" . self::escape(implode("\n", $rows)) . ($comment !== '' ? "\n  " . self::escape(mb_substr($comment, 0, 500)) : '');
        }
        foreach ($blocks['next']['protocols'] as $p) {
            $lines[] = '[4.' . ++$n . '] Protocol: ' . self::escape($p['title']) . ': ' . $clean($p['text']);
        }
        $out[] = "<block id=\"4\" name=\"next\">\n" . ($lines !== [] ? implode("\n", $lines) : '(nimic)') . "\n</block>";

        $fm = $page->frontmatter;
        $vars = [
            'findings' => $clean($facts['findings']),
            'conclusion' => $clean($facts['conclusion']),
            'indication' => $clean($facts['indication']),
            'exam' => self::escape(ReportName::examTitle($fm)),
            'age' => $facts['age'] !== null ? (string) $facts['age'] : '',
            'sex' => \is_array($fm['patient'] ?? null) && \is_string($fm['patient']['sex'] ?? null) ? $fm['patient']['sex'] : '',
            'blocks' => implode("\n\n", $out),
            'language' => self::LANGUAGE,
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);
        $counts = [\count($blocks['library']), \count($blocks['context']['studies']), \count($blocks['similar']), $n];

        return new Prompt($system, $user, ['workup ' . implode('/', $counts), 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * The Dossier's request (D64): a patient's folder, read page by page (OCR for scans), and the
     * report it is for. The Redactor learns the report (its name in every field, its CNP, its path)
     * and takes them out of the folder's text, then OCR's near misses (Redactor::redactNear()),
     * every CNP-shaped number and contact details; the prompt is checked again, OCR slips included,
     * and nothing is sent on a leak. Placeholders: {dossier} {pages} {exam} {indication} {age}
     * {sex} {language} {current_date}.
     *
     * @param array<string, mixed> $facts Service\Workup\Workup::facts()
     * @param list<string>         $pages the folder's text, a page each
     *
     * @throws AiException identifier_leak
     */
    public function dossier(Action $action, PageRecord $page, array $facts, array $pages): Prompt
    {
        $redactor = new Redactor();
        $redactor->learn($page->frontmatter, $page->path, $page->body);
        // fill() escapes every placeholder: the text goes in as it is cleaned, the pages marked `=== p. N ===`
        $clean = static fn (string $text): string => trim(Redactor::scrubContacts($redactor->redactNear($redactor->redact($text))));
        $out = [];
        foreach ($pages as $i => $text) {
            $text = trim((string) preg_replace(["/[ \t]+/", "/\n{3,}/"], [' ', "\n\n"], $text));
            if ($text !== '') {
                $out[] = '=== p. ' . ($i + 1) . " ===\n" . $clean($text);
            }
        }
        $fm = $page->frontmatter;
        $vars = [
            'dossier' => implode("\n", $out),
            'pages' => (string) \count($pages),
            'exam' => ReportName::examTitle($fm),
            'indication' => $clean($facts['indication']),
            'age' => $facts['age'] !== null ? (string) $facts['age'] : '',
            'sex' => \is_array($fm['patient'] ?? null) && \is_string($fm['patient']['sex'] ?? null) ? $fm['patient']['sex'] : '',
            'language' => self::LANGUAGE,
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars, near: true);

        return new Prompt($system, $user, ['dossier ' . \count($out) . '/' . \count($pages) . ' pages', 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * The passages as the prompt gets them: every name and CNP they carry
     * learned first, then each text redacted and scrubbed of contact details
     * (Redactor::scrubContacts()); one left empty is dropped. Also
     * what the screen shows of them (Controller\AskController), so the text a
     * caller reads is the text the model read.
     *
     * @param list<array{n: int, text: string, date: ?string, names: list<string>, cnp: string, extra?: list<string>}> $passages `extra`: other identifiers the source states (address, phone…)
     *
     * @return array{0: Redactor, 1: list<array{n: int, text: string, date: ?string, names: list<string>, cnp: string}>}
     */
    public static function deidentifyPassages(array $passages): array
    {
        $redactor = new Redactor();
        foreach ($passages as $passage) {
            $redactor->learn(['patient' => ['name' => implode(' ', $passage['names']), 'cnp' => $passage['cnp']]], '');
            $redactor->learnExact($passage['extra'] ?? []);
        }
        $clean = [];
        foreach ($passages as $passage) {
            $text = trim(Redactor::scrubContacts($redactor->redact($passage['text'])));
            if ($text !== '') {
                $clean[] = ['text' => $text] + $passage;
            }
        }

        return [$redactor, $clean];
    }

    /**
     * A question (or an earlier answer) as it may leave the box (to the
     * embedding server, to a model): a word that is a name word of a report's path as `[nume]`, any
     * identifier-shaped string out (Redactor). Nothing is learned from sources
     * here, so a name only a HIS holds is not known: the sentence-start guard of
     * Ask HippoBridge and the final check of archive() cover what this cannot.
     */
    public function safeQuestion(string $question): string
    {
        $names = $this->patientWords();
        $question = (string) preg_replace_callback('/\p{L}+/u', static fn (array $m): string => isset($names[Redactor::fold($m[0])]) ? '[nume]' : $m[0], $question);

        return trim((new Redactor())->redact($question));
    }

    /**
     * One line of the audio overview's script as it may go to the speech model (docs/library.md,
     * phase 8): de-identified as a source's text is for a prompt (source()), contact details
     * scrubbed, `<`/`>` and markdown marks out (they would be read aloud), the final guard: a line
     * that still holds an identifier is never sent
     *
     * @throws AiException identifier_leak
     */
    public function speechText(string $line): string
    {
        return self::speakable($line);
    }

    /**
     * speechText() without an instance (the audiobook's CLI): de-identified, citations and markup
     * dropped, refused when an identifier is left
     *
     * @throws AiException identifier_leak
     */
    public static function speakable(string $line): string
    {
        $redactor = new Redactor();
        $text = trim(Redactor::scrubContacts($redactor->redact($line)));
        $text = trim((string) preg_replace(['/\[@[^\]]*\]/u', '/[*_`#<>]+/u', '/\s+/u', '/\s+([.,;:!?])/u'], ['', '', ' ', '$1'], $text));
        if ($redactor->leaks($text)) {
            throw new AiException('identifier_leak', 'A line of the script still held a patient identifier; nothing was sent');
        }

        return $text;
    }

    /** The languages a notebook or source may be answered in (frontmatter `language`, `library.language`), by their two-letter code */
    public const LANGUAGES = ['ro' => 'Romanian', 'en' => 'English', 'fr' => 'French', 'de' => 'German', 'es' => 'Spanish', 'it' => 'Italian', 'hu' => 'Hungarian'];

    /** The name of a page's `language` for {language}; Romanian, the owner's default (docs/library.md), for none or an unknown one */
    /** {language} for $code: the page's own, else the library's (`library.language`), else Romanian */
    public function language(mixed $code): string
    {
        $code = \is_string($code) && trim($code) !== '' ? $code : $this->libraryLanguage;

        return self::languageName($code);
    }

    public static function languageName(mixed $code): string
    {
        $code = \is_string($code) ? strtolower(substr(trim($code), 0, 2)) : '';

        return self::LANGUAGES[$code] ?? self::LANGUAGES['ro'];
    }

    /**
     * A library source's analysis (docs/library.md, phase 5): the article's text, or one part of it
     * ({part}, {words}: the first step of a source too long for one request) or the notes made of
     * its parts. {source} and {text} are the text; {title}, {citation} the bibliographic facts.
     * Literature is not patient data, but it is de-identified like any text that leaves: contact
     * details (an author's e-mail, a phone) and identifier shapes out, the final guard as ever.
     *
     * @param string $part  "2 of 5" for a part, else ''
     * @param string $label what it is, for "Context sent": "source text", "source part 2 of 5", "source notes"
     * @param mixed  $language the language to write in when not the source page's own (a notebook's, for Studio's notes)
     *
     * @throws AiException identifier_leak
     */
    public function source(Action $action, PageRecord $page, string $text, string $label = 'source text', string $part = '', int $words = 0, mixed $language = null): Prompt
    {
        $redactor = new Redactor();
        $redactor->learn($page->frontmatter, $page->path, $page->body);
        $clean = Redactor::scrubContacts($redactor->redact($text));
        $csl = \is_array($page->frontmatter['csl'] ?? null) ? $page->frontmatter['csl'] : [];
        $vars = [
            'source' => $clean,
            'text' => $clean,
            'title' => trim($redactor->redact(\is_string($page->frontmatter['title'] ?? null) ? $page->frontmatter['title'] : PageTitle::of($page->frontmatter, $page->body))),
            'citation' => $redactor->redact(Citation::vancouver($csl)),
            'part' => $part,
            'words' => (string) $words,
            'language' => $this->language($language ?? $page->frontmatter['language'] ?? null),
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);

        return new Prompt($system, $user, [$label, 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * Ask the notebook's request (docs/library.md, phase 5): a question and the passages of the
     * notebook's page and of the sources it cites, as `<source id="n" key="…" page="…">` blocks
     * (the notebook's own with `kind="notebook"` and no key), de-identified like any text that
     * leaves. {question} goes through safeQuestion().
     *
     * Also Ask the library's (2026-11-02, the `ask-library` prompt), with the earlier turns in {history}.
     *
     * @param list<array{n: int, key: ?string, title: string, page: ?int, text: string}> $sources
     * @param ?string $language the notebook's `language` (Context::languageName())
     * @param list<array{question: string, answer: string}> $history
     *
     * @throws AiException identifier_leak
     */
    public function notebook(Action $action, string $question, array $sources, mixed $language = null, array $history = []): Prompt
    {
        $redactor = new Redactor();
        $blocks = self::sourceBlocks($sources, $redactor);
        $vars = [
            'question' => self::escape($this->safeQuestion($question)),
            // Ask the library's earlier turns (2026-11-02), as expand() gives them
            'history' => $this->historyBlock($history),
            'sources' => $blocks !== [] ? implode("\n", $blocks) : '( no sources )',
            'language' => $this->language($language),
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);

        return new Prompt($system, $user, [\count($blocks) . ' sources', 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * A Studio request (docs/library.md, phase 6): the notebook's sources (whole, condensed or
     * passages) as notebook() gives them in {sources}, the notebook's title in {title}, for
     * `studio-check` the page's own text in {page}, for `studio-compare` the writer's questions in
     * {questions} (numbered lines), for `studio-template` the writer's topic in {topic} (the
     * notebook's title when none). All de-identified like any text that leaves.
     *
     * @param list<array{n: int, key: ?string, title: string, page: ?int, text: string}> $sources
     * @param list<string> $questions
     *
     * @throws AiException identifier_leak
     */
    public function studio(Action $action, string $title, array $sources, mixed $language, string $page = '', array $questions = [], string $topic = ''): Prompt
    {
        $redactor = new Redactor();
        $blocks = self::sourceBlocks($sources, $redactor);
        $numbered = [];
        foreach (array_values($questions) as $i => $question) {
            $numbered[] = ($i + 1) . '. ' . self::escape($this->safeQuestion($question));
        }
        $vars = [
            'sources' => $blocks !== [] ? implode("\n", $blocks) : '( no sources )',
            'title' => self::escape(trim($redactor->redact($title))),
            // A template's subject in the writer's words; the notebook's title when none
            'topic' => self::escape($this->safeQuestion(trim($topic) !== '' ? $topic : $title)),
            'page' => self::escape(trim(Redactor::scrubContacts($redactor->redact($page)))),
            'questions' => implode("\n", $numbered),
            'count' => (string) \count($numbered),
            'language' => $this->language($language),
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);
        $set = [\count($blocks) . ' sources'];
        if ($page !== '') {
            $set[] = 'page text';
        }

        return new Prompt($system, $user, [...$set, 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * Sources as `<source id="n" key="…" page="…" title="…">` blocks, the notebook's own with
     * `kind="notebook"` and no key; an empty one left out
     *
     * @param list<array{n: int, key: ?string, title: string, page: ?int, text: string}> $sources
     *
     * @return list<string>
     */
    private static function sourceBlocks(array $sources, Redactor $redactor): array
    {
        $blocks = [];
        foreach ($sources as $source) {
            $text = trim(Redactor::scrubContacts($redactor->redact($source['text'])));
            if ($text === '') {
                continue;
            }
            $attributes = ' id="' . $source['n'] . '"'
                . ($source['key'] !== null ? ' key="' . self::escape($source['key']) . '"' : ' kind="notebook"')
                . ($source['page'] !== null ? ' page="' . $source['page'] . '"' : '')
                . ' title="' . self::escape(str_replace('"', "'", $redactor->redact($source['title']))) . '"';
            $blocks[] = '<source' . $attributes . ">\n" . self::escape($text) . "\n</source>";
        }

        return $blocks;
    }

    /**
     * Ask the notebook's search words (the `notebook-terms` prompt): the question, de-identified
     *
     * @throws AiException identifier_leak
     */
    public function notebookTerms(Action $action, string $question): Prompt
    {
        $redactor = new Redactor();
        $vars = ['question' => self::escape($this->safeQuestion($question)), 'language' => $this->language(null), 'current_date' => date('Y-m-d'), 'action' => $action->id];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);

        return new Prompt($system, $user, ['question', 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * Ask the archive's first step (D53): the `ask-expand` prompt, the
     * question and the earlier turns of the conversation (each a question and
     * its answer, held by the browser): all de-identified here, the answers'
     * `[n]` citations out (they number sources of that turn, not this one).
     *
     * @param list<array{question: string, answer: string}> $history oldest first
     */
    public function expand(Action $action, string $question, array $history): Prompt
    {
        $vars = [
            'question' => self::escape($this->safeQuestion($question)),
            'history' => $this->historyBlock($history),
            'language' => self::LANGUAGE,
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $redactor = new Redactor();
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);

        return new Prompt($system, $user, [\count($history) . ' turns', 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /**
     * Earlier turns as `<history><turn>…</turn></history>`, each de-identified (safeQuestion()), old
     * citations (`[3]`, `[@key, p. 4]`) taken out; '' for none
     *
     * @param list<array{question: string, answer: string}> $history
     */
    private function historyBlock(array $history): string
    {
        $turns = [];
        foreach ($history as $turn) {
            $answer = trim((string) preg_replace(['/\s*\[\d{1,2}\]/u', '/\s*\[@[^\]]{1,200}\]/u'], '', $turn['answer']));
            $turns[] = "<turn>\n<question>" . self::escape($this->safeQuestion($turn['question'])) . "</question>\n<answer>" . self::escape($this->safeQuestion($answer)) . "</answer>\n</turn>";
        }

        return $turns !== [] ? "<history>\n" . implode("\n", $turns) . "\n</history>" : '';
    }

    /**
     * archive()'s end: the question
     * de-identified by everything learned and by the report path words, the
     * prompt filled, the final guard
     *
     * @param list<string> $blocks
     */
    private function archivePrompt(Action $action, string $question, Redactor $redactor, array $blocks): Prompt
    {
        $names = $this->patientWords();
        $question = (string) preg_replace_callback('/\p{L}+/u', static fn (array $m): string => isset($names[Redactor::fold($m[0])]) ? '[nume]' : $m[0], $question);
        $vars = [
            'question' => self::escape(trim($redactor->redact($question))),
            'sources' => $blocks !== [] ? implode("\n", $blocks) : '( fără surse )',
            'language' => self::LANGUAGE,
            'current_date' => date('Y-m-d'),
            'action' => $action->id,
        ];
        $system = $redactor->redact(self::fill(Redactor::withoutFrontmatter($action->system), $vars));
        $user = self::fill(Redactor::withoutFrontmatter($action->prompt), $vars);
        [$system, $user, $late] = self::lastCheck($redactor, $system, $user, $vars);

        return new Prompt($system, $user, [\count($blocks) . ' sources', 'no patient identifiers'], $action->model, maxTokens: $action->maxTokens, timeout: $action->timeout);
    }

    /** @var array<string, true>|null the name words of the report paths, folded */
    private ?array $patientWords = null;

    /** @return array<string, true> every name word (three letters or more) of a report's path, folded: read once */
    private function patientWords(): array
    {
        if ($this->patientWords !== null) {
            return $this->patientWords;
        }
        $words = [];
        foreach ($this->storage->allPaths() as $path) {
            if (!ReportPath::isReport($path)) {
                continue;
            }
            $segments = explode(':', $path);
            $slug = explode('-', (string) end($segments));
            array_shift($slug);
            foreach ($slug as $word) {
                if (\strlen($word) >= 3 && ctype_alpha($word)) {
                    $words[Redactor::fold($word)] = true;
                }
            }
        }

        return $this->patientWords = $words;
    }

    /**
     * The fixed one-line request Admin → AI's *Test* sends to each alias of a
     * server (phase 33c): no page, no patient, nothing of the archive: made
     * here all the same, since a Prompt comes from nowhere else (D15)
     */
    public static function probe(string $tier): Prompt
    {
        return new Prompt('You are a connection test. Reply with the single word OK.', 'Reply with OK.', ['test'], $tier);
    }

    /** Data that cannot open or close a prompt block */
    public static function escape(string $text): string
    {
        return strtr($text, ['<' => '&lt;', '>' => '&gt;']);
    }

    /**
     * The patient's other reports for {history}: the latest HISTORY_MAX the
     * caller can read, oldest first, each body de-identified and tagged with
     * its date and exam: never its path, accession or name
     *
     * @param list<array<string, mixed>> $studies patientStudies()
     *
     * @return list<string>
     */
    private function history(PageRecord $page, array $studies, Redactor $redactor, ?string $with = null): array
    {
        // The index gives them latest first: only the HISTORY_MAX kept are read from disk
        $others = [];
        foreach ($studies as $study) {
            if (\count($others) >= self::HISTORY_MAX) {
                break;
            }
            if ($with !== null && (string) ($study['pid'] ?? '') !== $with) {
                continue;
            }
            $other = (string) ($study['path'] ?? '') !== $page->path ? $this->study((string) $study['path']) : null;
            if ($other !== null) {
                $others[] = $other;
            }
        }
        $date = static fn (PageRecord $r): string => MetaText::date($r->frontmatter['study_date'] ?? null, 'Y-m-d');
        usort($others, static fn (PageRecord $a, PageRecord $b): int => $date($b) <=> $date($a));
        $others = array_reverse($others);
        $blocks = [];
        foreach ($others as $other) {
            $redactor->learn($other->frontmatter, $other->path, $other->body);
        }
        foreach ($others as $other) {
            $blocks[] = '<report date="' . MetaText::date($other->frontmatter['study_date'] ?? null, 'Y-m-d') . '" exam="'
                . self::escape(str_replace('"', "'", $redactor->redact(ReportName::examTitle($other->frontmatter), $other->frontmatter))) . '">' . "\n"
                . self::escape($redactor->redact(Redactor::withoutFrontmatter($other->body), $other->frontmatter)) . "\n</report>";
        }

        return $blocks;
    }

    /**
     * The patient's reports the caller can list (PatientStudies, the
     * timeline's lookup), latest study first; none when the index does not
     * know the page
     *
     * @return list<array<string, mixed>>
     */
    private function patientStudies(PageRecord $page, ?User $principal): array
    {
        return (new PriorStudy($this->storage, $this->index))->studies($page, $principal);
    }

    /**
     * One of patientStudies()' rows, read from disk: the listing it came from
     * already applied the caller's visibility and grants (invariant 6), a
     * stricter rule than findByPath()'s, so no second lookup
     */
    private function study(string $path): ?PageRecord
    {
        if ($path === '') {
            return null;
        }
        try {
            return $this->storage->read($path);
        } catch (RuntimeException) {
            return null;
        }
    }

    /** A page the caller can read, read from disk; null otherwise */
    private function readable(string $path, ?User $principal): ?PageRecord
    {
        if ($path === '' || $this->index->findByPath($path, $principal) === null) {
            return null;
        }
        try {
            return $this->storage->read($path);
        } catch (RuntimeException) {
            return null;
        }
    }

    /** @param array<string, mixed> $fm */
    private function exam(array $fm, ?int $exam): string
    {
        $declared = Exams::declared($fm);
        if ($exam !== null && isset($declared[$exam - 1]) && $declared[$exam - 1]['title'] !== '') {
            return $declared[$exam - 1]['title'];
        }

        return ReportName::examTitle($fm);
    }

    /** @param array<string, mixed> $fm */
    private function age(array $fm): string
    {
        $born = \is_array($fm['patient'] ?? null) ? ($fm['patient']['born'] ?? null) : null;
        $year = MetaText::date($fm['study_date'] ?? null, 'Y');
        if (!is_numeric($born)) {
            return '';
        }
        $studyYear = ctype_digit($year) ? (int) $year : (int) (new DateTimeImmutable('now'))->format('Y');
        $age = $studyYear - (int) $born;

        return $age >= 0 && $age < 130 ? (string) $age : '';
    }

    /** The most characters of a report Similar reports embeds */
    public const EMBED_MAX = 2000;

    /**
     * What Similar reports embeds of a report (phase 34e): its conclusion
     * section(s), else its `summary`, else its text without the name
     * heading: de-identified like a prompt, with the exam title in front.
     * Null when there is nothing to embed, or an identifier is still in it
     * (nothing leaves, invariant 8).
     */
    public static function forEmbedding(PageRecord $page): ?string
    {
        return self::embeddingText($page)['text'];
    }

    /**
     * forEmbedding()'s text, and whether one was there but held back
     * because an identifier survived redaction (index:vectors counts those
     * apart from reports with nothing to embed)
     *
     * @return array{text: ?string, withheld: bool}
     */
    public static function embeddingText(PageRecord $page): array
    {
        $fm = $page->frontmatter;
        $redactor = new Redactor();
        $redactor->learn($fm, $page->path, $page->body);
        $conclusion = trim(implode("\n\n", Conclusion::texts($page->body)));
        $summary = MetaText::text($fm['summary'] ?? null);
        $text = $conclusion !== '' ? $conclusion : ($summary !== '' ? $summary : trim(ReportName::withoutNameHeading(Redactor::withoutFrontmatter($page->body), $fm)));
        if ($text === '') {
            return ['text' => null, 'withheld' => false];
        }
        $exam = ReportName::examTitle($fm);
        $text = $redactor->redact(($exam !== '' ? $exam . "\n\n" : '') . $text, $fm);
        $text = mb_substr(trim($text), 0, self::EMBED_MAX);
        if ($text === '') {
            return ['text' => null, 'withheld' => false];
        }

        return $redactor->leaks($text) ? ['text' => null, 'withheld' => true] : ['text' => $text, 'withheld' => false];
    }

    /**
     * A library source's passage as it may go to the embedding model (docs/library.md, phase 7):
     * de-identified like a source's text for a prompt (source()): what the page teaches the
     * redactor, contact details scrubbed, the final guard. One that still leaks is withheld, never
     * sent.
     *
     * @return array{text: ?string, withheld: bool}
     */
    public static function passageEmbeddingText(PageRecord $page, string $passage): array
    {
        $redactor = new Redactor();
        $redactor->learn($page->frontmatter, $page->path, $page->body);
        $text = mb_substr(trim(Redactor::scrubContacts($redactor->redact($passage))), 0, self::EMBED_MAX);
        if ($text === '') {
            return ['text' => null, 'withheld' => false];
        }

        return $redactor->leaks($text) ? ['text' => null, 'withheld' => true] : ['text' => $text, 'withheld' => false];
    }
}
