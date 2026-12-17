# Compliance analysis: EU and Romanian law (2026-12-17)

> **Status:** working analysis by the maintainers, **not legal advice**. Items marked
> **[verify]** depend on texts or official guidance that could not be confirmed and must be
> checked with counsel or the authority named before anyone relies on them. Code references were
> correct on the date above (branch `compliance-2fa`).

Two perspectives are kept apart throughout:

- **Deployment (D)**: a team or a health institution running Reporion on real patients. It is the
  GDPR *controller*, the AI Act *deployer*, possibly an NIS2 entity.
- **Project (P)**: the public GPL-3.0 repository and its maintainers, who may be a *provider* or
  *manufacturer* for what the software itself does (AI Act, MDR, CRA, PLD).

Risk: **H** (likely breach or serious harm today), **M** (gap to close before wider use),
**L** (good practice / future obligation).

---

## 1. GDPR (Reg. 2016/679) and Romanian Law 190/2018

### 1.1 What applies
- Reports, names, CNPs, birth year, sex, indications are **health data** (Art. 9). Basis for a
  deployment: Art. 6(1)(c)/(e) or (b), plus **Art. 9(2)(h)** with professional secrecy (Art. 9(3)).
  Patient consent is *not* the basis and the app must not pretend it is.
- **Law 190/2018 Art. 4:** processing a national identification number (CNP, also ID card,
  passport and health-insurance numbers) under Art. 6(1)(f) requires safeguards: technical and
  organisational measures, in particular data minimisation; a DPO where applicable; retention
  limits; staff training. The full list and conditions are **[verify]** against the consolidated
  text on legislatie.just.ro.
- **DPO (Art. 37):** large-scale processing of health data → a hospital always; a small team with
  "several thousand reports across multiple hospitals" very probably **[verify]**.
- **DPIA (Art. 35):** health data + new technology (LLMs) + systematic processing → required.
- **Record of processing (Art. 30), processor contracts (Art. 28), transfers (Ch. V), breach
  notification within 72 h (Art. 33) to ANSPDCP.**

### 1.2 Findings

| # | Finding | Evidence | Risk |
|---|---|---|---|
| G1 | De-identified but **pseudonymous** clinical text (age, sex, indication, dates, rare findings) goes to US providers: the default server is OpenRouter (free models, which route on to providers the app cannot see), most deployed prompts name Groq, Anthropic falls back to Groq. No processor agreement (DPA), transfer basis or EU-only option is recorded. Egress is allowed for any public host once `external_ack` is ticked. | `data/settings.yaml` (`ai.server: 1`), `src/Service/Ai/EgressGuard.php:36-70`, `src/Service/Ai/FailoverProvider.php:37-63` | **H**: *partly addressed in this branch: a per-server data region and an `ai.eu_only` switch (`EgressGuard`); Admin → AI warns on an outside server not stated EU. The processor agreements and transfer basis remain the deployer's* |
| G2 | De-identification catches only identifiers it *learned* from the page (patient name, CNP, accession, path). Other names (relatives, referring doctors), dates, hospital names, phone numbers in the report text, and pasted epicrises in the `clinicgen`/`oncoped`/`neuroped` rail actions can go out. `scrubContacts` does not run on report text. There is no unit test for `Redactor`. | `src/Service/Ai/Redactor.php:48-74,153-183,292-300`, `src/Service/Ai/Context.php:119,180,242,325-341` | **H**: *partly addressed in this branch: phones, emails and street addresses in the report text are taken out (`Redactor::scrubReportContacts()`), with `tests/Ai/RedactorTest.php`. Other people's names, dates and rare findings still go: dates are kept on purpose, since the evolution and comparison answers need them* |
| G3 | **Reads are not audited**: the system cannot answer "who viewed this patient's report" (the patient's right of access under Law 46/2003, and Art. 32 accountability). | `docs/FORMATS.md:803` | **H**: *addressed in this branch for patient pages that are not public (`page.read`: view, revision, timeline, API); MCP reads of de-identified reports are not recorded* |
| G4 | No encryption at rest (D22); tar backups are **unencrypted, on the same host, and include `conf/local.php`** (session secret); the rsync daemon transport is plaintext. | `docs/DECISIONS.md:86`, `src/Service/Backup/ArchiveWriter.php:15`, `src/Service/Backup/DaemonTarget.php:21` | **H** |
| G5 | `patient_key = sha256(cnp)` and audit `path_hash = sha256(path)` are unsalted: CNPs and `yymmdd-name` paths can be brute-forced, so these are personal data, not anonymous. | `src/Support/PatientKey.php:19-31`, `src/Audit/AuditLog.php:69-72` | M: *addressed in this branch: keyed with HMAC under the session secret (`PatientKey::keyed()`, `AuditLog::hashPath()`); still pseudonymous data, and the secret sits in backups* |
| G6 | Patient names are in URLs (`/{yymmdd-name}`), so web-server access logs and browser history hold them; no access-log guidance in the deploy doc. | `docs/roadmap.md:377-381`, `docs/deploy-lighttpd.md` | M |
| G7 | Erasure is incomplete: purge leaves media blobs, journal lines (path in clear), audit lines, backups, `.pre-restore-*` copies, the orphan `data/import-map.json` / `page-import-map.json`, and browser IndexedDB drafts. | `src/Storage/FileTree.php:1332-1345`, `src/Storage/Journal.php` | M |
| G8 | No retention policy: audit, journal, attic, tar backups are kept forever; only the trash is purged (30 days). Staff IP/UA in the audit log have no limit. | `docs/FORMATS.md:807`, `src/Service/Maintenance/TrashPurgeTask.php` | M |
| G9 | No "everything about patient X" export (reports, history, comments, media, access log) and no restriction-of-processing flag (Art. 15, 18, 20). | `src/Controller/TimelineController.php`, `ExportController.php:210` | M |
| G10 | Public site: no privacy notice, controller identity or DPO contact. Only functional cookies (theme), no analytics, self-hosted assets. Good. | `templates/layout-public.php`, `src/Controller/ThemeController.php` | L: *a template is in this branch (`docs/privacy-notice-template.md`); publishing it is the deployer's* |
| G11 | No ROPA, DPIA, processor list, AI-server register, incident/breach procedure in the repo or the wiki. | grep: 0 hits | **H** (D, organisational) |

Things done well, and worth keeping: private by default and visibility in the query (invariant 6);
404-not-403; the path never reaches exports, external URLs or AI prompts (invariant 8);
`error_log` carries no messages; no prompt/answer text in the AI audit; a hard refusal when a
learned identifier survives (`Context::lastCheck`); argon2id passwords; hashed API tokens.

---

## 2. Patient rights and the medical record (Romania)

- **Law 46/2003 (patient rights):** confidentiality of all medical data, including after death;
  patient's access to their own data; disclosure only with consent or by law. → G3 (who accessed),
  G9 (complete export for the patient).
- **Law 95/2006 (health reform)** and the professional code (Colegiul Medicilor): the record must
  identify the doctor (stamp/*parafă*), be complete and kept for the legal period.
- **Retention period: [verify].** No single order fixing the period for imaging reports and images
  was confirmed. The archival nomenclator of each unit, approved by the National Archives (Law
  16/1996), sets it, within floors other acts impose. A **draft** MS/CNAS order (Nov 2026) would require online
  archiving/access to imaging results for **at least 10 years (adults), and until age 18 for
  children**. Not confirmed as adopted.
  → Reporion has **no retention setting** tying a report's legal period to archiving or deletion
  (G8). Needed: a per-site `retention_years`, a report of what is past its period, and deletion
  only by an explicit, audited operator action.
- **Stamp (*parafă*):** typed free text, 32 chars, not verified against the account. (`src/Controller/SignController.php:71`) → M.

---

## 3. EU AI Act (Reg. 2024/1689)

### 3.1 Roles
- **D:** the team/institution is a **deployer** of AI systems built on general-purpose models
  (OpenRouter, Groq, Anthropic, local Qwen/MedGemma). The model vendors are GPAI providers.
- **P:** the project, by packaging prompts with a clinical *intended purpose* (draft the conclusion,
  differential diagnosis, urgency, RAPNO), may be the **provider** of those AI systems if it places
  them on the market or puts them into service. That is likely in a hospital deployment, and an
  open question for a free GPL download **[verify]**.

### 3.2 Dates (as reported; the Digital Omnibus final text is **[verify]**)
- Prohibited practices and **AI literacy (Art. 4)**: since 2 Feb 2025. **Already applies.**
- **Transparency (Art. 50)**: 2 Aug 2026, not delayed by the omnibus as reported.
- High-risk via **Annex I** (AI that is, or is a safety component of, an MDR device needing a
  notified body): moved by the Digital Omnibus from 2 Aug 2027 to **2 Aug 2028** (political
  agreement 7 May 2026; secondary sources report adoption in mid-2026). Stand-alone Annex III:
  2 Dec 2027.

### 3.3 Classification
An AI feature is high-risk under Art. 6(1) **only if** it is itself a medical device (or safety
component) that needs a notified-body assessment, i.e. MDR class IIa or higher. So the AI Act
question reduces to §4 (MDR). Features that only store, search, summarise for administration, tag
or translate are not high-risk, but Art. 4 and Art. 50 still apply.

### 3.4 Findings

| # | Finding | Evidence | Risk |
|---|---|---|---|
| A1 | `replace`/`append` actions (Create, Conclusion, Diagnostic, RAPNO, Rewrite, Translate) write straight into the report. No preview or accept step; "Ctrl+Z undoes it". D15 chose this deliberately. Weak human oversight for clinical text. | `assets/js/editor.js:1700-1708`, `assets/js/editor-ai.js:9-23` | **H** |
| A2 | No AI provenance visible in the report, frontmatter, page view or PDF; only the revision note `assisted:` and the audit line. A reader of the PDF cannot tell AI-drafted text from the doctor's. | `src/Controller/EditorController.php:632-658`, `templates/print/` | **H** |
| A3 | Bulk `pages:summarize` / `pages:tag` write AI output into **signed** reports with the signature carried over (D66). | `src/Storage/FileTree.php:221,277-286` | M |
| A4 | No AI-literacy material for clinicians (limits, hallucination, which data leaves the network). Art. 4 obligation of the deployer. | `data/pages/docs/reporion/ai/*` is technical only | M (D) |
| A5 | Answers are not tied to a prompt version or model version beyond "host · model"; no accuracy evaluation; no feedback or incident channel. | `src/Service/Ai/Assistant.php:319-330` | M: *prompt version addressed in this branch (`prompt_sha` on `ai.call`); evaluation and feedback remain* |
| A6 | Free OpenRouter models change silently; no register of which model is approved for which clinical action. | `data/settings.yaml` | M |
| A7 | `AiController::complete` checks only `canWrite`; the UI says only radiologists get the assistant on reports. **[verify in code]** | `src/Controller/AiController.php:67` | L |

---

## 4. Medical Device Regulation (Reg. 2017/745) and MDCG 2019-11

This is a **qualification analysis**, not a verdict. Software is a medical device when its intended
purpose (from labels, UI wording, docs, prompts) is a medical one for an individual patient:
diagnosis, prediction, prognosis, treatment decisions. Under **Rule 11**, software that provides
information used for diagnostic or therapeutic decisions is at least **class IIa**.

| Feature | Likely qualification | Why |
|---|---|---|
| Storage, search, timeline, export, templates, accession numbers, workload statistics | **Not MDSW** | Archiving, communication, administration (MDCG 2019-11 examples) |
| Summary, tags, translate, rewrite, commit note | Probably not | Simple text transformation without a medical purpose of its own; translation of a clinical text is borderline |
| `conclusion`, `diagnostic` ("most likely diagnosis + alternatives") | **Likely MDSW, IIa+** | Diagnosis for an individual patient |
| `urgent` (critical/urgent + whom to call) | **Likely MDSW, IIa–IIb** | Triage / prioritisation |
| `rapno` (CR/PR/SD/PD + % change) | **Likely MDSW** | Treatment-response category drives therapy |
| `workup` ("next steps" from the MoH imaging guide) | **Likely MDSW** | Management recommendation |
| `presign` AI check, laterality, `sex_mismatch`, `not_concluded` | Borderline | A per-patient error check on a medical record. Arguably "a second pair of eyes" for documentation, but the wording ("red flags") reads clinical |
| RADS extraction (`Rads.php`) | Probably not | Copies a category the doctor wrote into a tag; no new information |
| Guide "caution" (exam discouraged for this indication) | Borderline | Appropriateness/justification advice per patient |
| `clinicgen` / `dossier` "suggestions": differential, protocol, red flags | **Likely MDSW** | |

The README line "Not a medical device" (`README.md:169`) does not decide this; the intended purpose
shown in the UI and prompts does. *This branch adds an "Intended use" section to the README and a
line under the assistant's actions (draft, not a diagnosis, not a medical device, the signer stays
responsible). That states the purpose, but it does not change what the diagnosis, urgency and
RAPNO prompts do. Narrowing or disabling those remains the P1 decision below.*

**Options:**
1. **D, in-house exemption (MDR Art. 5(5)).** For *health institutions* that make and use the device
   in-house, without transfer to another legal entity, under an appropriate QMS. They must
   document why no CE-marked device meets the need, inform the competent authority (**ANMDMR**), keep a
   public declaration and meet the Annex I safety requirements. Conditions are **[verify]**; it
   does not cover a team that is not a health institution, nor sharing the tool with others.
2. **P, narrow the intended purpose.** Re-word and re-scope these actions as writing aids
   (structure, completeness, style), remove "diagnosis", "urgency", "response category" outputs, or
   ship them **disabled by default** with an explicit statement that they are not intended for
   diagnosis or triage. Wording alone is weak if the function is plainly diagnostic.
3. **CE marking.** Class IIa+ with a notified body, ISO 13485, IEC 62304, ISO 14971, clinical
   evaluation. Disproportionate for this project.

Recommendation: **option 2 for the public distribution now** (P). For the deployment (D), either
option 1 through the hospital or keep the likely-MDSW actions switched off for clinical use.

---

## 5. Electronic signature: eIDAS (910/2014, amended by 2024/1183) and Law 214/2024

- Today "signed" means a sha256 digest of the canonical bytes, plus the session user, plus a
  typed stamp code. No key, certificate, timestamp or PAdES. (`src/Storage/FileTree.php:374-410`)
  → at most a **simple electronic signature**.
- **No re-authentication at signing** (`src/Controller/SignController.php:60-84`); a stolen
  session can sign.
- **D66 carried signatures:** metadata changes get a fresh digest under the last signer's name
  without any action by that signer. This weakens "the signer meant this content".
- The revision hash chain is unkeyed: tamper evidence against accidents, not against an admin
  (`src/Storage/Revlog.php`).
- **[verify]:** which electronic-signature level Romanian rules require for a radiology report to
  count as a medical document (Law 214/2024, which replaced Law 455/2001; MS/CNAS rules for
  electronic medical documents).

Remediation:
- **M:** step-up (password or TOTP) at signing, reusing the 2FA in this branch.
- **M:** carried signatures must record `carried_by` and never claim the human re-signed.
- **L:** an external PAdES/qualified signature on the exported PDF, if required.

---

## 6. NIS2 (Dir. 2022/2555), Romanian GEO 155/2024 (amended by Law 124/2025)

- Health is an essential/important sector. Medium and large providers (≥ 50 staff or
  ≥ €10 M turnover) are in scope; small ones generally are not. **[verify]** for each site
  (registration with DNSC). Law 124/2025 added healthcare entity categories (definitions **[verify]**).
- Hospitals in scope must manage **supply-chain** risk, so they will ask what Reporion does about
  the following. Code gaps:

| # | Gap | Evidence | Risk |
|---|---|---|---|
| S1 | **No CSRF protection** (no token, no Origin/Referer check); SameSite=Lax only | `src/` (grep), `docs/architecture-api.md:127` | **H**: *addressed in this branch (`Http\SameOrigin`)* |
| S2 | **No MFA** (D35) | `src/Http/Session.php:18` | **H**: *addressed in this branch* |
| S3 | Stateless cookies survive logout and password change; "remember me" slides for 30 days | `src/Http/Session.php:207-238` | **H**: *addressed in this branch (session epoch)* |
| S4 | A draft report can be made `unlisted` (anonymous by link, URL holds the patient name) without the acknowledgement `public` needs | `src/Service/Publishing.php:82-84` | **H**: *addressed in this branch (`Publishing::exposes()`)* |
| S5 | No HSTS, CSP, Permissions-Policy, HTTPS redirect | `.htaccess`, `docs/deploy-lighttpd.md:43-45` | M: *headers addressed in this branch (`Http\SecurityHeaders`); the HTTPS redirect stays the web server's job* |
| S6 | `Secure` flag trusts `X-Forwarded-Proto` without checking `trusted_proxies` | `src/Http/Request.php:68-69` | M |
| S7 | DICOM without TLS; HIS over plain HTTP allowed; rsync daemon plaintext | `plugins/dicom`, `plugins/hipobridge/README.md:51` | M |
| S8 | No per-account lockout; admin-created passwords need only be non-empty | `src/Controller/AuthController.php:49-56`, `src/Controller/AdminUsersController.php:62-69` | M |
| S9 | Audit log not tamper-evident; best-effort write | `src/Audit/AuditLog.php:23-27,82-110` | M |
| S10 | Owners (even non-radiologists) read every report (least privilege) | `src/Search/Query.php:57-58` | L |

---

## 7. European Health Data Space (Reg. 2025/327)

- In force 26 March 2025. **Medical imaging studies and imaging reports** are a priority category
  in the **second group: 26 March 2031** (patient summaries / ePrescriptions: 2029). Full scope 2035.
  **[verify]** against the transitional article.
- If Reporion is placed on the market as an **EHR system** handling imaging reports, it will need
  the harmonised components (interoperability, logging) and **self-certification/CE marking for
  EHR systems** by then. Implementing acts with specifications are due by March 2027.
- The patient's right to access imaging data electronically and to see **who accessed it** →
  again G3 and G9. Low urgency now, but it is a reason to design read logging and patient export properly.

---

## 8. Open-source project (maintainer view)

- **Cyber Resilience Act (Reg. 2024/2847):** free software that is **not monetised** is outside the
  CRA. An *open-source steward* (a legal entity that systematically supports non-commercial OSS
  for commercial use) has light duties; manufacturers report actively exploited vulnerabilities
  from 11 Sep 2026. Commission/ENISA FAQs reportedly put steward reporting at 11 Dec 2027
  **[verify]**. Full CRA: 11 Dec 2027. Today Reporion is most likely outside scope (individual,
  non-monetised). That changes if it is sold, supported for a fee, or shipped by a company.
  Keep `SECURITY.md` and a disclosure process anyway.
- **Product Liability Directive 2024/2853** (transposition by 9 Dec 2026): software including AI is
  a "product"; free OSS developed **outside a commercial activity** is excluded.
- **GPL-3.0:** licence and SPDX headers are present. Disclaimer of warranty applies to the
  software, not to how a deployment uses it.
- **Intended-use statement:** missing. Needed in README and in the UI (see §4 option 2).
- **No patient data in the repo** (invariant 10): good. Keep test fixtures synthetic.

---

## 9. Prioritised remediation

Type: **C** = code (this repo), **Doc** = documentation, **Org** = organisational (the deployment).

| P | Item | Type | Ref |
|---|---|---|---|
| P0 | DPIA, ROPA, DPO decision, processor list with DPAs and transfer basis for every AI server | Org | G1, G11 |
| P0 | Restrict clinical AI to local/EU servers, or confirm DPAs + SCCs and zero-retention; drop OpenRouter free models as default | Org + C (F4) | G1, A6 |
| P0 | TOTP 2FA, trusted devices, session revocation | C (this branch) | S2, S3 |
| P0 | CSRF (Origin check) | C (F1) | S1 |
| P0 | `unlisted` needs acknowledgement on reports | C (F2) | S4 |
| P1 | AI provenance in the report + accept step for `replace` | C (F3) | A1, A2 |
| P1 | Read logging (`page.read`) | C (F5) | G3 |
| P1 | Decide the MDR position: narrow or disable diagnosis/urgency/RAPNO/workup actions; intended-use statement | C + Doc (F9) | §4 |
| P1 | Encrypted, off-host backups; keep `conf/local.php` separate | Org + C | G4 |
| P1 | Redactor: scrub contacts/dates in report text; unit tests | C (F7) | G2 |
| P2 | Security headers / HTTPS redirect / proxy-aware Secure flag | C (F6) | S5, S6 |
| P2 | Keyed patient hash (HMAC) | C (F8) | G5 |
| P2 | Step-up at signing; carried-signature provenance | C (F10) | §5 |
| P2 | Retention setting + review report; audit/journal pruning; purge media and import maps | C | G7, G8 |
| P2 | Patient data export (Art. 15/20) | C | G9 |
| P2 | AI-literacy page for clinicians; model register; prompt version in audit | Doc + C | A4–A6 |
| P3 | Audit hash chain / off-host shipping; DICOM TLS; access-log guidance | C + Doc | S7, S9, G6 |
| P3 | Privacy notice page on the public site | Doc | G10 |
| P3 | EHDS readiness (2031), CRA if monetised | — | §7, §8 |

## Deployer checklist (D)

- [ ] DPO appointed or decision documented (Law 190/2018 Art. 4 safeguards, GDPR Art. 37)
- [ ] ROPA entry: "radiology reporting: Reporion" (purposes, categories, recipients, retention, transfers)
- [ ] DPIA covering AI egress, de-identification limits, public pages, backups
- [ ] Processor register: hosting, backup target, every AI server (slot, vendor, region, DPA, SCCs, retention)
- [ ] Clinical AI policy: which actions are allowed, which model, who may use them; staff AI-literacy session (AI Act Art. 4)
- [ ] MDR position recorded (in-house Art. 5(5) through the hospital, or likely-MDSW actions off)
- [ ] Retention period per site from the unit's archival nomenclator
- [ ] Breach procedure (72 h to ANSPDCP; NIS2 incident reporting to DNSC if in scope)
- [ ] 2FA required for owners and radiologists (`auth.require_2fa`)

## Sources consulted (2026-12)

- AI Act Digital Omnibus: [Gibson Dunn](https://www.gibsondunn.com/eu-ai-act-omnibus-agreement-postponed-high-risk-deadlines-and-other-key-changes/), [Pure Global](https://www.pureglobal.com/news/eu-ai-act-omnibus-high-risk-dates-2028), [Legalithm tracker](https://www.legalithm.com/en/blog/ai-act-medical-devices-deadlines-omnibus-tracker)
- EHDS: [European Commission](https://health.ec.europa.eu/ehealth-digital-health-and-care/european-health-data-space-regulation-ehds_en), [EUR-Lex 2025/327](https://eur-lex.europa.eu/eli/reg/2025/327/oj/eng), [Kennedys](https://www.kennedyslaw.com/en/thought-leadership/article/2026/the-european-health-data-space-is-in-force-implications-for-healthcare-medtech-and-life-sciences)
- CRA: [anwalt.de analysis](https://www.anwalt.de/rechtstipps/cyber-resilience-act-reporting-for-open-source-software-stewards-11-september-2026-or-11-december-2027-282162.html), [Travers Smith](https://www.traverssmith.com/knowledge/knowledge-container/the-eu-cyber-resilience-acts-vulnerability-and-incident-reporting-requirements-are-now-live/)
- Law 190/2018: [legislatie.just.ro](https://legislatie.just.ro/Public/DetaliiDocumentAfis/203151), [ANSPDCP](https://dataprotection.ro/servlet/ViewDocument?id=1520)
- NIS2 Romania: [CMS](https://cms.law/en/rou/legal-updates/romania-expands-scope-of-nis2-implementation), [Clifford Chance](https://www.cliffordchance.com/briefings/2025/12/navigating-nis2-cybersecurity-compliance-obligations-for-romanian-companies.html)
- Imaging retention draft: [Capital.ro](https://www.capital.ro/cnas-schimba-regulile-pentru-pacienti-si-spitale-retete-pe-3-luni-pentru-bolnavii-cronici-si-rezultate-imagistice-pastrate-online-10-ani.html)
