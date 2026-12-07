# Demo bridge: Claude Desktop to the CCR and the website CMS

Two local MCP servers, and the scripts that prove what they did. Local only.

```
CCR (ccr-d11)  ──ccr.mjs──▶  Claude Desktop  ──site.mjs──▶  Website CMS (site-cms)
 facts + rules                writes the copy       │            │ JSON:API
      ▲                                             │            ▼
      └────────── site.mjs reads the CCR to check ──┘   Front end (site-web)
```

The two Drupals are separate sites with separate databases. Claude reads the
CCR through one connector and writes to the website CMS through the other.
The write is **JSON:API**, made by `site.mjs` signed in as the CMS's
`publisher` user, when Claude calls the `site_publish_home_page` tool. There
is no browser automation and no shared database.

| File | What it does |
|---|---|
| `ccr.mjs` | Passes `tools`, `prompts` and `resources` calls through to the ccr-d11 MCP (`POST /mcp/post`). Signs in as the `rendering-service` client, and as the `fact-editor` client for the two fact tools only. Adds no tools and reads no content itself |
| `site.mjs` | Five tools for the website CMS: `site_get_page_spec`, `site_get_home_page_model`, `site_check_home_page`, `site_publish_home_page`, `site_get_home_page` |
| `publish-checks.mjs`, `trace-report.mjs` | The one gate every page passes (Claude Desktop or `generate-page`), and the traceability map it writes on publish |
| `site-cms.mjs` | The page shape, the character limits, the structural checks and the JSON:API calls |
| `checks.mjs` | The checks that need the CCR: are the cited records real, are the figures approved, was the recipe followed |
| `ccr-client.mjs`, `local.mjs` | Sign-in to the CCR; local settings, the call log and the run archive |
| `preview-copy.json` | The design preview's wording. Never sent to the model; used only to refuse a line that repeats it |
| `generate-page.mjs` | **The one action (7 Dec 2026)**: spec plus CCR facts to a checked, published page. See below |
| `spec.mjs`, `trace-check.mjs`, `writer.mjs` | The spec parser, the sentence-level traceability checks, and the writer and fact-judge model calls |
| `facts.mjs` | Changes CCR facts through `ccr_propose_fact_update` and `ccr_apply_fact_update`; `fact-changes/` holds the change sets applied on 7 Dec |
| `reset-site.mjs`, `preview.mjs` | Clears the home page from the preview site (local only); the preview-only guard |

## One action: `generate-page` (7 Dec 2026)

```
npm run generate-page -- home        # about 6 minutes; publishes to the preview site only
node generate-page.mjs home --no-publish
```

It reads `specs/home.md`, pulls the facts through the CCR MCP and the page
model through the site MCP, has `claude-opus-5-5` write the page (Claude Code
headless, every tool and MCP server off, so the model sees only the spec, the
model and the facts), and sends the page and its trace to
`site_check_home_page`. That is the same gate a page from Claude Desktop
passes (`publish-checks.mjs`), and it checks three ways:

1. `trace-check.mjs`: every sentence traced to a CCR record and field that
   the spec lets that slot draw on; every name and number in the sentence
   present in the values it cites; counts equal to what the page lists; a
   sentence with no fact may not name, count or say what Radiant does; the
   spec's limits, banned phrases and required sections.
2. A second model call (the fact judge) reads each factual sentence beside the
   exact values it cites and says whether they support it.
3. `site_check_home_page`, the publish server's checks against the CCR.

A failed check goes back to the writer with the problems, up to three
attempts. If it still fails, nothing is published. Output, per run, in
`generated/home/<time>/`: `page.json`, `traceability.md` and `.json` (every
claim to its record, field, revision and value), `run.json` and `report.md`.
The run also logs a rendition in the CCR.

Needs: both DDEV projects running, `site-web` on port 3010, and the
`fact-editor` secret in `.env` (`CCR_WRITE_CLIENT_SECRET`) for `facts.mjs`.
`GENERATE_MODEL` and `JUDGE_MODEL` override the model.

The demo script, the proof run and the traceability map are in
`docs/home-page-demo.md` and `docs/demo/`.

## What changed on 2 Dec 2026

On 1 Dec the page on screen had been published by `rehearse.mjs`, which
copied stored messages field by field. Those messages were the design
preview's copy. Nothing had been generated.

- The CCR now holds facts with sources and no stored page copy
  (`ccr-d11/homepage/README.md`).
- The render recipe says, per field, what to write and which kinds of record
  may feed it.
- A generated field is `{ text, sources: [{ ccr_key, ccr_revision }, ...] }`:
  it lists **every** record it was written from.
- `site.mjs` no longer takes the model's word. Before it writes, it reads
  the same context bundle from the CCR and checks the page against it.
- `rehearse.mjs` is a chain check. It writes nothing unless told to, and
  what it would write says "Chain check" in every line.

## What the publish server checks

`site_publish_home_page` publishes nothing when a check fails, and says
which. `site_check_home_page` runs the same checks and never publishes.

Without the CCR (`site-cms.mjs`):

- every generated text lists at least one source; every source and item has
  a CCR key and revision; the page names its render recipe
- no value starts with `PLACEHOLDER`, `[MOCK]` or `[ASSUMED]`
- no text is over its limit or contains markup
- a statistic has a source link
- a missing section is listed under `omitted`

Against the CCR (`checks.mjs`):

| Check | Refuses when | Guardrail |
|---|---|---|
| `sources-in-the-ccr` | a cited record is not in the home page context bundle, is excluded, or is cited at a revision that is not current | |
| `recipe-followed` | the recipe is not the one the CCR returns; a field cites a kind of record its recipe line does not name; the sections are not in recipe order | |
| `copied-values` | a name, job title, sub-market, order, address or statistic differs from its record; a sub-market sits under the wrong market; a placeholder solution has a summary | |
| `figures-and-counts` | a figure is in no record cited for that field; a count ("four markets") is not the number on the page; a ranking ("leading") has no record behind it | `approved-claims-only` |
| `statistics-link-to-source` | a percentage or multiplier appears in running text; the statistic's link is not the one the CCR holds | `web-statistics-link-to-source` |
| `prohibited-vocabulary` | a word on the brand voice's prohibited list is used (this guardrail's severity is "warn", so it publishes and reports) | `prohibited-vocabulary` |
| `brand-voice-style` | an em dash or a contrast statement, when the brand voice has those rules | |
| `client-naming` | the text names a client the CCR excludes | `client-naming` |
| `pricing` | a price with no package record cited | `pricing-visibility` |
| `federal-sensitivity` | flags a restricted record for human review | `federal-sensitivity` |
| `brand-separation` | a Tracklynk message, feature or claim record is cited | `brand-separation` |
| `not-the-preview-wording` | a line repeats the design preview | |

A check tied to a guardrail follows that guardrail's **severity in the
CCR**: change the severity there and the behaviour here changes. A guardrail
the CCR does not return for the channel is not applied. A guardrail with no
test here is reported as `not_checked`, never as `passed`. The results go
back to Claude, onto the page (`?notes=1`) and into the CCR's rendition log.

`npm test` covers these (39 tests).

## Before a run

```bash
# 1. The CCR, with the home page facts loaded and a known client secret
cd ccr-d11 && ddev start
./scripts/load-homepage.sh                      # once; see homepage/README.md
ddev exec "CCR_OAUTH_SECRET_RENDERING_SERVICE=demo-secret drush ccr:oauth-clients"

# 2. The website CMS
cd ../site-cms && ddev start                    # ./scripts/rebuild.sh for a fresh, empty one

# 3. The front end, on http://localhost:3010
cd ../site-web && npm run dev

# 4. This folder
cd ../demo-bridge && npm install
cp .env.example .env                            # then set the two secrets (local demo: demo-secret, demo-publisher)
node check-no-preview.mjs                       # the CCR hands the model nothing from the preview
node rehearse.mjs                               # the chain works and the checks refuse what they should
```

Port 3010, not 3000: something else on this machine already uses 3000.

`.env` lets `site.mjs` sign in to the CCR for its checks without anyone
editing Claude Desktop's config. What Claude Desktop's config sets wins.

## Claude Desktop

`mcpServers` in `~/Library/Application Support/Claude/claude_desktop_config.json`
has two entries, next to `radiant-ccr`. Leave `radiant-ccr` as it is: it is
the Drupal 10 POC for the 4 Dec demo. Restart Claude Desktop after any change
to the bridge's code: it starts the servers once and keeps them.

```json
"ccr-d11": {
  "command": "/absolute/path/to/node",
  "args": ["/absolute/path/to/Radiant-CCR-MCP/demo-bridge/ccr.mjs"],
  "env": { "CCR_URL": "http://ccr-d11.ddev.site", "CCR_CLIENT_SECRET": "demo-secret" }
},
"radiant-site": {
  "command": "/absolute/path/to/node",
  "args": ["/absolute/path/to/Radiant-CCR-MCP/demo-bridge/site.mjs"],
  "env": { "SITE_CMS_URL": "http://radiant-site.ddev.site", "SITE_PUBLISHER_PASS": "demo-publisher", "SITE_WEB_URL": "http://localhost:3010" }
}
```

The `http://` addresses are deliberate: Node does not trust DDEV's local
certificate.

## The live run, and the proof

1. **Restart Claude Desktop.** New chat. Only the `ccr-d11` and
   `radiant-site` connectors on; web search off; nothing pasted into the chat.
2. Click +, choose `ccr-d11`, pick the **`radiant-digital-home`** prompt
   (skill 0.3.0), send. Allow each tool request. Claude calls
   `ccr_get_context_bundle`, `ccr_list_claims`, `ccr_get_generation_rules`,
   `site_get_home_page_model` and `site_get_page_spec`, writes the page and its
   sentence trace, calls `site_check_home_page` until it answers
   `would_publish`, then `site_publish_home_page` and `ccr_log_rendition`.
   Since 7 Dec the site MCP holds a Desktop page to the same gate as
   `generate-page`: CCR checks, every sentence traced, the spec's rules and the
   fact judge (`publish-checks.mjs`). The judge runs `claude -p` from the site
   MCP's process, on the signed-in Claude Code account.
3. Refresh http://localhost:3010. Add `?notes=1` for who published it, what
   was checked, what was left out and the records behind every line. The
   traceability map is in `generated/home/<time>/traceability.md`; the publish
   answer gives the path.
4. **Evidence that Claude did it:** `node evidence.mjs --minutes 15`. Expect
   the client `claude-ai` in the bridge's call log, the same calls in Claude
   Desktop's own logs, and a rendition that names a model.
5. **Evidence it is generated:** run the prompt a second time in a new chat,
   then `node compare-runs.mjs`. The wording should differ and the copied
   facts should not.
6. **A fact changes the page:** in the same chat, ask Claude to change a fact
   (it calls `ccr_propose_fact_update`, then `ccr_apply_fact_update` with a
   source), or use `node facts.mjs set ...`. Run the prompt again, and the
   traceability map shows the new revision behind the line.
7. *(Paused 7 Dec 2026.)* The **`radiant-digital-home-markets-first`** prompt
   writes its own headline, and the assembly now requires the approved
   positioning headline, so the publish server refuses it. Its recipe and
   skill need the same update as the home one, if the variant is still wanted.
8. After a good run, snapshot both databases:
   `ddev snapshot --name generated-YYYYMMDD` in `ccr-d11` and in `site-cms`.

| Script | Answers |
|---|---|
| `node evidence.mjs` | Who called what: the bridge's log, Claude Desktop's logs, the page, the renditions |
| `node trace.mjs [--out trace.md]` | For every line: text, CCR records and revisions, recipe rule |
| `node compare-runs.mjs [--out compare.md]` | Two runs: wording against facts |
| `node check-no-preview.mjs [--dump]` | What the CCR hands the model, compared with the preview. `--dump` writes it to `logs/model-input.json` |
| `node call.mjs <ccr\|site> <tool> [json]` | One tool call by hand |

Every publish is saved to `runs/`, and every tool call to `logs/calls.jsonl`
with the name the MCP client gave (`claude-ai` for Claude Desktop,
`rehearsal-*` for the chain check). Neither folder is committed.

## The chain check (no model)

```bash
node rehearse.mjs                                                     # writes nothing
```

It makes the skill's calls, builds a stand-in page whose every generated
line reads "Chain check: <field>" (the headline and summary line are the
approved messages, copied), and confirms that every CCR check passes it,
that the gate then refuses it at the trace stage, and that five tampered
copies are refused (an invented record, a stale revision, a changed name, a
statistic in running text, a line of the preview).

`--publish` was removed on 7 Dec 2026: a stand-in page has no traced, judged
sentences, so the publish server refuses it. Publish with `generate-page` or
from Claude Desktop.

## Why a bridge, and what is still local

The CCR's MCP is HTTP with OAuth on a local DDEV address. Claude Desktop's
own connectors are reached from Anthropic's side and cannot see a local
address, and the `claude-desktop` OAuth client waits on hosting and Entra.
So everyone using this bridge is one service account. Per-user sign-in is in
the build notes as not done yet.

## If the live run fails

```bash
cd site-cms && ddev snapshot restore pre-review-plan-20261202   # the 30 Nov page (the preview's copy)
cd ccr-d11  && ddev snapshot restore pre-review-plan-20261202   # the CCR before the 2 Dec rework
```

Those restore the state shown on 1 Dec, which does not meet the review's
test. A better fallback is the newest file in `runs/` and its trace
(`node trace.mjs`): a page a model wrote, with its evidence.
