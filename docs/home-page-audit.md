# Home page demo: Step 1 audit (before)

Written Mon 7 Dec 2026, for the task "Take the CCR → web page POC to a working
end-to-end demo". Nothing was changed to produce it.

How this was checked: from the files. Docker was not running, so neither
Drupal site was up and no MCP tool was called live. Record states are the ones
the home page loader sets (`ccr-d11/homepage/`), and counts come from
`ccr-d11/docs/home-page-facts.md` (2 Dec).

## 1. Tool names: what exists

| Brief says | What is there |
|---|---|
| `radiant-ccr.list_content`, `get_content` | Real, but they belong to the **Drupal 10 POC** (`mcp/src/server.ts`). That CCR has 2 content types (`company_overview`, `case_study`) and no home page facts. |
| (not named) | The home page facts are in the **Drupal 11 CCR** (`ccr-d11`), reached through `demo-bridge/ccr.mjs`. Its tools: `ccr_get_context_bundle`, `ccr_get_record`, `ccr_search`, `ccr_list_claims`, `ccr_get_generation_rules`, `ccr_list_skills`, `ccr_get_skill`, `ccr_log_rendition`. All read-only except the rendition log. |
| `radiant-site.site_get_home_page_model`, `site_get_home_page`, `site_check_home_page`, `site_publish_home_page` | All four exist as named (`demo-bridge/site.mjs`). |

The site MCP publishes to `http://radiant-site.ddev.site` (a local Drupal),
shown at `http://localhost:3010`. No live site is connected anywhere in the
chain, so every publish is already preview-only.

**There is no tool that writes a fact.** Step 2 asks for all fact entry to go
through the MCP. That needs new write tools on the CCR side.

## 2. Content types in the Drupal 11 CCR

42 bundles in four layers plus 12 vocabularies. Full list and fields:
`docs/current-state.md` section 2. The ones the home page draws on:

| Type | Records | Fact fields filled | State |
|---|---|---|---|
| `a_home_page` (the page assembly) | 1 | 14 of 17 | approved locally |
| `d_organization` | 1 | 7 of 15 | approved locally |
| `d_location` | 5 | 27 of 30 | approved locally |
| `d_market` | 4 | 8 of 32 | approved locally |
| `d_sub_market` | 16 | 33 of 112 | approved locally |
| `d_use_case` | 32 | 101 of 224 | approved locally |
| `d_service` | 6 | 12 of 48 | approved locally |
| `d_solution` | 2 | 5 of 18 | approved locally (`solution.rain` is a PLACEHOLDER) |
| `d_product_line` | 2 | 11 of 20 | approved locally |
| `d_product` | 1 | 7 of 16 | approved locally |
| `d_person` | 13 | 65 of 221 | approved locally |
| `d_persona` | 1 | 6 of 7 | approved locally |
| `d_client` | 7 | 28 of 56 | draft (no naming or logo permission) |
| `d_credential` | 4 | 10 of 28 | draft (holder and dates unknown) |
| `f_claim` | 3 | 15 of 27 | draft (no method) |
| `f_metric` | 3 | 13 of 27 | draft (no method) |
| `f_message` | 1 in `seed/` | | draft, internal only: `message.autonomous-enterprise`, the theme name and nothing else |
| `g_brand_voice`, `g_channel_spec`, `g_guardrail` (7), `g_render_recipe` (2), `g_skill` (2) | | | approved locally |

"Approved locally" means a script approved it on this machine. No owner or SME
has verified any of it. Every fact was restated from radiant.digital as
retrieved on 27 Jul 2026, which carries the **old** positioning ("Applied AI is
the mission", "digital transformation").

No content type has a Markdown narrative field, and there is no shared fact
type. A fact lives as a field on its typed record and is reached by
referencing that record.

## 3. The home page model (`site_get_home_page_model`)

The page has 16 slots. The render recipe (`render_recipe.radiant-digital-home`
0.2.0) gives one rule per slot: what to write and which record types may feed
it.

## 4. Gap table (before)

| # | Slot | Fact it needs | In the CCR? | Notes |
|---|---|---|---|---|
| 1 | `headline` | The approved positioning: "The autonomous enterprise is where we take our customers." | **Missing** | Only the theme name exists, in draft, internal only. The recipe today writes the headline from the old organization definition. |
| 2 | `eyebrow` | What kind of company Radiant is, in the new framing | **Partial** | `organization.radiant-digital` definition says "Digital transformation and applied AI services company": the framing the brief retires. |
| 3 | `summary_line` | "Our solutions and services are how we get them there faster." | **Missing** | The recipe makes this a count line ("4 markets, 6 services, 5 solutions"). |
| 4 | `meta_title` | Organization name | Yes | |
| 5 | `meta_description` | What Radiant does, for which markets | **Partial** | Markets yes; "what Radiant does" is the old framing. |
| 6 | `stat` | One approved outcome metric, with method and source link | **Missing** | 3 claims and 3 metrics, all draft. The 5x figure has no method; the case study body says 50%. |
| 7 | `clients` | Client names with naming and logo permission | **Missing** | 7 names in draft, no permission on record. |
| 8 | `solutions` (heading, text, 5 items) | Each solution's definition, and how it moves a customer toward autonomy | **Partial** | 4 of 5 defined. `solution.rain` is a PLACEHOLDER. `product.tracklynk-lite` is "a consumer OBD vehicle tracking bundle", a poor fit for an enterprise page. No record links any solution to the autonomous enterprise. |
| 9 | `enablers` (line, 6 services) | Service definitions | Yes | Definitions are capability lists, which the brief wants to de-emphasise. |
| 10 | `markets` (4 markets, 16 sub-markets) | Names and membership | Yes | Each market definition also restates its sub-markets, a duplicate of the sub-market records. |
| 11 | `use_cases` (cards) | Problem statements by market | Yes | 32 records; the assembly picks 12. |
| 12 | `leadership` (13 people in 3 groups) | Names and job titles | Yes | Gil Tadmor's organization is still unconfirmed. |
| 13 | `careers` | What the work is | Yes (indirect) | No careers fact; written from organization and services. |
| 14 | `closing` | Reader and offer | Yes | From the persona and organization. |
| 15 | `address` | HQ street address | Yes | `location.vienna-va-headquarters`. |
| 16 | `omitted` / section order | | Yes | Recipe-driven. |

**Summary: 9 yes, 4 partial, 3 missing.** Of the missing three, two (headline,
summary line) are the positioning itself, and the third is the one outcome
metric.

## 5. Duplicates and conflicts found while auditing

Rule "one fact, one place". Found without running a checker:

- Each `d_market` definition lists its sub-markets by name, and each sub-market
  is its own record (4 duplicates).
- `organization.radiant-digital` definition names the HQ city and the office
  countries, which are also `d_location` records.
- `organization.radiant-digital` definition says "six service areas", a count
  that the 6 `d_service` records already state.

Conflicts between sources (the brief says stop and list):

- **Positioning.** The site snapshot says "digital transformation and applied
  AI services company" and "Applied AI is the mission". The brief says the new
  positioning is the autonomous enterprise. These are not two readings of one
  fact; the new one replaces the old. I need you to confirm the old wording
  is retired, not to be kept beside the new.
- **The 5x statistic.** Case study title says 5x; its body says 50% more
  monthly ticket capacity and 10x faster processing. Unresolved since 2 Dec.
- **Founding year 2000.** The brief uses it as an example. No source on this
  machine states it, and `field_founded_year` is empty. The home page has no
  slot for it, so it does not block this page.

## 6. Where the source material stands

| Input in the brief | Found |
|---|---|
| Repo | `Radiant-CCR-MCP/` (this repo), branch `feature/ccr-fact-model` |
| Autonomous Enterprise deck | **Not on this machine.** Lam reads its title slide aloud in the Daily Marketing-Design Work Review transcript (`Assets/throaways/Transcript /Daily Marketing-Design Work Review.md`, line 35): "This is Radiant's Go-to-Market Positioning Recom. The autonomous enterprise is where we take our customers. Our solutions and services are how we get them there faster." That transcript is a usable source for the two positioning sentences, and nothing else from the deck. |
| Current website | Snapshot of 31 pages from 27 Jul 2026 in `ccr-d11/homepage/sources/`. Not re-read. |
| Positioning doc | **Not on this machine.** |

## 7. What blocks a full page today

The chain already runs end to end (2 Dec, five Claude Code runs): a model reads
the context bundle, writes the page with citations, and `site_publish_home_page`
checks it against the CCR and publishes it locally. What it cannot do is meet
this brief:

1. **The positioning is not in the CCR.** Headline and summary line cannot be
   written from facts. Fix: two records, sourced to the transcript (or the
   deck once I have it), plus a recipe change so those slots draw on them.
2. **No approved outcome metric.** The stat slot stays empty, and "outcomes
   and metrics over service lists" has nothing to show. Needs an owner to
   supply a figure with a method. I cannot fill this.
3. **No client permission.** The clients slot stays empty. Same: needs an
   owner.
4. **No MCP write path for facts.** Step 2 cannot be done "through the agent"
   until the CCR MCP has propose and apply tools.
5. **No single command.** Generation happens inside a chat client. A script
   that calls a model is needed (Claude Code headless or the Anthropic API).
6. **No clean-state reset.** The site MCP has no unpublish tool, so "run from
   a clean state" needs a reset script for the local site.
7. **The content-model rules (Markdown field, shared fact records,
   referencing) are not in the model.** Adding them changes content types the
   other assemblies depend on. The brief says ask first.
8. **Docker is not running.** Nothing can be called live until it is.

Items 2 and 3 mean "every section in the home page model is filled" will fail
on `stat` and `clients` unless an owner supplies a metric and a client
permission, or you agree those two slots are reported as gaps.
