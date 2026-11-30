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

Checks: `cd ccr-d11 && ddev exec ./vendor/bin/phpunit -c phpunit.ccr.xml` (40). Fresh build: `./scripts/rebuild.sh`.

## Home page chain (built 30 Nov 2026 for the 1 Dec demo)

CCR to website, home page only: `ccr-d11` (content and page spec) → `demo-bridge/` (two local MCP servers for Claude Desktop) → `site-cms/` (a second, plain headless Drupal 11, DDEV project `radiant-site`) → `site-web/` (Next.js, http://localhost:3010). Start with `demo-bridge/README.md`.

- **The front end reads the website CMS only, never the CCR.** The CCR is the generation layer and the raw data.
- **Home page content is local and unapproved by any owner.** It lives in `ccr-d11/homepage/` (from the design preview), loaded and approved by `./scripts/load-homepage.sh`. It never goes into `seed/`. Read `ccr-d11/homepage/README.md` before changing it.
- **Every published item carries its CCR key and revision.** `demo-bridge/site-cms.mjs` refuses anything without them, and anything that starts with `PLACEHOLDER`, `[MOCK]` or `[ASSUMED]`.
- **Site chrome is not CCR content.** Navigation, button labels and images live in `site-web/lib/chrome.ts`.
- `site-web/app/globals.css` is the designer's stylesheet, unchanged. Additions go in `app/site.css`.

Checks: `cd demo-bridge && npm test` (8), then `node rehearse.mjs --dry-run` with both DDEV projects running.
