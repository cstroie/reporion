# Library and notebooks (planned, 2026-10-30)

A reference library for the team, after Mendeley (an article recognised and kept once, a
bibliography built while writing) and NotebookLM (a subject's sources read, asked and condensed by
the assistant). Status: **phases 1–8 built** (2026-10-31, D58, `feat/library`): ingest and identify, offline; the
library view, the upload form and a source's card; `[@key]` citations and the References section; import, export and
lookups; the assistant on a source and Ask the notebook; Studio and the template generator; passage vectors, what a paper cites, highlights and web clip; OCR for scans, flashcards and the audio overview.

## Owner's decisions (2026-10-30)

| Question | Decision |
|---|---|
| Where article records live | **One central library**, the `library:` namespace (setting `library.namespace`), one page per article; notebooks cite and link them |
| Originals | **`data/sources/{ab}/{sha256}.{ext}`**, content-addressed, backed up with `data/` (an on-disk layout change: approved) |
| Who sees the library | **Signed-in only.** Library pages are `private` only (republishing a paper is redistribution; `unlisted`, readable by anyone with the link, ruled out by the owner the same day); a notebook may be published with its bibliography |
| Who adds and runs the assistant | **Any editor** with a grant on `library` (and on the notebook's namespace); not tied to the radiologist flag |
| Online lookups | **Opt-in** (`library.lookup`, off by default): CrossRef and PubMed get a DOI, a PMID or title words only, never page text |
| Citation styles | **Vancouver** (default), **APA**, **AMA**, hand-written (`Support\Citation`), no CSL engine dependency; Vancouver and AMA print the journal's NLM abbreviation (PubMed's `MedlineTA`, else ISO's; periods dropped: `N Engl J Med`) |
| Output language | **Per notebook**: the notebook's frontmatter `language` (as EPUB's, D57); without one, the library's language, Admin → Library (`library.language`, default `ro`; owner, 2026-10-31); quotes stay in the source's language |
| Scanned PDFs | Rare; read by OCR (tesseract, Romanian and English) since phase 8, at most 30 pages, held to a stricter patient guard |
| Size | 50 MB per file (`library.max_mb`) |
| Citations a reader may not follow | Printed from the record, no link to the library page |
| Long sources | Adaptive: whole when they fit `library.context_tokens` (32 000), else map-reduced by section |
| Starred / read marks | ~~None~~ **Reversed 2026-11-15:** each account's own star and reading status, in its user file (`marks`, `Auth\LibraryMarks`) |
| External AI and article text | The external-AI acknowledgement (`ai.external_ack`) covers library sources too: their text may go to an external server (owner, 2026-10-30) |
| Profile for the library | The fallback profile (`ai.fallback_profile`) is fine; no profile of its own (owner, 2026-10-30) |
| Keeping the assistant's results | **Automatically** (owner, 2026-10-31): each analysis of a source and each Studio text is kept as a page beside its page, named by its prompt (`library:{key}:source-points`, `{notebook}:studio-overview`), shown when the source or notebook is opened again; they move and go to the trash with it |
| Abstracts | **Kept as a page** (owner, 2026-11-01): `library:{key}:abstract`, from the record (PubMed, CrossRef, an import) first, else the article's own when its text marks it plainly; the summary, problem-idea-evidence and key points read it instead of the article; `library:abstracts` (also Admin → Library) for older sources, as `system:librarian` |
| Where the audio overview's files go | `data/sources/`, beside the library's originals (owner, 2026-10-31: fine for now); each run keeps its own file, trash and purge leave them |
| Where it is built | `feat/library` branch in a worktree, full suite by the owner before merging |

## Words

- **Source**: one article (or book, guideline, web page), a page `library:{key}`. Its body is the
  extracted, cleaned text; its frontmatter `csl:` the bibliographic record (CSL-JSON, as Zotero,
  Mendeley and pandoc use) and `original: {sha256, name, mime, size, pages, text: true|false}`.
  A source may have no original (a record imported from a `.bib`, or a paper only cited).
- **Key**: the citation key, `{first author}{year}{a,b…}` (`iwata2019`), which is also the source's
  slug: `[@iwata2019]` resolves to the page `library:iwata2019` with no index change.
- **Notebook**: any page about one subject that lists sources in `sources: [key, …]` and/or cites
  them in its body. It is not a new kind of page.

## Why a source is a page

History (attic), search, tags, the visibility predicate (invariant 6), trash, backup, comments
(highlights), Ask (D53) and MCP (D56) come free; no new table. Only the original file is new storage.

## Pipeline

1. **Upload** (drag several files onto the library or a notebook's *Sources* panel; `library:add`):
   the file goes to `data/tmp/` (`TempUploads`), never further, until confirmed.
2. **Extract**, every tool run as an argument list (no shell, private temp dir, timeout: as groff,
   D42): txt/md as is; pdf `pdftotext` (+ `pdftohtml -xml` for font sizes → headings, title);
   docx/odt/rtf/html/epub `pandoc → gfm`; doc/ppt/xls `soffice --convert-to` first; without LibreOffice an old
   .doc is read as text by `antiword` or `catdoc`, .xls by `xls2csv`, .ppt by `catppt` (text only, no layout,
   so no title from font sizes; `doctor` and the installer's Requirements step say which are there). A PDF with no text
   layer is a scan: kept, flagged.
3. **Clean** (`Support\SourceText`, pure, no AI): rejoin hyphenation and wrapped lines, drop repeated
   headers/footers and page numbers, fix ligatures, find headings, the abstract and the references
   section (kept apart for phase 7), insert page markers (`*— p. 12 —*`, plain markdown; an anchor syntax comes with phase 3) so a citation opens the
   original at `#page=12`. An AI tidy-up is an optional button later, never automatic.
4. **Identify**, each step only when the previous found nothing: the PDF's own metadata
   (`pdfinfo -meta`, XMP DOI/title); identifiers in the first pages (`Support\ArticleIds`: DOI, PMID,
   PMCID, arXiv, ISBN); the layout guess (largest font on page 1 = title, the lines under it =
   authors); with `library.lookup` on, CrossRef `works/{doi}` or a title query above a score threshold,
   PubMed `efetch` (abstract, **MeSH terms proposed as tags**); with lookups off, the assistant may
   read page 1 into the record.
5. **Confirm**: a pre-filled metadata form (title, authors, journal, year, volume, pages, DOI, PMID,
   type, tags); nothing is authoritative until the writer saves it (D8).
6. **Duplicates**: by DOI, PMID, folded title + year, then sha256. A second upload of a known article
   attaches to it (adds the original if it had none); a notebook upload links the existing record.
7. **Create** through `Storage`: the original into `data/sources/` (`Storage::storeOriginal()`, temp
   file + link, outside the journal like media: an original written before a crash and named by no
   page is harmless), then the page `library:{key}` (`create()`, its own journal line).

**Patient guard:** a document whose text holds a valid CNP is refused with a notice, nothing kept: the
library is literature, never patient data (invariants 8 and 10). A file with no text (a scan) cannot be
checked, so it is refused too until OCR gives it text that goes through the same check (owner,
2026-10-30). A title is never taken from the file's name (a file may be named after a person): the
text's first line, else *Untitled document*. Recognising an epicrisis without a CNP is not built.
Text typed or pasted later (2026-11-04) is held to the same guard: a save to a library source, or to any page under the library's namespace, whose changed text holds a valid CNP is refused by the editor, the new-page form, the pages API and MCP (`Library::refusesText()`, 422 `patient_data`); a save that leaves the text as it was is never held by it, so the library's own writes (notices, merges, re-citing) are not.

**Always private:** a page carrying `csl` or `original` (`Support\LibrarySource`) is refused as `public`
or `unlisted` (anyone with the link could read the article's text; owner, 2026-10-30) by `Storage::create()`/`save()` (`SourceVisibilityException`), wherever it is moved; the editor and the
visibility screen say so first.

## Citations and bibliography

- Syntax: pandoc's `[@iwata2019]`, `[@iwata2019, p. 12]`, `[@a; @b]`, added to `Service\Markdown`
  with fixtures (invariant 4): page view, print, PDF, ODT, EPUB number them alike.
- The editor's toolbar has a *Cite a source* button (quotes icon, shown when the writer may read the library) that opens the same picker at the cursor. Metadata's **Sources** field (`sources: [key, …]`, any non-report page) has *Add a source from the library* (the same picker) and *Add all cited* (every key the text cites, never twice).
- The editor's `@` picker searches the library (opened like the slash menu, D24 rules: never on
  dictated text).
- A **References** section is appended from the citations used, in the notebook's style
  (`citation_style`: `vancouver|apa|ama`, page or namespace default). Vancouver numbers by first
  citation.
- A reader who may not see a cited library page (an anonymous reader of a public notebook) gets the
  reference printed from its record (bibliographic facts are public; a DOI as a `doi.org` link)
  without a link to the library page: its text and original stay private (owner, 2026-10-30).
- `page:move` fixups learn citations (built); a key never changes by itself.
- Export a notebook's or the library's bibliography as BibTeX, RIS, CSL-JSON or the formatted list;
  import BibTeX/RIS/CSL-JSON (a Mendeley or Zotero export) as records with no original, matched to a
  later upload by DOI.

## The library view

`/library`: a table of what the caller may see (the index, under the predicate; a new listing, so the
visibility matrix gets its case first): authors, year, title, journal, tags/MeSH, notebooks citing it.
No starred or read/unread marks (owner, 2026-10-30): tags and notebooks are enough. Facets: year, journal, author, tag. A source's page shows the
cleaned text, *Open original at page N* (`GET /library/file/{pid}`, same visibility), its record,
*Cite*, *Copy BibTeX*.

## The assistant (each result proposed in the rail, applied by the writer: D8)

- **Per source** (reserved prompts, D15 pattern, `{source}` placeholder): summary (into `summary`, so
  indexed), key points, problem-idea-evidence (problem, main idea, evidence, what the results mean), definitions, classifications and staging as a table, study design / n / level
  of evidence, limitations, questions it answers.
- **Ask the notebook**: Ask (D53) limited to the notebook and its sources, answers citing `[@key]`
  that link to the source's page anchor.
- **Search and ask, apart from the reports** (2026-11-02, owner's request: a notebook may cite many
  references, the model may be slow and have a small budget, an article must be found by its words,
  and the library never mixes with reports): each source's passages are in the index
  (`passage_fts`, beside `passage_vectors`). *Ask the notebook* reads its sources' passages from there
  and a source whole only when everything fits; the budget counts the prompt, the question and the
  answer's room; at most 24 passages; the answer streams (the sources first, then the text as it is
  written). **Ask the library** on `/library` (`POST /api/v1/library/ask`, the `ask-library` prompt,
  the last turns kept in the browser) asks every source the caller can read. **The library's text
  search** (`/library?q=`, `GET /api/v1/library/search`) finds an article by the words of its text or
  its record, with its best passage and page. `/search` and the palette no longer list library pages
  (only with `ns=library`, as the editor's citation picker asks).
- **Studio** (map-reduce over the sources, in the notebook's `language`, citing `[@key]`):
  systematization (definition, epidemiology, pathophysiology, imaging by modality, classification,
  differential, pitfalls, follow-up), glossary, FAQ, timeline, a comparison table (one row per source,
  columns the writer's questions), *check this page against its sources* (each claim supported,
  contradicted or not found).
- **Back into reporting**: from a notebook, propose a report template (D45 shape), its `checklist`,
  snippets, and set the notebook as the template's `reference` (phase 25).

## Phases

1. **Ingest + identify (offline)**, **built 2026-10-30**: `Storage::storeOriginal()`, `Service\Library\Extractor`,
   `Support\SourceText`, `Support\ArticleIds`, `Service\Library\Identify`, `Service\Library\Library`
   (dedupe, create); `POST /api/v1/library/uploads` (proposal), `POST /api/v1/library` (confirm),
   `GET /library/file/{pid}`; `bin/reporion library:add`; doctor checks the tools; integrity:verify
   checks every `original.sha256`. Fixtures are synthetic articles written for the tests, never real
   papers. *As built:* an original no page names is not swept (as media); PHP-FPM's `post_max_size`
   and `upload_max_filesize` must allow `library.max_mb`; the source page's title is frontmatter
   `title` (the article's text has no `#` of its own); the never-public guard came forward from
   phase 2. For phase 2's form: `confirm()` uses the token up before the duplicate check in
   `create()`, so a 409 there means uploading again; check first when the form is built.
2. **Library view + metadata form**, **built 2026-10-30** (the publishing guard came with phase 1):
   `GET /library` (`templates/library.php`), the upload's proposed records corrected in a form
   (`partials/library-record-form.php`, `assets/js/library.js`), a source's card on its page
   (`partials/library-source.php`: the reference in Vancouver, `Support\Citation`; open the original;
   copy the reference; Edit record, `PUT /api/v1/library/{pid}/record`), the quick-nav's *Library*.
   *As built:* sorted by date added (the default, newest first; 2026-11-16), author, year or title and filtered by one tag (links) or by text (in the
   browser); no year/journal/author facets yet, no *notebooks citing it* column (that needs phase 3's
   citations). `/library` is the view's address (owner, 2026-10-30: fine), so a page named `library` is reached only by its
   edit and history URLs; the quick-nav link shows to a reader of the `library` namespace (not of a
   renamed `library.namespace`). A confirm that is refused (a duplicate, a taken key) keeps the
   upload for another try (`TempUploads::peek()`).
3. **Citations + References section**, **built 2026-10-30** (no schema change): `[@key]`, `[@key, p. 12]`,
   `[@a; @b]` parsed by `Service\Markdown\CitationParser` (a `CitationNode`), resolved by `Service\Render`
   against a `Markdown\CitationSource` (`Service\Library\Citations`: the page `{library}:{key}`, its `csl`
   only) and shown numbered by first citation (Vancouver, AMA) or author-date (APA), with a **References**
   section appended (`Support\Citation::vancouver|ama|apa|apaLabel`); the page's `citation_style` (default
   Vancouver) picks the style. A key no source has is marked and a render warning. A source links to its
   library page only for a reader of the library (`Render::body(citeLinks:)`), never in print or an export;
   an anonymous reader of a public notebook gets the reference printed from the record, no link. The
   editor's **`@` picker** (typed `@` at the start of a word; `GET /api/v1/search?ns=library`; no new
   endpoint) inserts `[@key]` (right after a `[` or inside an open citation it adds only what is missing);
   like the slash menu (D24) it can be turned off from that menu (this browser only; the menu's *Cite a
   source* opens it either way) and takes the `@` of AltGr layouts. The References heading is content, in
   the page's `language` (`ro` by default, `en`: `library.references_ro|en`); the editor's preview sends
   the page's `citation_style` and `language` (`POST /render`); a visitor is not shown a render warning
   (a key no source has). *As built:* reference text is plain (no italics); the citation render check is
   `tests/Render/RenderCitationsTest` (a fixture file cannot carry a source) and the exports'
   `tests/Plugin/CitationExportsTest` (PDF, ODT, EPUB, groff keep the numbers and the list); reading
   30 sources of 140 KB for one page view took about 10 ms. The index records a citation as a link to `{library}:{key}` (`InternalLink::citedKeys()`, no schema change: the
   existing `links` table), so a source's backlinks are the pages citing it and `/library` has a *Cited by* count.
   A library page renamed (`page:move`, directly in the library to another valid key) re-cites its
   citations in unsigned pages (`PageMoves::rewriteCitations()`; a signed page keeps the old key, shown
   as unknown, like a link). A page moved out of the library is not re-cited.
4. **Online lookup** (CrossRef, PubMed, opt-in) + BibTeX/RIS/CSL-JSON import and export.
   *Step 1 built 2026-10-30:* the pure formats, `Support\Bibtex`, `Ris`, `CslJson` and `Bibliography` (format told from the content): BibTeX read with
   `@string`/`@comment`, braced and quoted values, `#` joins, LaTeX accents decoded (Romanian `\c{s}` → ș), `{{Body}}` names as literals;
   RIS with BOM/CRLF, repeated `AU`, `SP`/`EP`, `PY  - 2019///`; CSL-JSON as a list, an item or `{items}`; each written back (UTF-8, escaped).
   An entry is `{key, csl, tags}`; the key is the file's, checked by the importer.
   *Step 2 built 2026-10-30:* `GET /library/export?format=bibtex|ris|csl|text` (`LibraryController::export()`): the library under the
   caller's visibility (`Library::records()`, the index predicate), narrowed by `key` or `tag`, or with `page=` the sources one page cites
   (`[@key]` and a `sources:` list; the page must be readable by the caller, 404 otherwise; its records as its References section prints
   them, `Library::citedRecords()`); anonymous 404. Export links on `/library` and on a source's card (BibTeX, RIS).
   *Step 3 built 2026-10-30:* `POST /api/v1/library/import` and `bin/reporion library:import` (`Library::importRecords()`): each record
   cleaned as a confirmed one, skipped without a title, with a CNP in any text (`cleanCsl()`, ids and numbers excluded), or in the library (DOI, PMID,
   title and year); the file's key kept when valid and free, else made; a source with no file. **A later upload of the same DOI or PMID
   takes the file** (`Library::attach()`: the original and the text added to that page, its key, tags and record kept, only blanks filled;
   the upload form says so and does not block); D58 amended. The upload form (and the add panel) take `.bib`, `.ris`, `.json` as imports; a
   proposal's tags are filled in the form (the lookups' MeSH terms, step 4). `library:export` writes the library's references.
   *Step 4 built 2026-10-30:* the online lookups, **opt-in** (Admin → Library, `library.lookup`, off by default): a DOI to CrossRef
   `works/{doi}`, a PMID to PubMed `efetch`, a DOI's PMID by `esearch` (`Service\Library\Lookup`; the fetch is a closure, HTTPS to those two hosts only, 5 s,
   one attempt, no e-mail in the User-Agent). **Only the identifier is sent**, never text, a title or a file name (invariant 8): so the plan's
   title query is **not built** (a first line can be a name; it could become a button that sends the title the writer sees). What returns
   replaces what was read from the file, the abstract and MeSH terms (as proposed tags) come with PubMed; the proposal says what was done
   (`lookup`: `crossref`, `pubmed`, `crossref+pubmed`, `none`, `failed`) and the form asks the writer to check it is the right article (D8). A failure
   leaves the proposal as read. PubMed's XML is parsed with no network and no entity substitution (a declared entity is refused). `library:add
   --dry-run` sends nothing; `doctor` warns when lookups are on and PHP cannot open an https address (`allow_url_fopen`, openssl). One upload may cost up to three requests of 5 s; PHP-FPM needs `allow_url_fopen`. Not built: "find the DOI by title", the assistant reading page 1 into the record.
   *Look up again built 2026-10-31* (owner's request): for a source already in the library, imported records included, `Library::relookup()` repeats the lookup by its DOI or PMID (the identifier only) and **overwrites** the record's fields with what returns: the owner wants the fields updated, so it is not fill-blanks. A field the lookup does not return stays; the page's title follows the record; PubMed's MeSH terms are added to the tags and none removed; one new revision, none when nothing changed (the earlier record stays in the history); a DOI or PMID that another source holds refuses it. Because it replaces what a writer corrected, it warns first: the source card's *Look up online* button (`POST /api/v1/library/{pid}/lookup`, shown to writers only when `library.lookup` is on) asks for confirmation, and `bin/reporion library:relookup [<key>...] [--tag=] [--all] [--yes] [--dry-run]` writes nothing without `--yes` (`--dry-run` asks and shows what would change). A source with no DOI or PMID is skipped (add one with Edit record); a failed request changes nothing.
5. **Per-source assistant + Ask the notebook.**
   *Step 1 built 2026-10-30:* nine reserved prompts (`Actions::LIBRARY`, `resources/prompts/generic`, since 2026-11-01 `resources/prompts/research`; D15 amended), `Context::source()`/`notebook()`/`notebookTerms()`
   and `Assistant::runSource()`/`runNotebook()`/`runNotebookTerms()`, `Support\SourceChunks` (a source cut at its headings, then paragraphs and sentences, each part
   opening with the page marker in force; the budget is `library.context_tokens` less 3000 tokens, 3 characters a token). Model instructions live in the prompt pages, never in code.
   *Step 2 built 2026-10-30:* `POST /api/v1/library/{pid}/analyze` (`Controller\LibraryAiController`, `Service\Library\SourceAnalysis`): the source's card has one button per analysis
   (key points, problem-idea-evidence, definitions, classifications, design and evidence, limitations, questions, one-line summary) whose prompt page the profile serving the source has; an editor of
   the library only. A source that fits goes whole (its own reference list left out); a longer one is condensed in at most 6 parts (`source-part`, each given its share of words so the
   notes fit) and analysed from the notes; beyond that it is refused before any request. Progress is streamed ("part k of n"). **Nothing is written into the source's body** (Ask the
   notebook would find the assistant's own text and cite the article for it): the answer is shown with Copy, and only the summary can be applied, to `summary`. The page's
   own Summarize button is not offered on a source (it refuses text over its limit). Profile: the one serving the source's own path, normally the fallback profile. **Since 2026-11-01** every library feature (the analyses, Ask the notebook, Studio, flashcards, the audio script) takes the profile and server the routing table gives the library namespace, wherever its page is (a notebook in `teaching:` included); a prompt page that profile lacks is the fallback profile's. Its examples ship as their own target, `resources/prompts/research` (`ai:prompts-install --target=research`), moved from `generic`.
   *Step 3 built 2026-10-30:* **Ask the notebook**, `POST /api/v1/notebook/ask` (`LibraryAiController::askNotebook()`, `Service\Library\NotebookAsk`): a panel on any page
   that cites sources (or lists them in `sources:`), for an editor of the page and of the library; never a report or a page naming a patient. The sources are read
   under the caller (invariant 6), not from the system-side citation records. **Adaptive:** the page and its sources go whole when they fit `library.context_tokens`;
   otherwise passages (about 1200 characters, cut as `SourceChunks`, each with the page marker in force) are chosen by the question's words and those the
   `notebook-terms` prompt adds in English and in the question's language (`AskExpansion::parse()`, `RecallTerms`), at most 4 a source, until the budget is full.
   Since 2026-11-11 (a question on the age bands of paediatric head CT found nothing in two guidelines that hold them): the question's two- and three-letter
   words are kept (`age`, `CT`, `DRL`; `SourceAsk::terms()`), each word adds its British or American spelling (`Support\SpellingVariants`: `pediatric` ↔
   `paediatric`), the passages found by words are ranked by how many search words each holds, the question's own counting twice (bm25 order only breaks ties),
   and a notebook of few sources takes an even share of the 24 passages (two sources: 12 each) instead of 4.
   *Kept answers, 2026-11-11 (owner's request; amends "shown, never written"):* under an answer, **Keep** adds it to the notebook's kept answers,
   `{notebook}:answers` (`POST /api/v1/notebook/keep`, `Service\Library\KeptAnswers`): a saved analysis like Studio's texts (`Analyses::append()`),
   one `## question` entry each with its citations and the day, the writer's revision (`assisted: answers`), private, moving and going to the trash with
   the notebook; the answer comes back from the browser, so citations of keys the notebook does not cite are taken out again and a CNP refuses it.
   **Insert into the notebook** opens the editor with `## question` and the answer added at the end of the page (sessionStorage
   `reporion.editor.insert`, read once by `editor.js` after any draft offered back is restored or discarded), saved only by the writer's Save,
   whose note says `assisted: ask` (D8). The panel links the kept answers once there are any. Ask the library keeps nothing.
   *Compose a draft, 2026-11-11 (owner's request):* the panel's **Compose a draft** (`POST /api/v1/notebook/compose`, `Service\Library\Compose`)
   puts together what is already kept, **no model asked**: under *Sources*, each cited source the caller reads as `### title [@key]` with its kept key
   points, else its kept summary, else its abstract page; then the notebook's Studio overview, timeline, comparison, glossary and questions; then its
   kept answers; every text's headings moved below its section (fenced code left alone). It writes nothing: the draft goes to the editor through the
   same hand-off as *Insert* and is saved only by the writer (`assisted: compose`).
   *Outline, 2026-11-11 (owner's request):* Studio's **Outline** (`studio-outline`, research target) asks for 5–9 `##` headings with 2–4
   questions under each, each question ending with the keys likely to answer it. It is **one request** on each source in short
   (`Analyses::briefOf()`: its kept key points, else summary, else abstract page; else its first 3000 characters, `Studio::OPENING`) and
   the notebook's own text, each cut to an even share of the budget: a plan needs what each source is about, not all it says. Kept like
   any Studio text (`{notebook}:studio-outline`). Each heading with questions gets an **Ask** button (`notebook-ask.js`, also on a kept
   outline) that puts the heading and its questions in *Ask this notebook*: a section is filled by one targeted ask, then kept or
   inserted. Together: Outline → Ask per section → Keep → Compose a draft.
   The answer cites `[@key, p. N]`; **a citation of a key that was not sent is taken out** (`NotebookAsk::onlySent()`), so a source the model remembers but was not
   given never renders as a valid citation; it is rendered by the server in the page's citation style. No passage holding the question's words: no model call
   (as Ask the archive). No follow-up turns yet (each question stands alone). `library.context_tokens` is set in Admin → Library (4000–2 000 000, default
   32 000). A part's notes ask for at most 1500 words and are cut to their share, so the parts' answers and the notes always fit (`SourceAnalysis::shares()`).
   *Kept since 2026-10-31 (owner's decision):* every analysis is kept automatically as `{source}:{prompt}` (`library:iwata2019:source-points`,
   `Service\Library\Analyses`): the writer's revision (`assisted: {prompt}`), private, frontmatter `analysis` (FORMATS §3o), a run again its next
   revision; the source's card lists them for any reader of the source (*Kept from the assistant*, rendered by the server, *older text* when the
   source's text changed since). Still never written into the source, never read as one (Ask and Studio read `library:{key}` only).
   *Abstracts, 2026-11-01 (owner's request):* each source's abstract is kept as `library:{key}:abstract` (FORMATS §3o, `Service\Library\Abstracts`):
   the record's `csl.abstract` (PubMed's over CrossRef's when both answer, or an import; 40 words at least), else the article's own (`Support\SourceAbstract`: a plain `Abstract` /
   `Summary` / `Rezumat` heading in the first quarter, 80–500 words), made as the source is added and by `bin/reporion library:abstracts` (Admin →
   Maintenance) for older ones, as `system:librarian` (D41). The one-line summary, *Problem, idea, evidence* and *Key points* read it instead of the
   article (one request, so a source too long to analyse still has them; the response and the kept analysis say `from: abstract`); the other
   analyses read the article. The source's card shows it (*Abstract*, closed), with a link to correct it.
6. **Studio** + the template generator, **built 2026-10-30**: `POST /api/v1/notebook/studio` (`LibraryAiController::studio()`,
   `Service\Library\Studio`), a *Studio* panel on a notebook's page beside Ask the notebook (`partials/notebook-studio.php`,
   `assets/js/notebook-studio.js`), the same gate (an editor of the page and of the library, never a report or a page naming a
   patient), one button per task whose prompt page the serving profile has: seven reserved prompts `studio-overview` (the
   systematization), `studio-glossary`, `studio-faq`, `studio-timeline`, `studio-compare`, `studio-check`, `studio-template`
   (generic target, the research target since 2026-11-01; D15 amended), and since 2026-11-11 `studio-outline`. The sources are read under the caller (`NotebookAsk::sources()`), the answer is in the notebook's
   `language` and cites `[@key]`; citations of keys not sent are taken out; shown with Copy, rendered by the server, **never written**.
   *As built:* overview, glossary, FAQ, timeline and template send the notebook and its sources whole when they fit
   `library.context_tokens`, else each text longer than its share is condensed part by part (`source-part`, in the notebook's
   language) and stays in its own `<source key>` block. **Template, search first (2026-10-31):** beyond the budget a template is
   not condensed: the passages about its subject are found as Check finds them (words of the notebook and of the writer's
   optional *Exam and subject* line `topic`, plus `notebook-terms` and passage vectors, `PassageSearch`) and one request writes
   it from them (`{topic}` in `studio-template`, the notebook's title when empty; `focused` and `passages` in the result; no
   `source-part` needed, no request limit). The global texts keep map-reduce: a whole-subject question needs all of it, which a
   search cannot promise (GraphRAG, Edge et al. 2024), while a template is one exam, a focused question where retrieval does well
   and long context wins only when it fits (Li et al. 2024). **Compare** asks each source on its own (whole, or from its notes) the
   writer's questions (1–8 columns, typed one per line), its `1. …` lines read into cells (`Studio::cells()`) and the markdown
   table assembled on the server (its first heading in the notebook's `language`: *Sursă* / *Source*), each row citing only its own key; a cell the source does not answer is a dash; a source with no text gets a row of dashes and no request.
   **Check** sends the page's own text as `{page}` (at most half the budget) and the sources whole, or their passages holding
   the page's words, its headings' and those `notebook-terms` adds (`NotebookAsk::passages()`), never notes (a claim checked against
   a summary would be "not found" for nothing); no passage: no request. At most **16 requests a run**, counted before the first
   (`Studio::plan()`), refused beyond (413); progress streamed. **The template generator**: the model writes the template's
   markdown, `=== checklist ===`, then the checklist's lines, never YAML (`Support\TemplateDraft`: a code fence and bullets
   stripped, the lines read by `Support\Checklist`, at most 80, the D45 shape and the bracket notation checked as `templates:lint`
   does: warnings shown, never a block, D7; every citation taken out, a template goes into reports). The writer names its page
   under `templates:` (not `snippets` or `pages`) and *Make the template page* creates it with the existing `POST /api/v1/pages`:
   `reference:` the notebook (any namespace: `references.namespaces` only feeds the Metadata view's picker), its `checklist`,
   `private`, the revision note `assisted: studio-template`, also on the `page.create` audit line (D8), then the editor opens on it; a writer with no grant there is told so. Sources that must be condensed while the profile has no `source-part` prompt are refused before any request (503). **Not built:** snippets from a
   notebook, Studio's notes kept between runs (each run condenses again), follow-up questions, writing Studio's text into a page.
   *Kept since 2026-10-31:* each Studio text likewise, as `{notebook}:studio-{task}`, with the notebook's `language` and `citation_style`,
   listed in the Studio panel. Saved analyses move (`PageMoves`, a library key renamed included) and go to the trash with their page.
7. **Passage vectors** (TODO 19: a `vectors.sqlite` schema change, disposable), highlights from
   comments with *Send to page*, *What this paper cites* (its reference list against the library),
   web clip by URL (opt-in).
   **Built 2026-10-30, four steps.** *Step 1 (schema change approved by the owner the same day):* `passage_vectors` in `vectors.sqlite`
   (`migrations/vectors/002_passage_vectors.sql`, architecture-storage-index.md §6): each library source cut by
   `Support\SourcePassages` (the one cutter, used by the indexer and the query alike; a marker-only part dropped, a short tail
   joined to the passage before), de-identified (`Context::passageEmbeddingText()`) and embedded by `index:vectors` after the
   reports, a source's rows replaced together, `--limit` counting whole sources. When a notebook does not fit one request, Ask the
   notebook and Studio's check choose passages with `Service\Library\PassageSearch`: the words' ranking and the meaning's
   (`Sqlite::passageCandidates()`, the notebook's own sources only, under the caller's visibility) fused by rank, two places kept
   for what only meaning finds, so a Romanian question finds an English passage; a vector is used only while its text is
   unchanged; a meaning hit counts as a match for "no passage, no model call"; an embedding failure is a notice; the question
   is not embedded while the sources have no passage vectors yet; the best passage by words is always taken first, then the
   places kept for meaning. Needs the
   embedding model of Admin → AI (*Similar reports*) and a run of `index:vectors` (as `www-data`; the first run over a large
   library is many requests: `--limit`). Report passages (Ask the archive) are not embedded.
   *Step 2 built 2026-10-30:* **What it cites**, on a source's card: its reference list (the list under `## References`, or the `text` fence of sources made before 2026-11-02)
   cut into entries (`Support\ReferenceList`: numbered ones with their wrapped lines joined, else paragraphs or lines; at most
   300) and matched against the library's records the caller reads (`listNamespaceMeta`, the index only: no source file is read
   for a page view): by DOI or PMID exactly, by title only when the library's title is at least 25 characters, stands whole in
   the entry (folded) and the entry has its year. A match links to the source; the rest are shown as extracted, with a `doi.org`
   link when the entry has a DOI. About 12 ms a view with 300 sources (abstracts included) and 200 references. *Not built:* adding an entry that is not in the library (a record from it), and a whole
   library's citation graph.
   *Step 3 built 2026-10-30:* **Highlights.** A comment on a source that quotes it (select the text, then comment, D52) is a highlight;
   in the page view's comments it has *Send to page*: the writer names a page (the last one is remembered in this browser) and
   `POST /api/v1/library/{pid}/highlights` (`Service\Library\Highlights`) appends `> quote [@key, p. N]` and the comment's words, as plain
   text, one revision by the writer (note `Highlight from [@key]`, audit `highlight_from`). The page is the marker in force where the
   quote stands in the source (whitespace folded, the extracted text's escapes undone), none when it is not found (a quote cut with
   "…" at 300 characters is looked for without it). Never into a report, a page naming a patient, a library source or a signed page.
   No assistant. *Not built:* highlight colours, a list of a source's highlights apart from its comments.
   *Passages, 2026-11-11 (owner's request):* no comment needed: with text selected in a source, the comments panel offers **Add passage**
   (`POST /api/v1/library/{pid}/passages`, `Highlights::passage()`): the selection **verbatim** (whitespace folded, up to 4000 characters, not the
   comment quote's 300; a CNP refuses it) as `> text [@key, p. N]`. The picker lists the pages citing the source that the caller writes and
   that take passages (`Highlights::notebooks()`, the source's backlinks under visibility), then *Another page…*; the last one is remembered in
   this browser. Passages and highlights now go **at the end of the page's `## Passages` section**, made at the end of the page when it has none
   (`Highlights::intoSection()`), and never into a saved analysis either. One revision by the writer (note `Highlight from [@key]`, audit
   `passage_from`). No assistant.
   *Step 4 built 2026-10-30:* **Web clip**, opt-in (Admin → Library, `library.web_clip`, off by default): the Add panel
   takes an address, `POST /api/v1/library/clip` fetches it (`Service\Library\WebClip`) and the upload's own reading and proposal
   follow (the same patient guard, duplicates and lookups), with `URL`, `accessed` and, for a page with no DOI, `type: webpage`.
   The fetch is guarded as a server-side request forgery would be: http on 80 or https on 443 only, no user info, every address the
   host resolves to public (not loopback, private, link-local, CGNAT, multicast, reserved, documentation, ULA or IPv4-mapped), the
   connection made to the address checked (the URL holds the IP; the Host header and TLS's peer name and SNI the host, the
   certificate verified against it), so a DNS answer that changes between check and connection cannot redirect it; redirects
   handled here, at most 3, each checked again; no proxy; 15 s; the library's size limit read as it streams; HTML, PDF or plain
   text. At most 30 an hour a writer; audited with the host only. Only the address typed leaves the box. PHP-FPM needs
   `allow_url_fopen` (doctor warns, as for lookups). A page's own record is read from its head (`Support\HtmlMeta`: the
   `citation_*` tags journals publish, else Dublin Core and Open Graph, else `<title>`; also for an uploaded `.html`), over the guess
   from its text, before the lookups and the key. Checked live 2026-10-30 over https through the pinned connection (example.org,
   Radiopaedia, PubMed, Wikipedia: CDN-fronted sites included, so `peer_name` gives SNI and the certificate check). An original
   that is not a PDF is served as a download with `nosniff` and `Content-Security-Policy: sandbox`, so a clipped page's script
   never runs as this site. *Not built:* pages that need JavaScript to show their text.
8. **OCR, flashcards / Anki export for teaching, an audio overview** (owner, 2026-10-31: OCR by tesseract; speech by an AI server's
   OpenAI-compatible `/audio/speech`).
   *Step 1 built 2026-10-31:* **OCR.** A PDF with no text layer is read page by page: `pdftoppm -r 300 -gray` renders a page,
   `tesseract … -l ron+eng` reads it (`Service\Library\Extractor`, argument lists, a private temp dir, 45 s a page, the image removed
   as soon as it is read), each page keeping its marker; at most 30 pages (`Extractor::OCR_MAX_PAGES`): a longer scan is refused
   **whole** (413), never part of it kept, since the rest could not be checked. No tesseract: refused, saying what to install (503).
   The text is held to a **stricter patient guard** (`Library::holdsPatientData(…, ocr: true)`): OCR misreads digits, which breaks a
   CNP's checksum, so any 13 digits shaped like a CNP (sex digit, month, day; `O`, `l`, `S` and the like read as digits, a space or
   dot inside allowed) are refused, an ISBN said so aside. The original is flagged `ocr: true`; no title from a scan's layout.
   `doctor` warns when tesseract or its `ron`/`eng` data is missing. The owner installs `tesseract-ocr tesseract-ocr-ron
   tesseract-ocr-eng`.
   *Step 2 built 2026-10-31:* **Flashcards.** A source's *Flashcards* analysis (`source-flashcards`) and Studio's (`studio-flashcards`,
   each card citing its source), written `Q:` / `A:` and kept like every analysis; a kept flashcards page has *Download for Anki*
   (`GET /library/flashcards/{pid}`, `Support\Flashcards`): the text file Anki imports (File → Import, note type Basic), fields
   HTML-escaped, a citation printed `(Author year, p. N)` from the record, tagged `reporion` and the page's name. *Not built:* an
   `.apkg` package, spaced repetition inside Reporion.
   *Step 3 built 2026-10-31:* **Audio overview.** A Studio task (`studio-audio`, shown only when Admin → AI → Audio overview names a
   speech server, model and two voices): the assistant writes a two-voice script (`A:` / `B:`, 20–40 turns, the notebook's language),
   `Support\AudioScript` joins a host's consecutive lines and cuts a turn over 3000 characters at its sentences (at most 60 turns,
   the rest left out and said), every line is made safe (`Context::speechText()`: de-identified, citations and markdown out, the
   final guard) before the first is sent, each turn is read by the speech model (`Service\Ai\Speaker`: that server's OpenAI-compatible
   `POST /audio/speech`, WAV, its own egress rule, no failover), the WAVs are joined under one header with a short silence
   (`Support\Wav`: one PCM format or refused) and encoded to MP3 by ffmpeg when it is there (`library.tools.ffmpeg`), else kept as WAV.
   The file goes with the library's originals (`Storage::storeOriginal()`), recorded as `audio` on the kept script page
   (`{notebook}:studio-audio`), played from the Studio panel and the kept list (`GET /library/audio/{pid}`, `Range` for seeking).
   Progress is streamed for both the script and the reading. A failure to read it keeps the script and says why. *Added 2026-11-02:*
   **Read aloud again**: the kept script's *Read aloud again* button (`POST /api/v1/notebook/audio`) makes the audio from the script as the
   page holds it now (editable) with the speech model and voices set now, a new revision with the new `audio`, no script request; the
   earlier file stays in `data/sources/`; a failure replaces nothing. *Not built:*
   per-voice language checks (the owner picks voices that speak the notebook's language).
   *Added 2026-11-19:* **an audio overview of a single source**: the source's *Audio overview* analysis (`source-audio`, prompt folder
   `library:audio`, shipped in the research target), offered only when a speech model is set: the two-voice script of the article
   (its notes when long, as every analysis), written in the voices' language (`Studio::audioLanguage()`), read aloud and kept exactly as
   Studio's (`{source}:source-audio` with `audio`, played in the source's kept analyses); *Read aloud again* works on it too
   (`POST /api/v1/notebook/audio` with the source's path).

## Reference-manager features (2026-11-04, D60)

What Zotero, Mendeley, Paperpile and EndNote do that a clinical team needs, built one by one; CSL styles and annotating the PDF itself were left out on purpose.

1. **Journal abbreviations.** Vancouver and AMA print the NLM abbreviation (`N Engl J Med`): PubMed's `MedlineTA` is kept as `container-title-short`, and any short title is printed without periods.
2. **Retractions and corrections.** A source's `notice` (FORMATS §3o) is read from CrossRef and PubMed by identifier; a banner on its card (error for retracted, warning for an expression of concern, info for a correction), a mark on its `[@key]` citations and its References entry on screen only; `bin/reporion library:notices` and Admin → Library refresh them (a source answered within 30 days is passed over, `--all` asks again; `data/maintenance/library-notices.json` is a status note, not data), *Look up online* and a new upload check one source. Needs the lookups on. A notice written is audited `page.save` (`with: notice`), as `system:librarian` with `on_behalf_of` when a maintenance run wrote it (D41).
3. **Merge duplicates.** `GET /library` lists, for an editor, sources that share a DOI, PMID, original file or title and year (*Possible duplicates*: keep one, fold the others in); `library:duplicates` and `library:merge <keep> <from>` do the same from the shell. The one kept takes the fields, tags, file and text the other lacked (and the graver notice); the other goes to the trash, with its saved analyses, and its old key redirects to the kept one; unsigned pages citing it are re-cited, a signed one keeps its `[@old]`, which still resolves. Its comments go to the trash with it. Its key stays taken while it redirects (`Library::keyTaken()` counts a redirect), so no later article is given it and a signed page's `[@old]` cannot start naming another article; a notebook's `sources:` list follows a renamed or merged key too (`PageMoves::rewriteSources()`).
4. **Collections and filters.** `/library` filters by year (`2020`, `2018-2022`, `2020-`), journal, file/record only, a notice and not-cited (`Support\LibraryFilter`, plain query parameters), on top of the tag, sort and text search. A view can be saved as a **collection** (`POST /profile/views` with `kind=library`: Zotero's saved search, EndNote's smart group), listed on the library page and in the quick menu; there is no folder model and no read mark. A collection stores a query, never a list: it shows what the reader can read when opened.
5. **Related sources.** A source's card has a *Related sources* list, loaded when opened (`GET /api/v1/library/{pid}/related`): the sources the same pages cite with it, the ones nearest in meaning (its passages embedded by `index:vectors`) and the ones sharing its tags, fused by rank, each with why. Nothing is stored or sent; every page read is under the caller's visibility.
6. **Find full text.** A source with a DOI or a PMID and no file gets a *Find full text* button (`POST /api/v1/library/{pid}/fulltext`, `bin/reporion library:fulltext`): Unpaywall is asked by DOI, with the address in Admin → Library (blank: the feature is off), the free PDF it names is fetched with the web clip's safeguards and read like an upload, so the patient guard and OCR still apply. A PDF that names another DOI, a page that is not a PDF, or a file the library has already is not kept. **Copies in turn** (2026-11-04: a publisher's CDN answered a program 403): every PDF Unpaywall lists, then OpenAlex's own copy of the PDF (`content.openalex.org`, only with an OpenAlex key, `library.openalex_key`: the DOI and the key sent), then Europe PMC's open-access text as JATS XML (`www.ebi.ac.uk`, by the record's PMCID, or one Europe PMC gives for the DOI), read by pandoc and kept as the original `.xml` (text, no page numbers; it must name the same DOI). When every copy is refused the answer is `refused`: download the PDF in a browser and drop it on Add articles, which attaches it to the record of the same DOI. No request pretends to be a browser. **Attach file** (2026-11-16): a source with no file has an *Attach file* button on its page (`POST /api/v1/library/{pid}/file`, `bin/reporion library:attach <key> <file>`) for the writer's own copy, for a source no upload recognises (no DOI or PMID): read like an upload, attached with the key, tags and record kept; refused when the file names another DOI or PMID, or the library holds it under another source (merge them). **By PMID** (2026-11-16): a source with a PMID and no DOI first asks PubMed (`efetch`, the PMID only) for the article's DOI and PMCID; with a DOI the chain runs as above, without one only Europe PMC's open text by the PMCID is tried (the XML must then name the same PMID); `no_doi` now means neither identifier.
7. **Save-to-library bookmarklet.** With the web clip on, the Add page offers a link to drag to the bookmarks bar; on an article it opens `/library/add?clip={address}` (an older one's `/library?clip=` is forwarded) with the field filled in, and the writer presses Clip (a GET never fetches anything). The link is built in the page from the address it is on, so a proxy's host name is never guessed.
8. **Add by search.** With *Search PubMed from the library* on (Admin → Library, `library.search`, off by default) an editor gets a *Search PubMed* panel on the *Add articles* page (`/library/add`): words, or a DOI or PMID typed whole, answered with records to add as sources with no file (`GET`/`POST /api/v1/library/online`). **This is the one lookup that sends what was typed**, not an identifier: the panel says so, a query holding a CNP (or thirteen digits shaped like one) is refused before anything is sent, and the audit keeps a count, never the words. A pick with a DOI, when Find full text is set up, gets its free PDF at once (the page calls Find full text for it, item 6). Decided by the owner on 2026-11-04 ("build them all"), which amends D58's "identifier only" for this opt-in feature.

## The reader, covers and the list (2026-11-15)

Owner's request: a long article made a long page, hard to read, to scroll and to find anything in; and a
paper should be told from another at a glance. After Mendeley's and Zotero's readers, Notion's toggles and
Readwise's selection menu. No storage, schema or text format changes: everything works on the text as it is kept.

1. **The reader** (`templates/partials/library-reader.php`, `assets/js/library-reader.js`): a bar over a
   source's text, staying under the top bar while the text scrolls. It works in the browser on the HTML the
   server rendered (invariant 4: still one parser); without JavaScript the bar is hidden and the text reads
   as before.
   - **Outline.** Every `##` section folds to its heading, with its length and page (`640 words · p. 3`); a
     text with fewer than three headings and at least three pages folds by page, each page named by its
     first words. A source over 20 000 characters with three sections or more **opens folded**; *Outline* /
     *Open all* is remembered in this browser (`reporion.library.reader`). A link to a heading or a page
     (`#p12`, the contents' links) opens the section it is in. The length and page are drawn from an
     attribute, never text: not selected, not copied with the section, not searched.
   - **Find in this article.** Every match marked, case and diacritics apart (`tesut` finds `țesut`), counted
     (`3 of 17`), stepped through with Enter / Shift+Enter or the arrows, Escape clears; the sections holding
     a match are opened and say how many (`5 found`). A match is found inside one run of text (not across
     a change of emphasis). At most 2000 marks.
   - **Pages.** The extracted text's `— p. N —` lines become thin rules that open the PDF at that page
     (`/library/file/{pid}#page=N`) and carry the anchor `#pN`; the bar shows the page in view, jumps to any
     other, and *PDF here* opens the original at the page being read.
   - **A selection's actions**, beside the selection instead of at the end of the page: *Copy with citation*
     (`> text [@key, p. N]`, ready to paste into a notebook), *Add passage* and *Comment* (the comments
     panel's own, which already holds the selection: `comments.js`).
   - The words and reading time (230 words a minute).
2. **Covers** (`Service\Library\Thumbnails`, `GET /library/thumb/{pid}`): the first page of a source's PDF as
   a 300 px JPEG, drawn by `pdftoppm` (the OCR's program: an argument list, 20 s) the first time it is asked
   for and kept beside the PDF, `data/sources/{ab}/{sha256}.thumb.jpg` (owner, 2026-11-15: saved along the
   sources, so backed up with them), made again when missing; `integrity:verify` passes the name over (it is
   no original's). A PDF pdftoppm refuses leaves an empty `{sha256}.thumb.none`
   so it is not tried at every view; a missing program is tried again. Served under the rule of the original
   (the page's visibility; anonymous and no grant: 404), cached for good by the browser (the address
   carries the file's hash). Only a PDF has a cover; a record with no file, or another format, shows a plain tile.
3. **The source's card**: the cover beside the reference (it opens the PDF), the one-line `summary` under
   the reference when the page has one, and the abstract **open**: what the paper is and says comes before
   its text.
4. **The list** (`/library`): each row has its cover and, when the page has one, its summary (two lines);
   **Added** joins the orders (the newest first: a pid is a ULID, so no date is stored for it); a
   **List / Covers** switch draws the same rows as a wall of first pages (this browser's choice,
   `reporion.library.view`).

5. **The map** (owner, 2026-11-15: "a mini-map by the scrollbar, as a code editor's"): a 38 px strip at the
   window's right edge, on screens of 1024 px and more and for a text taller than a window and a half. The
   whole text in small (a canvas: its blocks, its headings as accent lines, its pages as rules), the matches
   of a search as bright lines right across, highlights as marks at the edge, what is in view as a lit band.
   A click or a drag scrolls there; the pointer over it names the section and page. Drawn again when a
   section folds, a search runs or the window changes.
6. **Side by side** (a screen of 1200 px and more, a PDF): the original in a pane beside the text, staying in
   view, in the browser's own PDF viewer (`#page=N&view=FitH&navpanes=0&pagemode=none`: the page's width, and the viewer's own side panel of thumbnails or contents hidden, in Chrome, Edge and Firefox). It goes to the page being read
   0.7 s after the reader settles on one (the viewer takes a page only as it loads). Opening or closing it
   keeps the reader on the page being read. The contents column gives way to it.
7. **Highlights.** The page's open comments that quote it (D52, unchanged) are painted on the text where
   their quote stands (white space folded; a quote cut at 300 characters or at a paragraph's end by its
   first 80), with the comment as the mark's title; a quote clicked in the comments panel shows it in the
   text. The selection's **Highlight** makes one in a click: a comment whose text is "Highlight" (the
   comments API as it is, no new storage). A resolved comment's mark goes. `comments.js` announces its
   list (`reporion:comments`) and reads it again when asked (`reporion:comments-reload`).
8. **Where the reading stopped**, in this browser only (`reporion.library.recent`: the last twelve sources
   opened, each with its page, title and cover address; nothing on the server, so not shared between a
   reader's machines): *Continue at p. N* in the bar when a source is opened again, and **Opened lately**, a
   strip of covers over the list, each link going to the page left.
9. **Quick look** on the list: a row clicked (not its links) opens the paper in a pane at the window's right
   edge, filled from the row itself (cover, title, authors, journal and year, summary, tags) plus the
   record's abstract (700 characters, in the row) or, when the record has none, the abstract page beside
   the source (`GET /api/v1/pages/{library}:{key}:abstract`, asked then). Arrows (or `j` / `k`) move to the
   next row the filter shows, Enter opens it; *Copy citation key* copies `[@key]`.

10. **Tabs** on a source's page: **Overview** (the card: cover, reference, summary, abstract, the kept
    analyses, related, what it cites, the assistant's buttons; Ask this paper), **Text** (the reader),
    **Notes** (the comments and highlights, with their count). `library.js` shows one; a link into the
    text (`#p12`, a heading, `#text`) opens Text, `#notes` opens Notes; the selection's *Comment* and *Add
    passage* go to Notes, a quote clicked there goes back to its place in Text. Without JavaScript the
    three follow each other as before.
11. **Reading status and star** (owner, 2026-11-15: in the user file; reverses 2026-10-30; amends D36 by one
    key): each account's own marks, `marks` in `data/users/{username}.json` by the source's pid
    (`Auth\LibraryMarks`, FORMATS): a star, and none → To read → Reading → Read (one click each) on every
    row of the list and on the source's card (`PUT /api/v1/library/{pid}/mark`). **My marks** filters the
    list (`mark=toread|reading|read|star|none`, `Support\LibraryFilter`), so a saved collection can be
    *To read*. Seen by the account only; no revision, no audit line; a bearer token limited to namespaces
    keeps none.
12. **Tags as folders** (owner, 2026-11-15: fine as tags, shared by the team, a revision a move): an editor
    drags a row of the list onto a tag to file the article there, or onto *New tag…* and types its name
    (`POST /api/v1/library/{pid}/tags {add, remove}`, `Library::retag()`: one revision `library: tags`,
    audited `page.save`; none when nothing changes). Dragged elsewhere (the editor, a note), a row is its
    `[@key]`.
13. **Ask this paper**: Ask the library kept to one source (`POST /api/v1/library/ask` with `source`, the
    source's pid): the same `ask-library` prompt, the same streamed answer with its pages; the source whole
    when it fits, else its passages. A panel on the source's Overview, for an editor of the library with
    the prompt there; never a report (404).
14. **A citation's hover card** (`GET /api/v1/library/card?key=`, `assets/js/library-card.js`): the pointer
    resting on a `[1]` that links to its source (shown only to a reader of the library), or the keyboard's
    focus, shows the source's cover, reference, summary (else the start of its record's abstract), *Open*
    and the original. The index's row only; a reader who may not see the source gets no card.
15. **Overviews by themselves** (`bin/reporion library:digest`, Admin → Library;
    `Service\Maintenance\LibraryDigestTask`; owner, 2026-11-15: as a maintenance task under
    `system:librarian`, amending D8 for these two texts): for each source that lacks one, the assistant's
    one-line summary (into `summary`) and key points (kept as `library:{key}:source-points`), from its
    abstract page when it has one, else its text. Never made again once there; `--limit` bounds a run;
    Check sends nothing. There is no queue: run it from cron (hourly, `--limit=20`) so a paper added has
    its overview within the hour.

*Still to build:* the **library in the report's rail** (passages matching the line being written, as
Recall; owner: last). *Left out for now (owner, 2026-11-15):* tables and figures extracted from the PDF.
Also: highlight colours; covers for EPUB and office files.

## Long sources

The context is adaptive (owner, 2026-10-30): `library.context_tokens` (default 32 000). A source
whose text fits is sent whole; a longer one is map-reduced by its sections (each section condensed,
then the condensed parts answered together), whatever the server.

## Books (2026-11-30, D68)

A reference book (a compendium) is too large for one page or one request. It is split into
chapters, and a question reads only the sections it is about.

### How to add a book

It is a command-line job: there is no upload cap and no request timeout, so a large file is fine.

1. **Copy the file to the server** (a PDF with or without bookmarks, an EPUB, HTML or Markdown
   file, or a folder holding one file per chapter, named in order).
2. **Look at the split first** (writes nothing):

   ```
   sudo -u www-data bin/reporion library:book /path/to/book.pdf --key=osborn2024 \
     --title="Osborn's Brain" --author="Osborn, Anne G." --year=2024 \
     --publisher="Elsevier" --isbn=9780443109652 --tags=neuro --dry-run
   ```

   It prints the chapters found, their pages, and how (`bookmarks`, `headings`, `files`).
   Run it as the web server's user: `data/` is that user's.
3. **Add it:** the same command without `--dry-run`. For a big book run it inside `screen` or
   `tmux`, so a dropped connection does not stop it; each tool (`pdftotext`, `pdftohtml`,
   `pandoc`) may take up to 30 minutes.
4. **If it stopped halfway**, run the same command with the same `--key`: the chapters already
   written show `kept`, only the missing ones are added.
5. **For search by meaning**, run `sudo -u www-data bin/reporion index:vectors` (needs the
   embedding model of Admin → AI).
6. **Ask it:** open `library:{key}` and use **Ask this book**; Ask the library and Ask the
   notebook read its chapters like any source.

Notes:

- The book and every chapter are private, like every library source.
- A chapter holding a patient's CNP is left out (`refused_patient_data`, exit 1).
- A scanned PDF with no text layer is read by OCR only up to 30 pages: run it through OCR first
  (`ocrmypdf in.pdf out.pdf`).
- The first time after the update that brought books (index migration 010), run
  `bin/reporion index:verify` once: it re-indexes the library sources' passages.

### How it works

The book becomes a head page `library:{key}` (its record, the original, the table of contents)
and one private page per chapter `library:{key}:{nn}-{slug}`. Chapters come from the PDF's
bookmarks, else from pages opening in a large font, else from the top headings (EPUB, HTML,
Markdown), or one file per chapter for a folder. Each passage carries "Book > Chapter > Section",
which both the word search (weighted) and the vectors use; a hit in a book is widened to its
section, read in order, so a question about a pathology or an examination gets the book's whole
part on it.

### The audiobook (2026-12-02)

`bin/reporion library:audiobook <key>` reads a book's chapters aloud, word for word, with the
speech model of Admin → AI → Audio overview (Kokoro, OpenAI's, any `/audio/speech` server);
given a single source's key, that source alone. Nothing goes to the assistant: each chapter is
"Chapter N.", a pause, its title, a pause (a bare "2. Title" was read "to title"); a part that is no chapter (Prologue, Epilogue, Preface, Part, Appendix, Dedication, Coda…, `Audiobook::isChapter()`) is read as titled ("Part One.", a pause, "The Return.") and not counted, so the chapters after a prologue keep their numbers, then its text (`Support\SpokenText`: headings read as sentences,
no tables, code, images, citations, numeric references, URLs or reference list), sent phrase by
phrase so the reading breathes (`SpokenText::phrases()`, 2026-12-02): cut at a paragraph, a line
break (kept), a sentence's end, a colon or semicolon, or a spaced dash, never after an abbreviation
or inside a number, a clause under 20 characters read with its neighbour (a sentence, however short, stands alone: "Clean. Painless. Necessary."), at most 2000
characters; each followed by a measured silence (paragraph 0.9 s, line 0.55 s, sentence 0.5 s,
clause 0.3 s, 1.2 s before and after a heading of the text; commas are left to the model; every silence divided by `--speed`, so at 0.8 they are a quarter longer), each made safe first (`Context::speakable()`, as the
overview's lines). About one request per sentence. The phrases are written to one WAV in `data/tmp/` as they come, encoded to MP3 by ffmpeg (WAV
without it), and kept as the analysis `{chapter}:audiobook` (`Service\Library\Audiobook`;
frontmatter `audio`, the file in `data/sources/` beside the overviews'), written as
`system:librarian` (D41) and played in the chapter's *Saved* card (`GET /library/audio/{pid}`).
A chapter whose audio was made from its current text is skipped, so a stopped run is run again;
`--force` reads it again, `--chapters=1-5,8` picks, `--voice=` sets the narrator (1 or 2: a voice of the
overview's list; or a name the server knows, `af_heart`; default 1), `--speed=` the pace (0.5–2, sent as
`speed`; default 0.85, a little slower than the voice's normal), `--dry-run` lists the chapters and an estimate of their length. A
failing chapter stops the run (exit 1). Audited `page.save` per chapter and `library.audiobook`
per run, with `on_behalf_of`. Run it in screen/tmux: a book is hours of speech.

Any other page is read by its path (`library:audiobook docs:novellas:noise-floor`, owner
2026-12-02): by its `##` sections when it has two or more, each its own file
`{page}:audiobook-{nn}` (the text before the first, under the page title, is `-00`), else whole as
`{page}:audiobook`. A part is read again only when its own text changed (`audio.text_sha`).
Never a report or a page with a `patient` block. The parts play under the page's text, in order,
each running on to the next (`templates/partials/audiobook.php`, `assets/js/audiobook.js`,
`Analyses::audiobook()`); they are hidden from the page's children like every analysis.

## How it is built

On a `feat/library` branch in a worktree (`~/.claude/worktrees/library`), checked on a throwaway
instance, merged after the owner has run the full suite (it touches storage, rendering and
visibility).
