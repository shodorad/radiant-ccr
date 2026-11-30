# Demo bridge: Claude Desktop to the CCR and the website CMS

Two local MCP servers for the 1 Dec 2026 demo, plus a scripted rehearsal.
Local only.

```
CCR (ccr-d11)  ──ccr.mjs──▶  Claude Desktop  ──site.mjs──▶  Website CMS (site-cms)
                              writes the page                    │ JSON:API
                                                                 ▼
                                                        Front end (site-web)
```

| File | What it does |
|---|---|
| `ccr.mjs` | Passes `tools`, `prompts` and `resources` calls through to the ccr-d11 MCP (`POST /mcp/post`). Signs in as the `rendering-service` client and renews the token. Adds no tools and reads no content itself |
| `site.mjs` | Three tools for the website CMS: `site_get_home_page_model`, `site_publish_home_page`, `site_get_home_page` |
| `site-cms.mjs` | The validation rules and JSON:API calls behind `site.mjs` |
| `rehearse.mjs` | Runs the skill's steps through both servers with no model, copying CCR values field by field. A check of the chain, and the fallback if the live run fails |

## Why a bridge

The CCR's MCP is HTTP with OAuth on a local DDEV address. Claude Desktop's
own connectors are reached from Anthropic's side and cannot see a local
address, and the `claude-desktop` OAuth client waits on hosting and Entra.
So everyone using this bridge is one service account. Say so in the demo:
per-user sign-in is in the build notes as not done yet.

## Before a run

```bash
# 1. The CCR, with the home page content loaded and a known client secret
cd ccr-d11 && ddev start
./scripts/load-homepage.sh                      # once; see homepage/README.md
ddev exec "CCR_OAUTH_SECRET_RENDERING_SERVICE=demo-secret drush ccr:oauth-clients"

# 2. The website CMS
cd ../site-cms && ddev start                    # ./scripts/rebuild.sh for a fresh, empty one

# 3. The front end, on http://localhost:3010
cd ../site-web && npm run dev

# 4. This folder
cd ../demo-bridge && npm install
```

Port 3010, not 3000: something else on this machine already uses 3000.

## Rehearsal (no model)

```bash
CCR_CLIENT_SECRET=demo-secret SITE_PUBLISHER_PASS=demo-publisher node rehearse.mjs --dry-run   # prints the page
CCR_CLIENT_SECRET=demo-secret SITE_PUBLISHER_PASS=demo-publisher node rehearse.mjs             # publishes and logs
```

It ends with a home page in the website CMS (1 page, 5 solutions, 6
services, 4 markets, 13 leaders) and a rendition row in the CCR at
https://ccr-d11.ddev.site/admin/content/ccr-renditions listing all 58
record revisions used. The rendition names the model as "none (scripted
rehearsal)".

## Claude Desktop

Add two entries to `mcpServers` in
`~/Library/Application Support/Claude/claude_desktop_config.json`, next to
`radiant-ccr`. Leave `radiant-ccr` as it is: it is the Drupal 10 POC for the
4 Dec demo. Use the absolute path of your `node` (`which node`) and of this
folder, then restart Claude Desktop.

```json
"ccr-d11": {
  "command": "/absolute/path/to/node",
  "args": ["/absolute/path/to/Radiant-CCR-MCP/demo-bridge/ccr.mjs"],
  "env": {
    "CCR_URL": "http://ccr-d11.ddev.site",
    "CCR_CLIENT_SECRET": "demo-secret"
  }
},
"radiant-site": {
  "command": "/absolute/path/to/node",
  "args": ["/absolute/path/to/Radiant-CCR-MCP/demo-bridge/site.mjs"],
  "env": {
    "SITE_CMS_URL": "http://radiant-site.ddev.site",
    "SITE_PUBLISHER_PASS": "demo-publisher",
    "SITE_WEB_URL": "http://localhost:3010"
  }
}
```

The `http://` addresses are deliberate: Node does not trust DDEV's local
certificate.

**The run.** In a new chat, pick the `radiant-digital-home` prompt from the
`ccr-d11` server. Claude calls `ccr_get_context_bundle`, `ccr_list_claims`,
`ccr_get_generation_rules`, `site_get_home_page_model`, writes the page,
calls `site_publish_home_page` and then `ccr_log_rendition` with the page
URL. Refresh http://localhost:3010. Add `?notes=1` to see what was left out
and which CCR record and revision each line came from.

## What the publish server refuses

`site_publish_home_page` publishes nothing when any of these is true, and
says which:

- an item has no CCR key or revision
- a value starts with `PLACEHOLDER`, `[MOCK]` or `[ASSUMED]`
- text is over its limit, or contains markup
- a statistic has no source link
- a section is missing and is not listed under `omitted`

`npm test` covers these rules (8 tests).

## If the live run fails

Both databases were snapshotted after a good rehearsal on 30 Nov 2026:

```bash
cd site-cms && ddev snapshot restore rehearsed-20261130
cd ccr-d11  && ddev snapshot restore homepage-rehearsed-20261130
```

`rehearsal-home-page.jpg` is the page as it rendered then. Or run
`rehearse.mjs` live: it shows the same calls with their results.
