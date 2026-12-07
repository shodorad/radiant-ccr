# CCR milestones to the Q1 2027 launch

Written Mon 7 Dec 2026, from Lam's asks in the Daily Marketing/Design Work Review of 3 Dec 2026
and the state of this repo on branch `feature/ccr-fact-model` (commit fa07f9c).

The dates after 7 Dec are proposed. Lam sets them. Each milestone has an exit test, so it is done
when the test passes, whatever the date.

## Fixed dates

| Date | What | Source |
|---|---|---|
| Mon 7 Dec | Demo: spec plus CCR facts to a generated home page in one action | 3 Dec review |
| 8 to 20 Dec | Shobhit out. Lam said nobody can take the CCR over in that time | 3 Dec review |
| Fri 18 Dec | Lam's draft of the new Autonomous Enterprise overview deck | 3 Dec review |
| Mon 21 Dec | Shobhit back | 3 Dec review |
| Every two weeks | 30 minutes with Shankar for go-live approvals (Tushar is booking it) | 3 Dec review |
| By 31 Mar 2027 | Launch target, Q1 2027 | 3 Dec review |

## Where things stand on 7 Dec

The home page is generated from a spec and CCR facts with one command
(`npm run generate-page -- home`), and Claude Desktop pages pass the same publish check. 46 of 46
factual sentences trace to a CCR record, field and revision. The duplicate check finds 0 repeated
facts for the home page (it found 6 before). 14 of 16 page sections are filled. The stat and the
client logos are empty because no owner has supplied a method or a logo permission. Details and
proof logs: `docs/home-page-demo.md`.

## M0. Home page demo (Mon 7 Dec) **Done**

Exit test, all passed on 7 Dec:

- One action produces a rendered page from a clean state.
- Every factual sentence traces to a CCR record; 0 unsourced claims.
- Changing one fact through the MCP and running again changes the page, with no other edit.
- No fact is stored in more than one record (home page scope).

## M1. Decisions from Lam (by Mon 21 Dec)

The fact model work in M2 changes content types that every page uses, so it waits on these.
Lam can answer them while Shobhit is out.

| # | Decision | Options | Ref |
|---|---|---|---|
| D1 | Where a shared fact lives | A new Fact content type that other records reference, or keep facts on the record that owns them and reference that field | C2 in `current-state.md` |
| D2 | Which content types get the Markdown field, and its size limit | Lam's hybrid: discrete fields for facts that must be checked, one Markdown field for the rest, with a heading template and a cap per type | C4 |
| D3 | Does an agent's fact change go live at once | Today apply saves an approved revision. The other option saves a draft that a person approves in the editor | C5, departure 19 |
| D4 | Can the two Autonomous Enterprise sentences go on the public site | Lam called the deck internal on 3 Dec. They are in the CCR, cleared for the website from 3 Dec, and so far shown only on the local preview | `home-page-demo.md` §5 |
| D5 | Who owns the missing facts | The telecom stat needs a method; the client logos need permission; RAIN needs a definition | `home-page-demo.md` §6 |
| D6 | What "launch" means in Q1 2027 | For example: the redesigned radiant.digital reads its pages from the CCR, or the CCR is live for the sales and marketing teams first | |

## M2. Fact model (21 Dec to Fri 8 Jan)

Lam's rules from 3 Dec: a fact lives in one place; a fact used in more than one place becomes its
own record and others reference it, "like variables"; agents do the updating.

Build:

- The shared fact record and a reference to a single fact (`{{fact:key}}`), with a resolver (D1).
- The Markdown field on the content types Lam picks, with its template and cap (D2).
- A source location field (document plus slide, page or section).
- `ccr_list_facts`: "show me all the facts for the federal market", with each fact's status,
  source and where it is used. This closes the agent update loop with the existing
  `ccr_propose_fact_update` and `ccr_apply_fact_update`.
- A migration that turns facts restated in prose into references. It runs only with approval,
  deletes nothing and can be reverted.

Exit test:

- The founding year (Lam's example) is one record, and every page that states it references it.
  The year is in no source on this machine, so it needs one first.
- An agent lists the federal market's facts, changes one, and the change log shows the source,
  the reason and who asked.
- The home page still generates, with the same trace and duplicate results as M0.

Christmas and New Year fall inside this milestone, so it has about 11 working days.

## M3. Fact extraction from source material (Mon 11 Jan to Fri 22 Jan)

Build:

- A deck reader that keeps slide numbers, and a dated website snapshot reader (one exists for the
  27 Jul 2026 snapshot).
- An extraction skill, stored in the CCR as a skill record so it is versioned. It breaks a source
  into facts at the size a page needs, maps each to a content type and field, and keeps the quote
  and its location.
- Matching before anything is written. Each candidate is labelled new, duplicate, conflict or
  update. A conflict (same fact, a different value) stops and goes to a person.
- A review file. Writing happens in a separate step, through the same MCP tools as M2.

First sources: the approved Autonomous Enterprise overview deck (needs Lam's draft of 18 Dec and
its approval), then the current website.

Exit test:

- The deck's facts are in the CCR with slide numbers, 0 duplicates, and each conflict listed for
  review.
- A second run on the same deck writes nothing new.

## M4. Scheduled integrity check (Mon 25 Jan to Fri 29 Jan)

`ccr-d11/scripts/check-duplicates.php` already reads every record and changes nothing. Build:

- A schedule (cron on stage or CI).
- Report only findings that are new since the last run, and send each one to an owner (Jira or
  Teams).
- One scope per page or assembly, beyond the home page.
- New rules: a short value restated in another record's prose, and two records giving different
  values for one fact.

Reworded duplicates need semantic matching. That adds an embeddings dependency, which needs
approval first.

Exit test: a planted duplicate and a planted conflict are each reported once, to an owner, and
nothing in the CCR changes.

## M5. More outputs from the same facts (Mon 1 Feb to Fri 19 Feb)

Lam's test from the 2 Dec review: the CCR can recreate the radiant.digital site page by page.

Build:

- A federal market page spec and assembly. Lam expects market pages to be product-led (how
  Cockpit AI and the products solve each market's problems), so this follows Raima's market page
  design and Deena's content direction.
- The publish server generalised beyond the home page.
- The overview deck as a PowerPoint generated from CCR facts, in the Radiant template.
- A fact coverage table for every main page of the site: what each page needs, what the CCR holds,
  what is missing.

Exit test:

- The federal market page and the overview deck each generate in one action with the same trace
  and duplicate checks as the home page.
- The coverage table shows every main page, with an owner for each gap.

## M6. Launch readiness (Mon 22 Feb to Fri 19 Mar)

Known gaps today, from the build notes and `home-page-demo.md`:

- Hosting and a stage environment. Everything runs locally today.
- Publishing is to the local preview only, by design. Going live needs a production publish path
  and Shankar's approval (the two-weekly slot).
- One service account writes every fact change. Per-person identity waits on Microsoft Entra SSO.
- Content owners for each area of facts, and the open gaps from D5 filled.

Exit test: depends on D6. As a starting point, the pages in the launch scope generate on stage,
pass every check, and Shankar has approved them.

That leaves 22 to 31 Mar as buffer before the end of Q1.

## Dependencies outside the CCR

| Needed | From | For |
|---|---|---|
| Autonomous Enterprise deck and video files | Lam (SharePoint) | M3 |
| Approved overview deck | Lam, draft 18 Dec | M3, M5 |
| Market page design | Raima | M5 |
| Market page content direction (product-led) | Deena | M5 |
| Stat method, client logo permission, RAIN definition | Owners to be named (D5) | M5, M6 |
| Hosting decision and Entra app registration | To be named | M6 |

## Open question

`CLAUDE.md` still lists a PowerPoint demo on Wed 30 Dec 2026 for the Drupal 10 test build
(`radiant-ccr`). The home page facts are in the Drupal 11 CCR, and this plan puts the deck in M5.
Is the 30 Dec date still on, and if so, on which CCR?
