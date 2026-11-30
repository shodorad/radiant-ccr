# Mock demo data (local only)

Invented content for Radiant Digital and Tracklynk, approved for the
**sales deck** channel and **sales** use, so the API and MCP calls return
data in a demo. Lam asked (24 Nov 2026) to see the structure, mock content
and the calls.

This is the one exception to "nothing seeds as approved". It never goes to
stage or production: `seed/` is the real seed, and this folder is loaded
only on request.

## How it is marked

- Every invented text value starts with `[MOCK]`, so it shows up in any API output.
- Every new record's title ends with `(mock)`, and its key contains `mock`.
- Every new record's governance notes say MOCK DATA.
- Fragments are "verified" by admin with confidence `estimate`; claims and
  metrics cite `https://example.com/mock-source`.
- The organization logos are generated grey "MOCK LOGO" placeholders.
- Every approval revision is logged as "MOCK: approved by scripts/approve-local.php".

Values that cannot carry a marker and are invented: the product lines'
lifecycle stage (`pilot`), metric values (40%, 12%) and Tracklynk's
headquarters (set to the Vienna, VA headquarters).

## What it adds

| Company | Records |
|---|---|
| Radiant Digital | Legal name, description, mission, websites, logo; 3 leaders; positioning theme, headline, supporting statement, 3 differentiators; 3 claims (one with a metric); 1 persona; 3 services and 4 markets given definitions; Cockpit.ai approved |
| Tracklynk | Legal name, description, mission, HQ, website, logo; 2 leaders; theme, headline, 2 differentiators; 3 claims (one with a metric); 1 persona; 1 onboarding service; Tracklynk.ai approved |

Two new assemblies tie them together: `company_overview.mock-radiant-digital`
and `company_overview.mock-tracklynk`. The real
`company_overview.radiant-digital` is untouched (it waits on the 2027
Autonomous Enterprise messaging).

Existing seed records (the two organizations, Vienna HQ, markets, services,
product lines) are enriched, not replaced: each mock entry carries the full
seed record plus the added fields, because the loader writes every field
named anywhere in a file.

## Load and remove

```bash
./scripts/load-mock.sh        # snapshots the DB, loads mock/, approves it
ddev snapshot restore <name>  # back to the snapshot; or ./scripts/rebuild.sh for a fresh site
```

## The calls

Set up `$B`, `$TOKEN` and `mcp()` as in `docs/demo.md` step 0, then:

```bash
# One company
mcp ccr_get_record '{"key":"organization.tracklynk","channel":"sales-deck","use":"sales"}'

# Same record, a channel it is not approved for: refused
mcp ccr_get_record '{"key":"organization.tracklynk","channel":"social","use":"public"}'

# Everything a deck about the company needs, in one call
mcp ccr_get_context_bundle '{"assembly_key":"company_overview.mock-radiant-digital","channel":"sales-deck","use":"sales"}'
mcp ccr_get_context_bundle '{"assembly_key":"company_overview.mock-tracklynk","channel":"sales-deck","use":"sales"}'

# Leadership (people point at their company; the overview does not list them)
curl -sk -G "$B/jsonapi/ccr/domain/person" -H "Authorization: Bearer $TOKEN" \
  --data-urlencode "filter[field_ref_org.field_ccr_key]=organization.tracklynk" \
  --data-urlencode "ccr_channel=sales-deck" --data-urlencode "ccr_use=sales"
```

Context bundles return a warning, "No approved render recipe", because the
generation records are still drafts. The content is complete.
