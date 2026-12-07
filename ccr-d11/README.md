# Radiant CCR (Drupal 11)

The Radiant Composable Content Repository, built to the *Radiant CCR: Drupal
Configuration Spec v1.0* (23 Nov 2026). A headless Drupal 11 instance that
holds governed, page-independent content and serves it to Claude Desktop
through an MCP server and to channels through read-only JSON:API.

This is a new instance. The Drupal 10 POC in `../ccr` (Phase 1 demo, 4 Dec)
is untouched.

## Build

Needs Docker and DDEV.

```bash
cd ccr-d11
./scripts/rebuild.sh        # destroys the local DB: install, recipe, OAuth, seed, readiness
```

That is the whole build: Composer, then the `ccr_model` recipe, with no manual
configuration (spec 20, "Platform"). Admin UI: https://ccr-d11.ddev.site/user/login
(admin / admin locally).

## Layout

| Path | What |
|---|---|
| `model/*.yml` | The content model as data, transcribed from spec sections 6 to 13. **Change the model here.** |
| `scripts/build-model.php` | Builds bundles, fields, displays, workflow, roles, JSON:API, search and OAuth scopes from `model/` |
| `scripts/export-recipe.php` | Writes the built model into `recipes/ccr_model/config` (1,583 items, no UUIDs) |
| `recipes/ccr_model/` | The Drupal recipe a fresh instance is built from |
| `config/sync/` | Full site configuration exported by `rebuild.sh` (spec 18). Generated; never edit by hand |
| `seed/<layer>/<bundle>.json` | Seed records keyed by stable key, loaded with `drush ccr:seed` (Migrate API) |
| `mock/` | Invented, approved demo content for Radiant Digital and Tracklynk. Local only; `./scripts/load-mock.sh`. See `mock/README.md` |
| `homepage/` | The facts and generation rules the new radiant.digital home page is written from, each fact tied to its source (reworked 2 Dec 2026; the design preview's wording is retired). Local only; `./scripts/load-homepage.sh`, `scripts/verify-evidence.mjs`, `scripts/fact-coverage.php`. See `homepage/README.md` and `docs/home-page-facts.md` |
| `web/modules/custom/ccr_governance` | Section 7 retrievability rule, governance filter (query and entity access), stable keys, approval gate, review automation, refusal log |
| `web/modules/custom/ccr_api` | Record normaliser, context bundle, claims, search, generation rules, rendition log entity, readiness, JSON-LD, seed loader, Drush commands |
| `web/modules/custom/ccr_mcp` | The `ccr_*` MCP tools, skill prompts and resources |
| `docs/build-notes.md` | Decisions, deviations from the spec, open items, acceptance status |

## Changing the model

```bash
# edit model/*.yml, then:
ddev drush php:script scripts/build-model.php
ddev drush php:script scripts/export-recipe.php
ddev drush config:export -y
ddev exec ./vendor/bin/phpunit -c phpunit.ccr.xml
```

Update the spec in the same pull request (spec 18).

## Interfaces

| Interface | Path | Auth | Notes |
|---|---|---|---|
| MCP | `POST /mcp/post` | OAuth (Bearer) | Tools `ccr_get_context_bundle`, `ccr_get_record`, `ccr_search`, `ccr_list_claims`, `ccr_get_generation_rules`, `ccr_log_rendition`, `ccr_list_skills`, `ccr_get_skill`; one prompt per approved skill; resources `ccr://skill/<name>`, `ccr://record/<bundle>/<key>?channel=&use=` |
| JSON:API | `GET /jsonapi/ccr/<layer>/<name>?ccr_channel=&ccr_use=` | OAuth | Read-only; include depth 2; everything outside the CCR disabled |
| Context bundle | `GET /ccr/api/context-bundle?assembly=&channel=&use=[&persona=]` | OAuth or session | Same builder the MCP tool uses |
| Record | `GET /ccr/api/record/<key>?channel=&use=` | OAuth or session | |
| Readiness | `/admin/reports/ccr-readiness`, `GET /ccr/api/readiness`, `drush ccr:readiness` | | Records approved versus required per target (spec 17) |
| Predicates | `GET /ccr/api/predicates`, `drush ccr:predicates` | | Predicate registry (spec 22) |

Every governed request needs a **channel** (a `t_channel` key or slug, for
example `sales-deck`) and a **use** (`public`, `proposals`, `sales`,
`partner`, `internal`); requests without both are refused.

OAuth clients (`drush ccr:oauth-clients`): `rendering-service`,
`rendering-service-restricted`, `channel-reader` (client credentials) and
`claude-desktop` (authorization code + PKCE). Secrets come from
`CCR_OAUTH_SECRET_<CLIENT>` environment variables.

## Tests

```bash
ddev exec ./vendor/bin/phpunit -c phpunit.ccr.xml    # 40 tests, about 7 minutes
```

Kernel tests load the real exported model from `recipes/ccr_model`, so a model
change that breaks governance fails the suite.

## Drush

| Command | Does |
|---|---|
| `ccr:seed` | Loads `seed/` in the spec 16 load order, twice (second pass resolves forward references); updates by key, never duplicates |
| `ccr:readiness` | Generation target readiness |
| `ccr:oauth-clients` | Creates or updates OAuth clients and service users |
| `ccr:jsonld-export` | Nightly JSON-LD export of approved records |
| `ccr:predicates` | Prints the predicate registry |
| `cron` | Runs the review automations (needs refresh, 30-day notices, auto-retire) |
