# CCR and MCP: current state

Written Mon 7 Dec 2026, before any change for Lam's 3 Dec asks (R1 to R7).
Branch `feature/ccr-fact-model`, cut from `ccr-d11-homepage`.

How this was checked: by reading the code, the model files, the seed and
home page records, the tests and the build notes. Nothing was run. Docker was
not running on 7 Dec, so both Drupal sites were down and every count below
comes from the files and from the reports dated 2 Dec. The 3 Dec review has no
transcript on disk (the newest is 2 Dec), so the requirements are taken from
the task brief.

## 1. Two CCRs live in this repo

The brief describes one CCR with an MCP called `radiant-ccr` that exposes
`list_content` and `get_content`. That is correct for the first of two
separate stacks. The home page facts and the generation chain are in the
second.

| | Drupal 10 POC | Drupal 11 CCR v1.0 |
|---|---|---|
| Folders | `ccr/`, `mcp/`, `renderer/`, `fixtures/`, `deploy/` | `ccr-d11/`, `demo-bridge/`, `site-cms/`, `site-web/` |
| MCP server name | `radiant-ccr` (TypeScript, `mcp/src/server.ts`) | `ccr` (Drupal module `ccr_mcp`), reached locally through `demo-bridge/ccr.mjs` |
| Tools | `list_content`, `get_content`. Both read-only. Confirmed in code | `ccr_get_context_bundle`, `ccr_get_record`, `ccr_search`, `ccr_list_claims`, `ccr_get_generation_rules`, `ccr_list_skills`, `ccr_get_skill` (read) and `ccr_log_rendition` (the only write) |
| Content types | 2: `company_overview` (fielded) and `case_study` (title, client name, one text blob) | 42 bundles in four layers (section 2) |
| What it produces | A template-filled `.pptx` | The radiant.digital home page, written by a model and published to a second Drupal |
| Committed | Yes, on `main` | Base build committed on this branch. The 2 Dec rework is not committed (section 7) |

`CLAUDE.md` says the two must not be mixed. **Recommendation: build R1 to R6
on the Drupal 11 CCR and leave the Drupal 10 POC as it is.** The Drupal 11
CCR is built to Lam's own configuration spec and it holds the facts, the keys,
the workflow and the home page chain. The Drupal 10 POC has none of them. The
rest of this document describes the Drupal 11 CCR unless it says otherwise.

## 2. Content types and fields (Drupal 11 CCR)

The model is data: `ccr-d11/model/*.yml`. `scripts/build-model.php` builds the
bundles from it, `scripts/export-recipe.php` writes the recipe, and
`config/sync` is exported. Nobody edits config by hand.

### Layers

| Layer | Prefix | Bundles | Holds |
|---|---|---|---|
| Domain | `d_` | 19 | Facts about a thing. "No marketing copy, no adjectives, no bios" (spec 8) |
| Fragment | `f_` | 11 | One governed statement or measurement, with verification |
| Assembly | `a_` | 7 | A working title, an intent and ordered references. No content of its own |
| Generation | `g_` | 5 | The rules for writing: brand voice, channel spec, guardrails, render recipe, skill |
| Taxonomy | `t_` | 12 vocabularies | Controlled terms with SKOS fields |

### Bundles

| Layer | Bundles |
|---|---|
| Domain, who | `d_organization`, `d_person`, `d_client`, `d_location`, `d_credential` |
| Domain, offer | `d_product_line`, `d_product`, `d_feature`, `d_package`, `d_platform`, `d_platform_component`, `d_solution`, `d_service`, `d_integration` |
| Domain, market | `d_market`, `d_sub_market`, `d_use_case`, `d_persona`, `d_contract_vehicle` |
| Fragment | `f_claim`, `f_metric`, `f_engagement`, `f_team_role`, `f_testimonial`, `f_message`, `f_value_prop`, `f_insight`, `f_recognition`, `f_client_reference`, `f_faq` |
| Assembly | `a_company_overview`, `a_home_page`, `a_product_line_overview`, `a_product_overview`, `a_service_overview`, `a_solution_brief`, `a_case_study` |
| Generation | `g_brand_voice`, `g_channel_spec`, `g_guardrail`, `g_render_recipe`, `g_skill` |

Ten more assemblies are named in the spec and not built. One of them is
`a_market_overview`, the source for market pages.

The full field list is in `model/domain.yml`, `fragment.yml`, `assembly.yml`
and `generation.yml`. The fields that matter for R2 and R3:

| Bundle | Discrete fact fields (examples) | Free text |
|---|---|---|
| `d_organization` | legal name, type, **founded year**, UEI, CAGE code, NAICS, employee range, headquarters, offices, credentials | definition (300), mission (long) |
| `d_market`, `d_sub_market` | segment term, compliance, contract vehicles, buyer personas, preferred proof | definition (300), buying process (long) |
| `d_service`, `d_solution`, `d_product`, `d_product_line`, `d_platform` | type, lifecycle stage, markets, personas, features, pricing model | definition (300) |
| `d_use_case` | markets, industry, products, solutions, services | problem statement (500) |
| `d_person` | job title, status, years of experience, education, location | none |
| `f_metric` | measure, value, unit, direction, baseline, period | method (500) |
| `f_claim` | type, subject, supporting metrics, qualifier, superseded by | statement (280) |
| `f_message` | type, scope, audience, priority | text (500) |

No bundle has a Markdown narrative field. The only Markdown field in the
model is the body of a skill (`g_skill.field_skill_body`).

### On every record

Each `d_`, `f_`, `a_` and `g_` record carries the governance set
(`model/governance.yml`): a stable key, owning organization, owner, source
type, source links, source file, verified by, verified on, confidence, review
by, effective dates, usage rights, allowed channels, client naming,
sensitivity, AI use and governance notes.

- **Stable key.** `<bundle without prefix>.<slug>`, for example
  `market.federal` or `organization.radiant-digital`. Unique per bundle and
  locked after first approval. Records refer to each other by key.
- **Workflow.** Draft, in review, approved, needs refresh, retired. Only
  approved records leave the CCR, and only for a channel and a use the record
  allows.
- **Verification.** Fragments need a verifier, a date and a confidence level
  before approval. Claims and metrics need a source link.

### How content is stored and loaded

Records are Drupal nodes with revisions. Content reaches the CCR three ways:
the editor UI, the seed loader (`drush ccr:seed`, Migrate API, JSON files
under `seed/<layer>/<bundle>.json`, matched by stable key, safe to run twice),
and the local loaders `load-homepage.sh` and `load-mock.sh`, which point the
same loader at `homepage/` and `mock/` and then approve locally.

`seed/` holds only what the spec states and nothing in it is approved.
`homepage/` holds 101 fact records restated from radiant.digital, each with
the supporting quote kept beside it in `_evidence`. They are approved locally
by a script and by no owner. `mock/` is invented demo content.

Two loader behaviours matter for any migration:

- A field named in any record of a file is written on every record in that
  file, as empty where a record leaves it out.
- The loader saves every record in the folder again, which creates a new
  revision of each.

## 3. How generation works today

```
CCR (ccr-d11)  --ccr.mjs-->  Claude Desktop  --site.mjs-->  Website CMS (site-cms)  -->  site-web
 facts + rules                writes the copy                checks, then publishes
```

1. A person opens Claude Desktop and picks the `radiant-digital-home` prompt.
   The prompt is a `g_skill` record served by the CCR.
2. Claude calls `ccr_get_context_bundle` for the assembly
   `home_page.radiant-digital`. The bundle is the assembly, every referenced
   record two levels deep, the render recipe, the channel spec, the brand
   voice and the guardrails, filtered by governance. Records that fail are
   listed under `excluded` with the test they failed.
3. The render recipe is the page spec. It has 25 lines of the form
   `field | what to write | which kinds of record may feed it`.
4. Claude writes each field and lists the records it used:
   `{ text, sources: [{ ccr_key, ccr_revision }] }`.
5. `site_publish_home_page` reads the same bundle from the CCR and runs 12
   checks before it writes: cited records exist at the current revision, the
   recipe was followed, copied values match, figures come from approved
   claims, vocabulary and style, client naming, and no wording from the design
   preview. A page that fails is refused.
6. `ccr_log_rendition` stores the exact record revisions, the recipe and
   skill versions, the model and the guardrail results.

What this means for R1:

- **There is no single command and no button.** A person runs a prompt in a
  chat application and approves each tool call.
- **No script calls a model.** `demo-bridge/rehearse.mjs` runs the chain with
  no model and writes "Chain check" in every field. It must not be shown as
  generated output. That is what went wrong on 1 Dec.
- **The live run in Claude Desktop has not been done.** The five saved runs in
  `demo-bridge/runs/` are from a Claude Code agent given the same tools.
- **Only the home page exists as a surface.** The page shape, the limits and
  most checks in `demo-bridge/site-cms.mjs` and `checks.mjs` are written for
  that one page.

The Drupal 10 POC generates differently: the renderer fills a PowerPoint
template from one record, and a model is used only for the "Shorten to fit"
button (`renderer/lib/llm.js`, Anthropic SDK, needs `ANTHROPIC_API_KEY`; no
key is configured on this machine).

## 4. Requirements already partly met

| Req | Already there | Missing |
|---|---|---|
| **R1** spec plus facts to surface | A spec (render recipe), fact resolution (context bundle), model-written copy, checks and a publish step, for the home page | One command. A model call from a script. Any surface other than the home page |
| R1 citation map | Each generated field lists its records and revisions. `trace.mjs` prints field, text, records, rule | Sentence level. Fact level: a citation names a whole record, not the field the fact came from. A JSON file beside the output |
| R1 gaps | Missing sections are listed under `omitted`. `scripts/fact-coverage.php` lists every empty fact field | A visible `[MISSING: key]` placeholder. A gap report per run |
| R1 surface independence | The CCR side: assembly, recipe and channel spec are separate records, and the channel spec has an output format (pptx, html, markdown, json) | The bridge side is home page only. The spec names kinds of record, not the facts a section needs |
| R1 deck outline | A draft recipe `render_recipe.company-overview-deck` (12 sections), a draft deck channel spec and a draft skill | They need `a_company_overview`, which requires messages and three approved claims. The CCR has neither, so the path has never run |
| R1 federal market page | Approved locally: `market.federal`, 6 sub-markets, 12 use cases, FedRAMP on Defense | No assembly or spec for a market page. No tagline, buying process, contract vehicles (the site gives no dates) or approved credentials |
| **R2** discrete fields | 898 fact fields across the home page records. Size caps on text fields are enforced by `ccr_governance` | A Markdown field per content type, a heading template, a configurable cap |
| **R3** one place per fact | Records reference each other by key. Channel variants are not stored. Approved-only retrieval. Source links, verified on, workflow state | A reference to a single fact. `{{fact:key}}` syntax and a resolver. A source location (page, slide, section) inside the CCR. A list of what references a fact |
| R3 Fact content type | `f_claim` and `f_metric` are atomic, sourced, verified records already | A general shared fact record for facts that are not claims or metrics |
| **R4** agent maintenance | Read tools return records by key. `ccr_log_rendition` shows the pattern for a governed write with a write-once log entity. The bridge logs the calling client's name | Listing facts with status, source and back-references. Propose, apply, diff, impact list, audit log |
| **R5** ingestion | The practice exists by hand: `homepage/` facts are restated from the site with `_evidence` quotes, and `scripts/verify-evidence.mjs` checks 222 of them against a 31-page snapshot. The seed loader matches by key and creates no duplicates on a second run | A skill or workflow. Candidate extraction, matching, labels (new, duplicate, conflict, update), a review file, a separate approved write |
| **R6** integrity checker | Pieces: `verify-evidence.mjs`, `fact-coverage.php`, `check-no-preview.mjs`, `ModelIntegrityTest`, blocked deletion of referenced records | One command. Duplicate and conflict detection. Inline facts, broken references, orphans, Markdown checks |
| **R7** milestones | `next-review-plan.md` and `todays-task.md` in the workspace root, outside the repo | `docs/milestones.md` |

Tests in place: `demo-bridge` 39 (Node test runner, no Drupal needed),
`ccr-d11` 42 kernel and unit tests (about 9 minutes, needs DDEV), `mcp` 17
and `renderer` 50 (both counts from `CLAUDE.md`; none were run on 7 Dec).

## 5. Gaps that affect the demo

- **The Autonomous Enterprise positioning is not in the CCR.** The only
  record is the theme name, `message.autonomous-enterprise`, in draft, with
  internal use only. Its governance note says the headline, supporting
  statement and pillars have not been supplied. The home page facts were
  restated from the current site, which carries the older "Applied AI"
  positioning.
- **Two of the three Inputs are not on this machine.** The positioning deck
  and the positioning notes have no path in the brief and no file with a
  matching name was found. The third Input is here: 31 pages of radiant.digital
  as retrieved on 27 Jul 2026, in
  `ccr-d11/homepage/sources/radiant.digital-2026-07-27/`. It has the home page
  and the six federal department pages. The current site has no single
  federal market page.
- **The founding year is in no source.** `d_organization` has the field
  (`field_founded_year`) and it is empty. The site snapshot does not state the
  year. Under the brief's rule it goes to the gap report unless the positioning
  deck states it.
- **No figure is approved.** The three claims and three metrics are in draft
  because no source gives a method. The 5x statistic appears only in a case
  study title.
- **40% of fact fields are filled** (362 of 898, 2 Dec). The list is in
  `ccr-d11/docs/home-page-facts.md`.

## 6. Conflicts between the asks and the repo

Each needs a decision. The recommended option is first.

**C1. Which CCR.** Covered in section 1. Recommended: the Drupal 11 CCR.

**C2. A shared Fact content type against the spec's typed records (R3).** In
the spec a fact is a field on a typed record. The founding year is
`field_founded_year` on the organization, and every surface reaches it
through a reference to that record. It is already stored once.

- *Option A, recommended.* Keep typed fields as the home of a fact. Give
  every discrete field a fact key, `<record key>.<field>`, for example
  `organization.radiant-digital.founded_year`, with short aliases such as
  `company.founded_year`. Add a small `f_fact` bundle for shared facts that
  have no typed home, such as a tagline. One resolver handles both, so
  `{{fact:key}}` works the same way everywhere. Nothing moves and nothing is
  duplicated. The cost: source and verification stay per record, not per
  fact, unless a fact is given its own `f_fact` record.
- *Option B.* Move every shared fact into `f_fact` records and have typed
  records reference them. This matches the record shape in the brief exactly
  and gives each fact its own source and verification date. The cost: it
  departs from spec sections 8 and 9, it empties fields the schema.org mapping
  and JSON-LD export read, and it turns several hundred fields into records
  that each need an owner and an approval.

**C3. Status names.** The brief has draft, approved and deprecated. The
workflow has draft, in review, approved, needs refresh and retired.
Recommended: keep the workflow and document "deprecated" as retired. No
migration.

**C4. A Markdown narrative field against "facts only" (R2).** Spec section 8
says domain records hold no narrative, and the model says no formatted text
anywhere. Lam's 2 Dec "Wikipedia page" idea and R2 ask for the opposite.
Recommended: add one Markdown field to the domain bundles that describe a
subject (organization, market, sub-market, product line, product, platform,
solution, service, use case, persona), with required headings and a cap, and
leave fragments, assemblies, generation records, people, locations and
clients without one. The spec needs an update in the same change.

A related finding: several 300-character definitions restate facts that are
held elsewhere. The organization's definition names the headquarters city and
the office countries, which are also location records. The Federal market's
definition lists its six sub-markets, which are also records. Under R3 these
become references.

**C5. Write tools against a read-only repository (R4).** The spec makes
JSON:API read-only, and the MCP has one write, the rendition log.
`apply_fact_update` changes approved content, and the workflow lets only an
approver approve. Options: (a) recommended, the apply call saves a new
approved revision when the calling client holds a new `ccr:facts:write`
scope, and the audit entry records who asked; (b) the apply call saves a
draft revision that an approver approves in the editor, which is safer and
means "apply" does not make the change live. Lam decides. A changed value
also makes the old verification date wrong, so apply has to reset it or set
it from the new source.

**C6. `[MISSING: key]` placeholders against "a gap is reported, never
filled".** Today a section with a missing fact is left out and listed, and the
publish server refuses any value that starts with PLACEHOLDER. Recommended:
the generator writes placeholders into its output file and the gap report, and
the publish step keeps refusing a page that contains one. A placeholder is
then visible in review and cannot reach the live site.

**C7. One command needs a model.** No script calls a model today, and scripted
output must not be presented as generated. Options: (a) recommended for local
use, the command runs Claude Code headless (`claude -p`) with the two
connectors, which needs no new key or dependency; (b) the command calls the
Anthropic API with the SDK the renderer already uses, which needs an API key
and is billed per run. The pipeline can take either behind one writer
interface. With no writer it stops after resolving facts and says so.

**C8. Where a surface spec lives.** Today's spec is a render recipe stored in
the CCR and tied to an assembly bundle. The brief's spec lists sections and
the facts each needs, and must work for a page and a deck. Recommended for
Phase 1: spec files in the repo (`specs/*.json`), so no schema change is
needed, with the option to store them as render recipes later.

**C9. Approved on ingestion (R5).** `CLAUDE.md` says nothing seeds as
approved, and fragments cannot be approved without a verifier. The brief has
the write step store approved items. Recommended: the human approval of the
review file is the approval, recorded with the reviewer's name as verifier.
Lam confirms.

**C10. Dates.** `CLAUDE.md` still gives the Drupal 10 plan: phase 1 on 4 Dec
and a PowerPoint on 30 Dec. The brief gives a deck draft from Lam on 18 Dec
and a Q1 2027 launch. `docs/milestones.md` will follow the brief.

## 7. State of the working tree

- The last commit on this branch is the 30 Nov home page chain. **All of the
  2 Dec rework is uncommitted**: 73 changed files and 118 new ones,
  including the sub-market type, the sourced facts, the publish checks and
  their tests. The new branch carries them along unchanged.
- Recommended: commit the 2 Dec rework as its own commit before any R1 work,
  so that this feature's changes can be reviewed and reverted separately.
- `origin/main` has the Drupal 10 POC only. Nothing from `ccr-d11` is pushed.

## 8. Proposed phase plan

| Phase | Requirement | What gets built | Where |
|---|---|---|---|
| 1 | R1 | A `generate` command: read a spec, resolve each section's facts from the CCR, have the writer produce sentences with citations, verify every citation, write the output, `citations.json` and `gaps.json`. Specs for the home page, the federal market page and a deck outline | New `generate/` folder beside `demo-bridge/`, reusing its CCR client and checks. `specs/` |
| 1 | R7 | First draft of `docs/milestones.md` | `docs/` |
| 2 | R2, R3 | `docs/fact-model.md`. Fact keys and aliases, the `{{fact:key}}` resolver, the Markdown field with its template and cap, the `f_fact` bundle, the migration of restated facts into references | `ccr-d11/model/`, `ccr_governance`, `ccr_api` |
| 3 | R4 | `ccr_list_facts`, `ccr_propose_fact_update`, `ccr_apply_fact_update`, the change log entity and the scope | `ccr_mcp`, `ccr_api` |
| 4 | R5 | An ingestion skill: extract, decompose, match, write a review file. A separate apply step | A `g_skill` record plus scripts in `ccr-d11/scripts/` |
| 5 | R6 | A `check` command that reports and proposes and changes nothing. Notes on running it by cron or CI | `ccr-d11/scripts/` or a Drush command |

Phase 1 fact IDs are `<record key>.<field>` at a revision, for example
`market.federal.definition@412`. Phase 2 keeps the same form, so Phase 1
citation maps stay valid.

### Schema migrations

None in Phase 1. Each of the following is a change to `model/*.yml`, rebuilt
and exported, with a database snapshot taken first. Reverting is a revert of
the model files and a rebuild. No migration deletes content: replaced values
stay in the record's revisions.

| # | Phase | Change | Needs approval from |
|---|---|---|---|
| M1 | 2 | New bundle `f_fact` (value, value type, subject reference), with the standard governance set | Lam (C2) |
| M2 | 2 | New Markdown field `field_narrative` on the chosen domain bundles, with a per-bundle heading template and cap in the model | Lam (C4) |
| M3 | 2 | New field for source location (document and page, slide or section) in the governance set | Lam |
| M4 | 2 | Fact aliases: a config file mapping short keys to canonical keys. Config only | |
| M5 | 2 | Data migration: replace facts restated in definitions with `{{fact:key}}` references, as new revisions, with a report of anything not mapped | You, before it runs |
| M6 | 3 | New entity `ccr_fact_change` for proposals and the audit log, write-once like the rendition log | |
| M7 | 3 | New OAuth scope `ccr:facts:write` and a role that holds it | Lam (C5) |
| M8 | 3, 4 | New tool names added to the allowed values of `g_skill.field_required_tools` | |

## 9. Open questions

1. **Inputs.** Where are the Autonomous Enterprise positioning deck and the
   positioning notes (video storyboard, Lam's notes)? Is the 27 Jul 2026 site
   snapshot acceptable as the website Input, or should the pages be read
   again?
2. **C1.** Build on the Drupal 11 CCR?
3. **C7.** Which writer for the one command: Claude Code headless, the
   Anthropic API, or both?
4. **Section 7.** Commit the 2 Dec rework first, as its own commit?
5. **For Lam, before Phase 2:** C2 (fact home), C4 (which types get a
   Markdown field), C5 (does apply make a change live) and C9 (approval on
   ingestion).
6. Docker has to be running, with `ccr-d11` started and the home page content
   loaded, before the demo command can run against the CCR.
