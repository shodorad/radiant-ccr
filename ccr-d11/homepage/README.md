# Home page content (local only)

The facts and the rules the radiant.digital home page is generated from,
approved locally for the **corporate website** channel and **public** use.

Reworked on 2 Dec 2026 after the 1 Dec review. Until then this folder held
the designer's preview copy as 15 approved messages, and the page repeated
them. Now it holds **facts**, each tied to a source, and **rules** for
writing the copy from them. The preview's wording is retired.

Nothing here has an owner's approval. It never goes into `seed/`, and it
never goes to stage or production. Every approval revision is logged as
"LOCAL DEMO: approved by scripts/approve-local.php".

## Load, check, remove

```bash
./scripts/load-homepage.sh                        # snapshots the DB, loads homepage/, approves it
node scripts/verify-evidence.mjs                  # every fact's quote is in its source
ddev drush php:script scripts/fact-coverage.php   # filled fact fields per record type, and the gaps
ddev snapshot restore <name>                      # back to a snapshot
```

`load-mock.sh` and `load-homepage.sh` both write the shared records (Radiant
Digital, the Vienna headquarters, markets, services, product lines). The one
that runs last wins, so run `load-homepage.sh` again after `load-mock.sh`.

The state before this rework is the snapshot `pre-review-plan-20261202`.

## Where each fact came from

| Records | Source | Evidence | State |
|---|---|---|---|
| 4 markets (`domain/d_market.json`) and 16 sub-markets (`domain/d_sub_market.json`). A sub-market is its own content type and names the market it belongs to | The market pages of radiant.digital | 113 quotes, checked | Approved |
| 32 use cases, two per sub-market (`domain/d_use_case.json`): the problem each sub-market faces. The assembly shows 12 | The "challenges" on the same market pages | 67 quotes, checked | Approved |
| 6 services: definition (`domain/d_service.json`) | The capabilities each service page names | 30 quotes, checked | Approved |
| Radiant Digital: description, mission, offices (`domain/d_organization.json`, `domain/d_location.json`) | Who we are, Americas and home pages; office addresses read from the live site on 2 Dec | 5 checked, 6 live | Approved |
| Tracklynk.ai: what Tracklynk does (`domain/d_product_line.json`) | radiant.digital/product/tracklynk | 3 quotes, checked | Approved |
| The primary audience (`domain/d_persona.json`) | What the Americas page says customers expect; pains from the market pages | 4 quotes, checked | Approved |
| Cockpit.ai, Tracklynk Lite | The spec | none | Approved |
| 13 leaders (`domain/d_person.json`) | The designer's preview: Lam asked on 25 Nov for the real people on it | none | Approved |
| AI Governance | The designer's preview is the only source. The definition restates what it does as a plain fact; it is not the preview's wording | none | Approved |
| RAIN | Nothing states what it is | none | Approved, as a placeholder: the page shows its name only |
| 3 metrics and 3 claims (`fragment/`) | Published case studies on radiant.digital, read 2 Dec, each with its link | 7 live | **Draft** |
| 4 credentials (`domain/d_credential.json`) | radiant.digital's federal contract vehicles page, read 2 Dec | 4 live | **Draft** |
| 7 clients (`domain/d_client.json`) | The designer's preview (logo labels) | none | **Draft** |

"Checked" means `scripts/verify-evidence.mjs` finds the quote, word for
word, in `sources/radiant.digital-2026-07-27/`: the text of 31 pages of
radiant.digital as retrieved on 27 Jul 2026 by the website migration
project, with no model in the path. "Live" means the quote was read from the
live site on 2 Dec 2026 and is not in that snapshot, so a script cannot check
it. The evidence sits in each record under `_evidence`. The seed loader
ignores keys that start with `_`, so it never enters the CCR.

A fact is restated in neutral words, never copied as a sentence, and never
with a figure: the market pages state many aims ("reduce downtime by 30%")
and none of them is a fact.

## The rules (`generation/`)

| Record | What it holds |
|---|---|
| `render_recipe.radiant-digital-home` 0.2.0 | 25 lines, one per page field: `field \| what to write \| which kinds of record may feed it`, then instructions for generated fields, copied fields, order and omissions |
| `render_recipe.radiant-digital-home-markets-first` 0.1.0 | A second recipe over the same assembly and facts: markets and their problems first, and a different headline rule. Ask for it with `recipe_key` |
| `skill.radiant-digital-home` 0.2.0, `skill.radiant-digital-home-markets-first` 0.1.0 | The steps Claude follows, served as prompts |
| `channel_spec.radiant-digital-page` | Structure rules and required elements. Character limits belong to the website CMS and are repeated here for the writer |
| Brand voice and 7 guardrails | Unchanged from 30 Nov |

Version 0.1.0 of the recipe said "message text is approved wording: use it
verbatim". Version 0.2.0 says the copy is written new on every run from the
fact records, and every line lists the records it was written from. The
publish server (`demo-bridge/`) checks that against the CCR.

## What was retired (`retired/`)

Seeded as **retired**, so no channel can retrieve them; kept for history.

- 15 messages: the preview's hero, headings, paragraphs and footer statement.
- 12 use cases: the preview's card titles, which had no problem statement.
- The assumed persona, whose goals were inferred from the preview's copy.
- 16 child Market records: the first form of the sub-markets on 2 Dec,
  replaced the same day by Sub-market records with the same facts.

The same wording is in `demo-bridge/preview-copy.json` for one purpose: the
publish server refuses a generated line that repeats it, and
`demo-bridge/check-no-preview.mjs` confirms none of it comes out of the CCR.

## What no source states

Run `scripts/fact-coverage.php` for the full list. The ones that matter for
the page:

| Gap | Effect on the page |
|---|---|
| **The 5× statistic.** The case study is public (`/scaling-telecom-service-capacity-5x-intelligent-automation`) and carries "5x" in its title only. Its body states a 50% increase in monthly ticket processing capacity and 10x faster processing speed, with no baseline, period or method | No statistic. The claim and metric stay in draft with the link attached |
| A method for any published figure | The other two claims stay in draft too |
| Logo or naming permission for any client | No client strip |
| What RAIN is; anything about AI Governance beyond the preview | RAIN shows a name only; AI Governance needs its owner's confirmation |
| Features, use cases and personas for Cockpit.ai and Tracklynk Lite | Their cards are written from one definition each |
| Per market: buying process, preferred proof, contract vehicles, buyer personas | Not on the page. The federal contract vehicles page names NASA SEWP VI (contract 80TECH26D1135), NIH CIO-SP3 SB, GSA MAS and OASIS with no dates, and a contract vehicle record needs its period |
| Radiant Digital's legal name, founding year, head count, UEI and CAGE code | Legal name is a placeholder |
| The holder and certifying body of the CMMI and ISO credentials | Credentials stay in draft |
| Federal agencies below department level, and agencies that are clients | Lam to decide the form (plan, Part 0) |

Values the model requires and no source states are marked where the record
allows it: `PLACEHOLDER` in the value, or "assumed" in the governance notes
(lifecycle stage and solution type of the offers; the persona's decision
role; public profile allowed on the 13 leaders; Gil Tadmor's organization).

## Names where radiant.digital and the CCR differ

The CCR's names come from the spec and are kept. Lam decides.

| radiant.digital | CCR |
|---|---|
| Analytics, Data Science and AI | Analytics, Data Science |
| Information Communication Technology | Information and Communication Technology |
| "The Federal Treasury agency", "The Federal Interior Agency" | Treasury, Interior |

Two sub-markets are both titled "Commerce" (federal and state and local) and
two are close ("Health and Human Services", "Health"). Their keys differ.

## The calls

```bash
cd ../demo-bridge
node check-no-preview.mjs            # nothing the CCR hands the model repeats the preview
node rehearse.mjs                    # the chain, with no model; writes nothing
node call.mjs ccr ccr_get_context_bundle '{"assembly_key":"home_page.radiant-digital","channel":"corporate-website","use":"public"}'
node call.mjs ccr ccr_get_context_bundle '{"assembly_key":"home_page.radiant-digital","channel":"corporate-website","use":"public","recipe_key":"render_recipe.radiant-digital-home-markets-first"}'
```

Expected in the bundle on 2 Dec: 64 records (1 assembly, 1 organization, 5
locations, 4 markets, 16 sub-markets, 1 persona, 6 services, 5 solutions, 12
use cases, 13 leaders), no messages, no approved claims. Under `excluded`: the featured
claim (draft), and six records one step further out that the page does not
use (`organization.tracklynk`, `market.consumer`, `market.international`,
`platform.radiant-ultra`, `feature.tracklynk-lite-placeholder`,
`integration.obd-ii`).

## To show a change reaching the page

1. In the CCR, edit a fact (for example the definition of Defense), or add a
   sub-market: Create, Sub-market, choose its market, and add it to the home
   page assembly's Sub-markets field.
2. Approve it. Run the skill again in Claude Desktop.
3. The page changes, and `node trace.mjs` shows the new revision behind the
   line.
