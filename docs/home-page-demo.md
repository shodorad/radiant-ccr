# Home page demo: spec and CCR facts to a rendered page in one action

Built Mon 7 Dec 2026 on branch `feature/ccr-fact-model`. The Step 1 audit (before) is in
`docs/home-page-audit.md`. The evidence for everything below is in `docs/demo/`. The live demo steps
are in `docs/demo/demo-script.md`.

## 1. What it does

```
specs/home.md ─┐
               ├─ generate-page ─▶ CCR MCP: context bundle (66 records, governed)
CCR facts ─────┘        │          site MCP: page model
                        ▼
              writer (Claude Opus, no tools) ─▶ page + sentence trace
                        ▼
              trace checks ─▶ fact judge ─▶ site_check_home_page      (up to 3 attempts)
                        ▼
              site_publish_home_page (preview only) ─▶ ccr_log_rendition
                        ▼
              localhost:3010   +   traceability map, gaps, run report
```

One command, `cd demo-bridge && npm run generate-page -- home`, takes about 5 to 9 minutes. The same
page can be generated from **Claude Desktop** with the `radiant-digital-home` prompt (section 8):
both pass one gate in the site MCP. Facts
change only through the CCR MCP (`node facts.mjs ...`, which calls `ccr_propose_fact_update` and
`ccr_apply_fact_update`).

## 2. Built

| Deliverable | Where |
|---|---|
| `generate-page` flow | `demo-bridge/generate-page.mjs`, `spec.mjs`, `trace-check.mjs`, `writer.mjs`, `preview.mjs`, `reset-site.mjs` |
| Fact changes through the MCP | Tools `ccr_propose_fact_update` and `ccr_apply_fact_update` (`ccr-d11/.../ccr_api/src/FactWriter.php`, `FactIndex.php`); role `ccr_fact_editor`, scope `ccr:facts:write`, client `fact-editor`; CLI `demo-bridge/facts.mjs`; change sets in `demo-bridge/fact-changes/` |
| Page spec | `specs/home.md` |
| Duplicate check | `ccr-d11/scripts/check-duplicates.php` (also run by the write tools before every write) |
| Publish check for approved wording | `demo-bridge/checks.mjs`: the headline and summary line must equal their message records |
| Gap tables | Before: `docs/home-page-audit.md` section 4. After: section 3 below |
| Traceability map | `docs/demo/traceability-home.md` (and `.json`) |
| Duplicate check output | `docs/demo/duplicates-before.json` (FAIL, 6), `duplicates-after.json` and `.txt` (PASS, 0) |
| Proof run logs | `docs/demo/proof-0` to `proof-5` |
| Demo script | `docs/demo/demo-script.md` |
| Tests | `demo-bridge`: 48 pass (9 new). `ccr-d11`: 47 pass, including `FactWriterTest` (5 new) |

**Facts written through the MCP** (`fact-changes/2026-12-07-home-page-*.json`):

- New `message.autonomous-enterprise-headline` ("The autonomous enterprise is where we take our
  customers.") and `message.autonomous-enterprise-supporting` ("Our solutions and services are how
  we get them there faster."). Source: Daily Marketing/Design Work Review, 3 Dec 2026, line 35,
  where Lam reads the positioning slide aloud.
- `message.autonomous-enterprise` (the theme) approved, effective from 3 Dec, cleared for the
  corporate website.
- The four market definitions and the organization definition were rewritten without the facts
  that other records hold: sub-market lists, market list, office countries, HQ city, the "six
  service areas" count.
- `home_page.radiant-digital` now references the theme and both messages. Render recipe 0.3.0:
  the headline and summary line copy the approved messages, and the lead-ins may draw on the
  positioning.

No content type was added or changed. The positioning fits the existing message type.

## 3. Gap table, after

| # | Slot | Before | After | Record |
|---|---|---|---|---|
| 1 | headline | Missing | **Yes** | `message.autonomous-enterprise-headline` |
| 2 | eyebrow | Partial | **Yes** | `message.autonomous-enterprise` |
| 3 | summary_line | Missing | **Yes** | `message.autonomous-enterprise-supporting` |
| 4 | meta_title | Yes | Yes | organization, theme |
| 5 | meta_description | Partial | **Yes** | messages, markets |
| 6 | stat | Missing | Missing (reported gap) | `claim.telecom-service-capacity` is a draft: no method |
| 7 | clients | Missing | Missing (reported gap) | No client with logo permission |
| 8 | solutions | Partial | Partial | `solution.rain` is a placeholder; `product.tracklynk-lite` is a consumer product |
| 9 | enablers | Yes | Yes | 6 services |
| 10 | markets | Yes | Yes, no duplicates | 4 markets, 16 sub-markets |
| 11 | use_cases | Yes | Yes | 12 use cases |
| 12 | leadership | Yes | Yes | 13 people (Gil Tadmor's organization still unconfirmed) |
| 13 | careers | Yes | Yes | organization, services, markets |
| 14 | closing | Yes | Yes | theme, messages, persona |
| 15 | address | Yes | Yes | `location.vienna-va-headquarters` |
| 16 | section order | Yes | Yes | recipe 0.3.0 |

**Before: 9 yes, 4 partial, 3 missing. After: 13 yes, 1 partial, 2 missing.** The two that are
still missing need an owner. Nothing on this machine is a source for them.

## 4. Proof (Step 5), run on 7 Dec 2026

| Check | Result | Evidence |
|---|---|---|
| One action produces a complete, rendered page, from a clean state | **Pass.** The page was removed, then `generate-page` published it in 511 s | `proof-0-clean-state.log`, `proof-1-generate.log` |
| Every section in the home page model is filled | **14 of 16.** Stat and clients are left out with their reasons, because the CCR has no approved source | `traceability-home.md`, "Gaps" |
| Traceability covers 100% of factual claims; zero unsourced | **Pass.** 46 of 46 factual sentences and 57 copied values trace to a record, field and revision; 1 sentence states no fact; 0 unsourced claims | `traceability-home.md` |
| No fact is stored in more than one CCR record | **Pass.** 142 records, 272 values, every state except retired: 0 findings (before: 6) | `duplicates-after.txt`, `duplicates-before.json` |
| Changing one fact through the MCP and re-running updates the page, with no other edits | **Pass.** Headline record 993 → 1020 through `ccr_apply_fact_update`; the regenerated page shows the new wording and cites revision 1020. Restored to the approved wording (1023) and regenerated | `proof-2` to `proof-5` |
| `site_check_home_page` passes | **Pass.** `would_publish`: 11 checks passed; client naming not applicable (no clients on the page) | `run-report-home.md` |

The three runs took 511 s (3 attempts), 504 s (2) and 346 s (1). Model use was about $1.30 to $2.70
per run at list price, billed to the signed-in Claude Code account. Each run is logged in the CCR as
renditions 10, 11 and 12. The preview site holds the third run.

What the checks prove and what they do not. The trace checks are deterministic: every sentence is
traced; every record cited is in the bundle at that revision; every name and number appears in a
cited value; counts equal the page; a sentence with no fact names, counts and claims nothing. They do
not prove that a sentence means what its values say. The fact judge (a second model call) covers
that, and it can be wrong in either direction. A person still reviews the page before it goes live.

## 5. Decisions I made, which Lam should confirm

(Section 8 adds the Claude Desktop path.)

1. **The Drupal 11 CCR, not `radiant-ccr`.** The brief's `list_content` and `get_content` belong to
   the Drupal 10 test build, which has no home page facts.
2. **The positioning's source is the 3 Dec transcript.** The deck and the positioning doc are not on
   this machine. Lam said on that call that the deck is "internal socialization". The two sentences
   are now cleared for the public website, effective 3 Dec, where the spec had 2027. **Confirm they
   may go public before anything leaves the preview.**
3. **Apply approves in one step** (build notes, departure 19). The other option is apply saving a
   draft that a person approves in the editor.
4. **Two approved sentences are reused word for word.** On 1 Dec Lam objected to stored wording.
   This is approved positioning, not designer copy, and the recipe and checks allow only these two.
5. **The old framing stays in the CCR as a fact** ("Digital transformation and applied AI services
   company", as the site states it). The spec bans that framing on the page.
6. **The spec's limits are tighter than the CMS's,** to cut content (for example, summaries at 110
   characters against the CMS's 160).

## 6. Open issues

1. **Stat and clients** need an owner: a method for the telecom figure (the title says 5x, the body
   says 50%), and logo permission for at least one client.
2. **Solutions.** RAIN has no definition. Tracklynk Lite is "a consumer OBD vehicle tracking
   bundle" on an enterprise page: keep it or drop it from the assembly?
3. **Run time.** 6 to 9 minutes, mostly the writer producing the page and the trace. The first
   attempt is sometimes refused by the judge. Fine for a demo with narration; to make it faster,
   send the writer only the records each slot may use.
4. **`load-homepage.sh` overwrites MCP changes.** After a reload, re-apply
   `fact-changes/2026-12-07-*.json` in order. The proof changes are in the revision history only.
5. **One service account writes every fact.** `requested_by` is free text. Per-person identity waits
   on Entra SSO.
6. **The hybrid content model is not built.** I added no Markdown narrative field and no shared fact
   type, because both change content types other pages use (C2 and C4 in `docs/current-state.md`).
   The home page did not need them.
7. **The duplicate check is literal.** It finds equal text, a record's text that lists or counts
   linked records, and repeated titles. It misses the same fact reworded, and a value restated in
   another record's prose (a city named in a definition). Both need semantic matching (section 7).
8. **The source location** (slide, page, line) goes into the governance notes and the revision log.
   It needs its own field (M3 in `docs/current-state.md`).
9. **Home page only.** The site MCP's page model and checks are home page shaped.
10. **Mock records share the database** (`mock/`). The checker reports them separately; there were 0
    findings.

## 7. Next phase: what it needs, and the hooks already in place

**Fact extraction (website or deck to CCR)**

- *Readers.* A website snapshot like `ccr-d11/homepage/sources/` (dated, one text file per page)
  and a deck reader that keeps slide numbers (python-pptx).
- *An extraction skill,* stored as a `g_skill` record so it is versioned and governed. It breaks a
  source into candidate facts at the level a page needs, maps each to a bundle, key and field, and
  keeps the quote and its location.
- *Matching before writing.* `ccr_propose_fact_update` already reports duplicates, restated lists
  and counts, and the records that reference a record. Missing: a "find similar" tool for reworded
  duplicates (semantic search: the vector store is still open, and adding embeddings needs your
  approval).
- *Labels and a review file.* new, duplicate, conflict (same key and field, a different value: stop
  and list it) or update. The review file format is the `facts.mjs` change-set format, so
  `node facts.mjs propose <file>` is the review and `apply` is the write.
- *A source-location field* (M3) and an owner for each source.

**Periodic duplicate checker**

- *The job exists:* `check-duplicates.php --json=-` reads every record in every state, scopes to
  an assembly, exits 1 on a finding in scope, and changes nothing.
- *To build:* a schedule (DDEV cron locally, CI or Drupal cron on stage); keep the last report and
  report only new findings; send each finding to someone (a Jira or Teams task); one scope per
  page or assembly, not only the home page.
- *Rules to add:* a short value restated in prose (an HQ city inside a definition), conflicts (two
  records giving different values for one fact), and reworded duplicates (semantic, as above). It
  never fixes anything: fixes go through `ccr_apply_fact_update` with a source.

## 8. From Claude Desktop (added 7 Dec 2026)

Claude Desktop already has the `ccr-d11` and `radiant-site` connectors. Since this change:

- **One gate.** `site_check_home_page` and `site_publish_home_page` require the page's sentence
  trace and run every check `generate-page` runs: the CCR checks, the trace, the spec's rules and
  the fact judge (`demo-bridge/publish-checks.mjs`). A page without a trace is refused. If the
  judge cannot run, the page is refused. `generate-page` now uses this gate as well, so there is
  one implementation.
- **The spec is served:** `site_get_page_spec` returns `specs/home.md` and the CCR records each
  slot may cite. `site_get_home_page_model` describes the trace format.
- **The prompt's instructions were updated through the MCP** (`skill.radiant-digital-home` 0.3.0,
  revision 1026): read the spec, copy the approved messages, send the trace, check until
  `would_publish`.
- **The traceability map is written on every publish,** to `demo-bridge/generated/home/<time>/`,
  whoever published.
- **Fact changes from chat.** The two fact tools are visible in Desktop. The connector uses the
  `fact-editor` client from `demo-bridge/.env`.
- **Preview only.** `site_publish_home_page` refuses a site that is not local.

Tested here: the five site tools, `rehearse.mjs` (the stand-in page passes the CCR checks and is
refused at the trace stage; five tampered copies are refused), 52 unit tests, and a
`generate-page` run through the new gate. It passed on the first attempt in 304 s, rendition 13
(`docs/demo/proof-6-single-gate.log`). An earlier run that day failed after three attempts and
published nothing; two of its refusals were checker errors, which are now fixed.

**Not tested: a run in Claude Desktop itself.** Restart Claude Desktop first: it loads the
connectors' code only at start. The judge runs Claude Code headless from the site connector's
process. It was tested with a bare environment, but not under Desktop.

**Paused:** the `radiant-digital-home-markets-first` prompt writes its own headline, which the
assembly's approved headline now rules out. Update its recipe and skill the same way, or retire
it: Lam to say whether the variant is still wanted.
