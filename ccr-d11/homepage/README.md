# Home page content (local only)

Content for the new radiant.digital home page, taken from the design preview
at https://radiant-site-two.vercel.app/ (read 30 Nov 2026) and approved
locally for the **corporate website** channel and **public** use. Lam asked
on 25 Nov 2026 to see the preview's content seeded into the CCR and the page
generated back out of it.

Nothing here has an owner's approval. It never goes into `seed/`, and it
never goes to stage or production. Every approval revision is logged as
"LOCAL DEMO: approved by scripts/approve-local.php for the 1 Dec 2026 demo".

## Load and remove

```bash
./scripts/load-mock.sh        # optional, first: the mock deck data
./scripts/load-homepage.sh    # snapshots the DB, loads homepage/, approves it
ddev snapshot restore <name>  # back to a snapshot
```

Both loaders write the shared records (Radiant Digital, the Vienna
headquarters, markets, services, product lines). The one that runs last
wins, so run `load-homepage.sh` again after `load-mock.sh`.

## Where each value came from

| Records | Source in the preview | Approved |
|---|---|---|
| 15 messages (`fragment/f_message.json`) | Hero, section headings and paragraphs, footer statement, word for word | Yes |
| 13 leaders (`domain/d_person.json`) | Leadership section: name and job title, in three groups | Yes |
| 6 services: definition only | The one-line descriptor under each enabler in "Everything we do" | Yes |
| 4 markets: definition only | The segments listed for each market | Yes |
| Radiant Digital: description, website | The "about" answer in the preview's ask panel; footer | Yes |
| Vienna headquarters: street address | Footer | Yes |
| AI Governance, RAIN (`domain/d_solution.json`) | Solutions section | Yes |
| The 5× statistic (`f_metric`, `f_claim`) | Proof section | **No, draft** |
| 12 use cases (`domain/d_use_case.json`) | Use-case library cards | **No, draft** |
| 7 clients (`domain/d_client.json`) | "Trusted by" logo strip (names are in the logos' labels) | **No, draft** |

The page spec is in `generation/`: a channel spec, a render recipe, a skill
(`radiant-digital-home`) and one guardrail that applies to the corporate
website only. The Radiant brand voice and the six seed guardrails are
approved by this folder too, because the recipe needs them.

## What is not from the preview

These values are required by the model and no source states them. Each is
marked where the record allows it.

| Value | Set to | Marked |
|---|---|---|
| Radiant Digital's legal name | `PLACEHOLDER (legal name not stated in the design preview)` | In the value |
| Radiant Digital's logo | A generated grey placeholder | In the image |
| RAIN's definition | `PLACEHOLDER. One-line description to come.` (the preview says the same) | In the value |
| The primary audience (`persona.assumed-enterprise-and-agency-leader`) | Inferred from the preview copy | `(assumed)` in the title, `[ASSUMED]` in the text |
| Lifecycle stage of the product lines, Tracklynk Lite, AI Governance and RAIN | `pilot` | Governance notes only |
| Solution type of AI Governance and RAIN | `platform solution` | Governance notes only |
| Public profile allowed, on all 13 leaders | Yes | Governance notes only; Lam to confirm |
| Gil Tadmor's organization | Radiant Digital | Governance notes only; may belong under Tracklynk |
| Verification of the 15 messages | admin, confidence `self-reported` | Governance fields |
| The assembly's intent statement | Drafted for the demo | Governance notes only |

The render recipe tells the rendering service never to publish a value that
starts with `PLACEHOLDER`, `[MOCK]` or `[ASSUMED]`.

## Where the CCR's wording was kept

Where the CCR already states something from the spec, it is kept, and the
generated page shows the CCR's wording. Lam decides which is right.

| Preview | CCR (kept) |
|---|---|
| TrackLynk.AI: "Every asset, vehicle and badge on one live map, with an alert the moment something leaves its zone." | Tracklynk.ai: "AI product line from Tracklynk." |
| Cockpit.AI (Insights): "Ask your enterprise data a question and get a sourced answer, a live chart and the next step." | Cockpit.ai: "Conversational experience on the Radiant Ultra platform that brings insights and action to users by connecting data sources through semantic integration." |
| TrackLynk Lite: "Vehicle status, trip history and alerts for your fleet, from a plug-in device." | Tracklynk Lite: "A consumer OBD vehicle tracking bundle." |
| Digital Strategy & Experience; Product Development & Integration; Analytics, Data Science & AI; Organizational Transformation | Digital Strategy and Experience; Product Development and Integration; Analytics, Data Science; Organizational Transformation |

The preview names the enablers twice and differently. "Everything we do"
lists six, matching the CCR. The strip under the solutions lists four, under
other names: Digital Experience & Strategy, Application Development &
Integration, Data Management, Organization Transformation.

## What stays in draft, and why

- **The 5× statistic.** The preview cites a "published case study" with no
  link. A metric needs a source link and a method before approval.
- **The 12 use cases.** A use case needs a problem statement. The preview
  gives a title and an impact measure with no result.
- **The 7 clients.** No record of logo or naming permission was supplied.
  Client naming is set to prohibited, and there are no client references.

The home page assembly references the statistic and the use cases, so the
context bundle lists them under `excluded` with the reason, and the page
leaves those sections out. Approving one of them in the editor and
publishing again puts it on the page.

## Effect on the mock deck data

The shared records now carry the preview's wording in place of `[MOCK]`
text: the definitions of three services and three markets, and Radiant
Digital's description. Its `[MOCK]` mission is cleared. They stay approved
for the sales deck, so `company_overview.mock-radiant-digital` still
returns.

## The calls

Set up `$B`, `$TOKEN` and `mcp()` as in `docs/demo.md` step 0, then:

```bash
# Everything the home page needs, in one call
mcp ccr_get_context_bundle '{"assembly_key":"home_page.radiant-digital","channel":"corporate-website","use":"public"}'

# Guardrails differ by channel: the web-only rule appears in the first call only
mcp ccr_get_generation_rules '{"scope_key":"organization.radiant-digital","channel":"corporate-website","use":"public"}'
mcp ccr_get_generation_rules '{"scope_key":"organization.radiant-digital","channel":"sales-deck","use":"sales"}'
```

Expected under `excluded` in the bundle: the statistic, the 12 use cases,
and six records one step further out that the page does not use
(`organization.tracklynk`, `market.consumer`, `market.international`,
`platform.radiant-ultra`, `feature.tracklynk-lite-placeholder`,
`integration.obd-ii`).
