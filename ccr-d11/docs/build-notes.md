# CCR v1.0 build notes

Build of the *Radiant CCR: Drupal Configuration Spec v1.0* (23 Nov 2026), 24 Nov 2026.
For Lam Huynh and anyone joining the build: where the build follows the spec,
where it departs from it and why, and what is still open.

## Baseline

| Component | Built with |
|---|---|
| Drupal core | 11.4.13 (spec: 11.3 or later), `drupal/recommended-project`, minimal profile |
| PHP | 8.3 |
| Database | PostgreSQL 16 (spec: preferred; keeps pgvector open) |
| Admin theme | Gin; no front-end theme |
| Local environment | DDEV (`ccr-d11`) |

Contrib versions are pinned in `composer.lock`. All are stable releases except
Schema.org Blueprints (1.0.0-alpha39; no stable exists).

## Departures from the spec

Each item needs either Lam's sign-off or a spec update in the same pull request.

1. **Schema.org Blueprints is installed by Composer but not enabled.** It has no
   stable release, and the spec requires a security review first (sections 5 and 21).
   The schema.org type of every bundle and the property of every mapped field
   are recorded in the model (bundle description and field metadata). JSON-LD
   is produced from that mapping by `ccr_api` (`drush ccr:jsonld-export`).
   The bundles were not generated through Blueprints; enabling it later does
   not require remodelling. **Decided 25 Nov 2026 (Shobhit Singh, owner of the
   open decision "Schema.org Blueprints depth"): mapping only for v1.0.** The
   spec recommended generating the domain bundles with Blueprints "after a
   contrib security review". With no stable release the review cannot pass, and
   the mapping plus `ccr_api` already meets the knowledge graph readiness items
   in spec 22. Revisit when Blueprints ships a stable release with security
   coverage. *Spec update needed: section 21 row and section 22 ("enable the
   Schema.org Blueprints JSON-LD output from day one" becomes "JSON-LD from the
   recorded mapping").*
2. **The five workflow automations are code, not ECA models.** They live in
   `ccr_governance/src/Automation.php` and run on cron. Reason: they are
   versioned, reviewed and covered by kernel tests. ECA models authored outside
   the UI are brittle config. ECA is in `composer.json` but not enabled.
3. **Content Moderation's live state is named `approved`.** Core requires a
   state called `published`. A subclass of the core workflow type keeps the
   plugin ID and accepts `approved` instead (`CcrContentModeration`).
4. **Two transitions were added that do not change state.** `save_draft` (draft
   to draft) lets editors save work in progress. `update_review` (in review to
   in review) lets an SME verifier record verification. Content Moderation
   needs both for ordinary editing, and the spec table leaves them out.
5. **Approver-owned "required" fields are required at approval, not on every
   save.** Usage rights, allowed channels, sensitivity, AI use and review date
   are editable only by approvers (Field Permissions). A Drupal-required field
   that an editor cannot see would block every editor save. They are enforced
   when a record moves to approved, together with the verification fields on
   fragments. Drafts get restrictive defaults: usage `internal`, sensitivity
   `internal`.
6. **Stable keys are generated when left empty.** The key is built from the
   title as `<bundle without prefix>.<slug>`, unique per bundle, and locked
   after first approval for everyone except CCR admins.
7. **The JSON:API governance parameters are `ccr_channel` and `ccr_use`.**
   JSON:API rejects custom query parameters made of a-z only. MCP tools and
   `/ccr/api/*` use `channel` and `use`.
8. **Client naming differs by interface.** In MCP and the context bundle, an
   anonymized client is substituted: its title becomes the anonymized label,
   its logo and CRM ID are dropped, and it gets an opaque key, so no reference
   reveals the name. JSON:API cannot substitute values, so it withholds the
   name, logo and CRM ID through field access, and consumers use
   `anonymized_label`.
9. **How "required references" are read when dropping an assembly** (spec 14,
   step 5):
   - A single-value required reference fails when its target fails.
   - A multi-value required reference fails when fewer passing targets remain
     than its minimum: 1, or the bundle's `min_count`, for example 3 claims
     on `a_company_overview`.
   - Failing targets of optional references are left out and listed in
     `excluded`.
10. **`ccr_get_generation_rules` also takes `use`.** The governance filter
    refuses any request without both channel and use.
11. **Refusal logging is per record wherever a record is loaded:** entity
    access, MCP tools and context bundles. Rows removed by the SQL filter in a
    JSON:API collection are not logged one by one.
12. **Extra OAuth scope `ccr:generate`** (role `ccr_generator`) for Claude
    Desktop users, next to the spec's `ccr:read`, `ccr:rendition:write`,
    `ccr:restricted` and `ccr:read:public`.
13. **MCP prompts are added by `ccr_mcp`.** The contrib MCP module (1.2.3) does
    not implement `prompts/list` or `prompts/get`, and does not advertise
    prompts in `initialize`. `ccr_mcp` adds both methods and the capability.

14. **The recipe is the source of truth; `/config/sync` is generated.** Spec
    18 asks for both a `ccr_model` recipe and a `/config/sync` export. Both
    exist (`ccr-d11/config/sync`, written by `scripts/rebuild.sh`), but
    they are not two places to edit: the model is changed in `model/*.yml`,
    and the recipe and the sync export are rebuilt from it. Config Split
    per environment waits on hosting.

15. **A seventh assembly bundle, `a_home_page`, was added on 30 Nov 2026.**
    Spec 10.1 lists six. Lam asked on 25 Nov for the new radiant.digital
    home page to be generated from the CCR, and `a_company_overview` cannot
    carry that page:
    - it has no leadership fields, and the page shows 13 leaders in three
      groups;
    - it needs three approved claims, and the page has one statistic;
    - its offerings field takes product lines only, and the page lists
      product lines, a product and solutions together.

    `a_home_page` references the organization, messages, one featured claim,
    solutions (product lines, products and solutions in one ordered field),
    services, markets, three leader groups, client references, use cases and
    locations. The leader groups are three fields because `d_person` has no
    group field and the page orders each group separately. The alternative is
    to extend `a_company_overview` with the same fields and drop its
    three-claim minimum. **Lam to decide.** *Spec update needed: section 10.1
    (a seventh bundle), section 17 (a `radiant.digital home` target) and the
    section 20 count ("6 assembly bundles").*

## Not done yet (needs a decision or input)

| Item | Blocked on |
|---|---|
| Semantic index `ccr_semantic` and vector store | Open decision "Vector store" and AI provider keys (Key module). `ccr_search` uses `ccr_semantic` automatically as soon as an index with that ID exists. |
| Hosting, Config Split splits per environment, TLS/HSTS, backups | Open decision "Hosting" |
| Editor SSO (Microsoft Entra ID through OpenID Connect) and the Claude Desktop authorization-code flow against it | Hosting and an Entra app registration; the `claude-desktop` client already exists |
| Approver list per scope | Open decision "Approver list" |
| Real content: Autonomous Enterprise messaging, proof statistics, case studies, product and feature facts, personas | Marketing, product owners and SMEs (spec 16 sources) |
| AI editor assists (optional in v1.0) | Off by default, not built |
| Radiant PowerPoint template on the deck channel spec | Upload as media and attach before approval |

## Seed content

`seed/` contains only facts the spec states. Specifically:

- the 12 vocabularies and their terms
- Radiant Digital and its three subsidiaries
- the Vienna, VA headquarters
- the six markets
- Radiant Ultra and the Precision Context Engine
- Tracklynk.ai, Cockpit.ai and Tracklynk Lite
- the six enablers, by name only
- Enterprise ICX and Knowledge Hub
- OBD-II
- the Autonomous Enterprise theme (draft, effective 2027-01-01)

The pre-2027 positioning statement, framework statement and six pillars are
imported **retired**, for history only (spec 16).

Records the acceptance criteria need but nobody has supplied are marked
`PLACEHOLDER`, with AI use `prohibited`: the Cockpit.ai product, one feature
each, and the Tracklynk brand voice. Factual definitions the spec does not give
(for example the six enablers) are left empty for Marketing rather than
reworded from the website's positioning copy.

I drafted the generation records listed in spec 11 (brand voices, channel
specs, guardrails, render recipes and skills) from the rules the spec states.
They are in draft for the brand and channel owners to complete and approve.

## Acceptance status (spec 20)

| Criterion | Status | Evidence |
|---|---|---|
| Fresh instance builds from Composer plus `ccr_model` with no manual configuration | Met locally | `scripts/rebuild.sh`; the recipe-built config was diffed against the builder output with no differences |
| Only section 5 modules; no Paragraphs, Layout Builder, Canvas, front-end theme | Met | `ModelIntegrityTest::testNoPageLayerModulesAreInstalled` |
| No anonymous HTML routes respond | Met | `GovernedRequestSubscriber`; anonymous requests get 401 except login and OAuth |
| 18 / 11 / 6 / 5 bundles with spec fields, cardinality, targets | Met | `ModelIntegrityTest` |
| Every bundle carries the full governance field set | Met | `ModelIntegrityTest` |
| Upward references impossible through UI and API | Met | target bundles on every reference; `testNoReferencePointsUpward`; JSON:API read-only |
| Deleting a referenced record is blocked | Met | Entity Reference Integrity Enforce enabled for node, term and media (it ships with none enabled); `testReferencedRecordCannotBeDeleted` |
| Stable keys unique per bundle, locked after approval | Met | `WorkflowAndKeysTest` |
| 12 vocabularies with seed terms and SKOS fields | Met | `ModelIntegrityTest`, `seed/taxonomy` |
| Approval of an f_ record fails without verification fields | Met | `testFragmentApprovalNeedsVerificationFields` |
| Past review date moves to needs refresh within 24 hours and leaves retrieval | Met (cron) | `testPastReviewDateMovesToNeedsRefresh`; schedule cron at least daily |
| Role permissions match section 13, including field level | Met | built from `model/workflow.yml` |
| 18 / 11 / 6 / 5 bundles: now 18 / 11 / 7 / 5 | Departure 15 | `a_home_page` added 30 Nov; `ModelIntegrityTest` asserts 7 |
| Rendering service authenticates with client credentials and calls every tool | Met locally | HTTP smoke test of all 8 tools on 24 Nov |
| Context bundle for a_company_overview in under 3 seconds | Met locally (188 ms) | `testContextBundleResolvesGovernedRecordsQuickly` |
| 10+ automated governance tests | Met (16) | `GovernanceFilterTest` |
| JSON:API rejects every write method | Met | read-only mode; POST returns 405 |
| `ccr_log_rendition` stores exact revision IDs | Met | `testRenditionStoresExactRevisionsAndIsWriteOnce` |
| `ccr_search` returns approved, channel-allowed records only, across 3 channels | Keyword search: met | re-checked by the governance filter; semantic search waits on the vector store decision |
| Retiring removes from both indexes within 5 minutes | Keyword index: met (indexed on save) | semantic index not configured |
| Seed migrations run twice with no duplicates | Met | 60 nodes and 81 terms before and after a re-run |
| Tracklynk.ai and Cockpit.ai product lines with products and features in draft | Met, with placeholders | see Seed content |
| Every target shows its readiness | Met | `/admin/reports/ccr-readiness` |
| End-to-end render of the company overview deck, with a logged rendition | Not yet: needs approved messaging, claims and personas on stage | the path is proven locally with temporary records (context bundle, then rendition 1) |
