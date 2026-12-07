# Radiant CCR MCP

POC: the CCR (Drupal 10) served through an MCP server. Phase 1 returns content (demo Fri 4 Dec 2026). Phase 2 returns an on-brand .pptx (demo Wed 30 Dec 2026). The plan is the "CCR for radiant.digital" artifact (revised 12 Nov 2026).

`ccr/`, `renderer/` and `fixtures/` came from `/Users/shobhit/Downloads/Assets/Rad-Content-Model`. Read its `CLAUDE.md` §4, §8 and §9 before changing either. The rules that carry over:

- **The repository owns its export.** Channels, the MCP included, read `/ccr/record(s)` and never Drupal field names or JSON:API. A new field gets mapped once, in `RecordNormaliser.php`.
- **A model may write words; it may not touch a slide.** The deck is template-fill. Any AI writing goes through `renderer/lib/writer.js` and is measured before anyone sees it.
- **Limits are the template's, not the repository's.** Blueprint cards in `renderer/template/*.card.json` are the PowerPoint contract.

New in this repo:

- **NOT FOR PUBLICATION never leaves through the MCP.** The CCR's `view=public` removes it, and the MCP refuses a record that still has it. Don't weaken either check.
- **Placeholder content is marked.** `fixtures/placeholder-case-studies/*` are fictional, and the MCP flags them. Replace them before testers see them (decision 3).
- **Auth is per-tester shared keys** (`MCP_KEYS`), by Bearer header or `/mcp/<key>`. Never log request URLs.

Checks: `cd mcp && npm test` (17), `cd renderer && npm test` (50).

## ccr-d11: the v1.0 CCR (Drupal 11)

`ccr-d11/` is the new headless Drupal 11 CCR built to `Radiant-CCR-Drupal-Configuration-Spec-v1.0.docx`. It is separate from the POC above; don't mix them. Start with `ccr-d11/README.md` and `ccr-d11/docs/build-notes.md` (departures from the spec, open items, acceptance status).

- **The model is data.** Edit `ccr-d11/model/*.yml`, then run `scripts/build-model.php`, `scripts/export-recipe.php` and `drush config:export`. Never hand-edit `recipes/ccr_model/config` or `config/sync`.
- **Every governed read needs a channel and a use.** The filter is `ccr_governance` (query and entity access). Don't add a read path that skips `GovernanceContext::open()`.
- **Seed only what a source states.** Unsupplied records are `PLACEHOLDER` with AI use prohibited; nothing seeds as approved.

Checks: `cd ccr-d11 && ddev exec ./vendor/bin/phpunit -c phpunit.ccr.xml` (42, about 9 minutes). Fresh build: `./scripts/rebuild.sh`.

## Home page chain (built 30 Nov 2026, reworked 2 Dec 2026)

CCR to website, home page only: `ccr-d11` (facts and generation rules) → `demo-bridge/` (two local MCP servers for Claude Desktop) → `site-cms/` (a second, plain headless Drupal 11, DDEV project `radiant-site`) → `site-web/` (Next.js, http://localhost:3010). Start with `demo-bridge/README.md`, then `ccr-d11/homepage/README.md`.

Lam's test (1 Dec 2026): the page copy is generated from CCR facts and written rules, to the shape of the CMS template, without the mockups. Every rule below protects that.

- **Sub-markets are their own type** (`d_sub_market`, added 2 Dec 2026 at the user's request; a departure from the spec, which uses a parent market). In the published page they are a market's `segments`.
- **The CCR holds facts, not page copy.** `ccr-d11/homepage/` records are restated from a source and carry the quote in `_evidence`; `node scripts/verify-evidence.mjs` must pass. Never put the design preview's wording, or its address, in a record a channel can retrieve. `demo-bridge/check-no-preview.mjs` must pass.
- **Nothing is invented to fill a field.** An empty field is a gap, reported by `scripts/fact-coverage.php`. Figures stay in draft until an owner supplies the method.
- **The render recipe is the generation rule set**: one `field | what to write | source bundles` line per page field. Character limits belong to the website CMS (`demo-bridge/site-cms.mjs`), not the CCR.
- **Every generated text lists every CCR record it was written from**, and the publish server checks the page against the CCR before it writes (`demo-bridge/checks.mjs`). Don't weaken a check to get a page through, and don't report a guardrail as passed that was not tested.
- **`rehearse.mjs` is a chain check with no model.** It writes nothing and cannot publish (since 7 Dec a page needs a traced, judged sentence for every line). Never present its output as generated content: that is what went wrong on 1 Dec.
- **The front end reads the website CMS only, never the CCR.** The publish server reads the CCR only to check.
- **Home page content is local and unapproved by any owner.** It never goes into `seed/`.
- **Site chrome is not CCR content.** Navigation, button labels and images live in `site-web/lib/chrome.ts`.
- `site-web/app/globals.css` is the designer's stylesheet, unchanged. Additions go in `app/site.css`.

Checks: `cd demo-bridge && npm test` (52), `node rehearse.mjs` and `node check-no-preview.mjs` with both DDEV projects running; `cd ccr-d11 && node scripts/verify-evidence.mjs`.

## One-action generation and fact changes (7 Dec 2026)

`npm run generate-page -- home` (in `demo-bridge/`) turns `specs/home.md` plus CCR facts into a checked page on the preview site. Start with `docs/home-page-demo.md`.

- **Facts change only through the MCP.** `ccr_propose_fact_update` / `ccr_apply_fact_update` (`ccr_api/src/FactWriter.php`), driven by `demo-bridge/facts.mjs`. Never edit the database or re-seed to change a fact. Every change carries a source and a reason and is a `[fact-change]` revision.
- **`load-homepage.sh` overwrites MCP changes.** After a reload, re-apply `demo-bridge/fact-changes/2026-12-07-*.json` in order with `node facts.mjs apply`.
- **One fact, one place.** `ccr-d11/scripts/check-duplicates.php` must pass for the home page scope. Apply refuses a value another record holds and a text that lists or counts linked records.
- **Every sentence traces to a CCR record and field.** Don't loosen `trace-check.mjs`, the fact judge or the spec's "Draws on" column to get a run through; fix the facts or the spec, and say so.
- **One publish gate.** `demo-bridge/publish-checks.mjs` checks every page from any client (Claude Desktop or `generate-page`): CCR checks, sentence trace, spec rules, fact judge. A page without a trace is refused, and so is any page when the judge cannot run. Don't add a bypass.
- **Preview only.** `site_publish_home_page`, `generate-page` and `reset-site.mjs` refuse a site that is not local (`preview.mjs`). Never point them at the live site.
- **The headline and summary line copy approved messages** (`message.autonomous-enterprise-headline`, `-supporting`); recipe 0.3.0 and the publish check enforce it.
