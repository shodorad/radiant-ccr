# Demo script: CCR to home page in one action

For the live demo with Lam. About 25 minutes, most of it two generation runs of about 6 minutes each.
Talk over them while they run.

## Before Lam joins (10 minutes)

1. Start Docker, then `cd ccr-d11 && ddev start` and `cd site-cms && ddev start`.
2. `cd site-web && npm run dev` (http://localhost:3010).
3. **Restart Claude Desktop** (it loads the connectors' code at start), if you will use it.
   `cd demo-bridge && npm test` (52 pass), `node rehearse.mjs` (passes) and
   `cd ccr-d11 && ddev drush php:script scripts/check-duplicates.php` (PASS).
4. Do a backup run, `npm run generate-page -- home`, and keep its folder name from the last line.
   If a live run fails or runs long, open that folder instead.
5. Clear the page: `node reset-site.mjs --yes`. Open http://localhost:3010 in a tab: it has no page.

## Live

**1. The facts, and where each came from (3 min).**
`node call.mjs ccr ccr_get_record '{"key":"message.autonomous-enterprise-headline","channel":"corporate-website","use":"public"}'`
It shows the approved headline as one CCR record. Open
https://ccr-d11.ddev.site/node/225/revisions to show it was written through the MCP: the revision log
holds the source (the 3 Dec review, line 35), the reason and who asked. Then
https://ccr-d11.ddev.site/node/6/revisions shows the Federal market's definition with its sub-market
list removed, because the sub-markets are their own records.

> Say: one fact lives in one record, and every change goes through the MCP with a source.

**2. The spec (2 min).** Open `specs/home.md`. Show the Sections table: each slot's intent, the
records it may draw on, its limit, and whether a gap is allowed. Then the messaging rules and the
hard rule: every factual claim traces to a CCR record.

> Say: the spec gives direction and holds no page copy. The only wording reused as written is the
> two approved positioning sentences.

**3. Hit the button (6 min).** Two ways; both pass the same gate in the site MCP.

- *Claude Desktop (what Lam asked to see on 2 Dec).* New chat. Under + → Plugins → Connectors,
  turn on `ccr-d11` and `radiant-site` and turn off `radiant-ccr` (the old D10 CCR) and the rest.
  That menu only toggles connectors; it does not list their prompts. Paste the prompt text
  (print it with `node call.mjs ccr --prompt radiant-digital-home` in `demo-bridge/`) and send. Lam watches
  Claude read the spec and the facts, write the page with its trace, and get refused and fix it
  if a sentence is not supported. It then publishes and logs the rendition. Allow each tool call.
  The traceability map path is in Claude's last message.
- *Terminal.* In `demo-bridge/`: `npm run generate-page -- home`.

While it runs:
- Step 2 of the output: 66 records pulled through the CCR MCP, 7 withheld by governance, two gaps
  named with their reasons (stat, clients).
- Step 3: the writer is Claude Opus with no tools. It sees the spec, the page model and the facts,
  nothing else.
- The check (`site_check_home_page`): the CCR checks, every sentence against what it cites, the
  spec's rules, then a second model judging each factual sentence.
- If an attempt is refused, the problems go back to the writer. That is the system working, so show
  it.

**4. The page and its proof (3 min).** Open http://localhost:3010, then http://localhost:3010/?notes=1
for the CCR record behind each line. Open `traceability.md` in the run folder. Pick a sentence Lam
chooses and follow it to the record, field, revision and value.

> Say: 46 of 46 factual sentences trace to a record; 0 unsourced claims. Stat and clients are empty
> because the CCR has no approved metric or client permission, and the run says so. It does not
> make one up.

**5. Change one fact through the MCP (2 min).** In Claude Desktop, ask: "Change the headline
message to … , source: live demo". Claude proposes the change, shows the old and new values and
what uses the record, then applies it. Or, in the terminal, let Lam pick the wording, or use:

```
node facts.mjs set message.autonomous-enterprise-headline message_text "The autonomous enterprise is where we take every customer." \
  --doc "Live demo, <date>" --at "demo" --reason "Demo: change one fact and regenerate" --by "Lam Huynh" --yes
```

It shows the proposal first: old value, new value, and the record that uses it
(`home_page.radiant-digital`). Then it applies the change as a new approved revision.

**6. Regenerate (6 min).** Run the prompt again in a new Desktop chat, or
`npm run generate-page -- home`. Nothing else is edited. Open the page:
the headline is the new wording, and `traceability.md` cites the headline record at its new
revision. Other sentences may be worded differently. That is by design: the facts are the same and
the wording is written fresh each run.

**7. Restore and close (2 min).** Put the approved wording back with the same command:
`"The autonomous enterprise is where we take our customers."`, source the 3 Dec review, line 35.
Run the duplicate check (PASS). Then the open questions in `docs/home-page-demo.md`, section 6.

## If something goes wrong

- **A run fails three times.** Nothing is published. The problems are in the run folder's
  `run.json`. Open the backup run.
- **`facts.mjs` says "not configured".** `CCR_WRITE_CLIENT_SECRET` is missing from
  `demo-bridge/.env`.
- **The CCR or the site does not answer.** Start DDEV, then run `ddev describe` in each project.
