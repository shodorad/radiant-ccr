# Demo runbook: CCR v1.0 build

About 20 minutes, against the local DDEV site. Every command below was run
against the build on 25 Nov 2026, except the live approval in step 6, which
the kernel tests cover but which needs one rehearsal.

The story: **the spec became a working repository, and the repository refuses
anything that isn't approved for the channel and use asked for.** All the seed
content is in draft, so it refuses everything until someone approves a record
in front of the audience.

## 0. Before the audience arrives

```bash
cd ccr-d11
ddev start

# Give the rendering-service client a known secret (stored hashed; local only)
ddev exec "CCR_OAUTH_SECRET_RENDERING_SERVICE=demo-secret drush ccr:oauth-clients"

# Shell helpers for the rest of the demo
B=https://ccr-d11.ddev.site
TOKEN=$(curl -sk $B/oauth/token -d grant_type=client_credentials \
  -d client_id=rendering-service -d client_secret=demo-secret \
  | python3 -c 'import sys,json;print(json.load(sys.stdin)["access_token"])')
mcp() {  # mcp <tool> '<json arguments>'
  curl -sk $B/mcp/post -H "Authorization: Bearer $TOKEN" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$1\",\"arguments\":$2}}" \
    | python3 -c 'import sys,json;print(json.load(sys.stdin)["result"]["content"][0]["text"])'
}
```

The token lasts an hour. Log in to https://ccr-d11.ddev.site/user/login
(admin / admin) in a browser tab. Run the full test suite beforehand
(`ddev exec ./vendor/bin/phpunit -c phpunit.ccr.xml`, about 7 minutes) and
keep the result on screen for step 8.

## 1. The model is data (2 min)

Open `model/domain.yml` next to the spec's section 8.

- Every bundle and field in spec sections 6 to 13 is transcribed here.
- `scripts/build-model.php` builds Drupal from it; `export-recipe.php` writes
  the `ccr_model` recipe; `rebuild.sh` builds a fresh site with no clicks.
- Point: changing the model means editing YAML and rebuilding, not clicking
  through Drupal admin screens.

## 2. The editor's view (3 min)

In the browser: **Content**, filter by type, open **Federal** (a market).

- Stable key `market.federal`: what every API and MCP call uses.
- The governance fields on every record: owner, usage rights, allowed
  channels, sensitivity, AI use, review date.
- Moderation state: **Draft**. Every seed record lands in draft, so nothing is
  auto-approved (spec 16).
- The retired positioning messages: imported for history, never served.

## 3. Readiness: what's missing for each target (2 min)

Open https://ccr-d11.ddev.site/admin/reports/ccr-readiness (or
`ddev drush ccr:readiness`).

- Company overview deck: **0/19**. The rows show exactly which records are
  missing: messaging, claims, case studies, client references.
- Point: this report is the content ask to Marketing and the product owners.

## 4. Closed by default (2 min)

```bash
curl -sk -o /dev/null -w "%{http_code}\n" $B/node/1                    # 403: no anonymous pages
curl -sk -o /dev/null -w "%{http_code}\n" -X POST $B/jsonapi \
  -H "Authorization: Bearer $TOKEN"                                    # 405: JSON:API is read-only
curl -sk "$B/ccr/api/context-bundle?assembly=company_overview.radiant-digital" \
  -H "Authorization: Bearer $TOKEN"                                    # missing_context
```

The last one fails because the request names no channel and no use. Every
governed request needs both.

## 5. The MCP server (3 min)

```bash
curl -sk $B/mcp/post -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' \
  | python3 -c 'import sys,json;[print(t["name"]) for t in json.load(sys.stdin)["result"]["tools"]]'

mcp ccr_get_context_bundle '{"assembly_key":"company_overview.radiant-digital","channel":"sales-deck","use":"sales"}'
mcp ccr_get_record '{"key":"market.federal","channel":"sales-deck","use":"sales"}'
```

Both return `excluded`, with `failed_test: state`. The repository explains
*why* it refused, and the refusal is logged.

## 6. Governance, live (5 min)

**Approve a record.** In the browser, edit **Federal**:

1. Set usage rights to include **sales**, allowed channels to include
   **Sales deck**, AI use to **allowed**. Save with the transition to
   **In review**.
2. Edit again and apply **Approve**. The review date fills in automatically
   (12 months for domain records).

Back in the terminal:

```bash
mcp ccr_get_record '{"key":"market.federal","channel":"sales-deck","use":"sales"}'   # now returned
mcp ccr_get_record '{"key":"market.federal","channel":"social","use":"public"}'      # still excluded
```

Same record, different channel and use: refused. That is the governance
filter.

**Try to approve a fragment without verification.** Open the draft
**Autonomous Enterprise** message (f_message) and try to approve it without
"Verified by" and "Verified on". Approval is blocked: fragments need an SME
verifier first.

## 7. What Claude does with it (1 min, talk only)

Claude Desktop calls `ccr_get_context_bundle`, writes within the guardrails
from `ccr_get_generation_rules`, and records `ccr_log_rendition` with the exact
revision of every record it used. The path was proven locally with temporary
records. Per-user Claude Desktop sign-in waits on hosting and Entra SSO.

## 8. Proof (1 min)

Show the test result: 40 tests, including 16 governance tests (draft,
expired, wrong channel, restricted, anonymized client). To run one class live:

```bash
ddev exec ./vendor/bin/phpunit -c phpunit.ccr.xml --filter GovernanceFilterTest
```

## 9. Close: what's needed to finish (2 min)

From `build-notes.md`:

- **Lam:** hosting (this unlocks stage, SSO and the per-user Claude Desktop
  gate), the approver list, sign-off on the 14 departures.
- **Marketing and product owners:** Autonomous Enterprise messaging, proof
  statistics, product facts. The readiness report from step 3 is the list.
- **Engineering:** an embedding key for the semantic index.

## After the demo

Step 6 leaves Federal approved. `./scripts/rebuild.sh` resets the site to the
seed (it destroys the local database).
