# Page specification: radiant.digital home page

Version 1.0, 7 Dec 2026. `node demo-bridge/generate-page.mjs home` reads this file. It reads the
tables and lists below, so keep their shape: a column added or renamed changes what the generator
does.

## Purpose and audience

**Purpose.** A first-time visitor understands in one screen where Radiant takes its customers (the
autonomous enterprise) and how it gets them there (its solutions and services). The rest of the page
gives the evidence: what each solution does, the markets served, the problems those markets face,
and who leads the company.

**Audience.** Technology leaders in agencies and enterprises: the CCR record
`persona.enterprise-and-agency-technology-leader`, which the assembly references.

## Settings

| Setting | Value |
|---|---|
| assembly | home_page.radiant-digital |
| recipe | render_recipe.radiant-digital-home |
| channel | corporate-website |
| use | public |
| publish | preview only |

## Sections

In page order. **Mode**: `copy` takes a value from one CCR record word for word; `list` copies names
from the records the assembly lists; `write` is written new on every run from the records named.
**Max** is this spec's limit in characters. It is tighter than the website CMS limit on purpose: we
are reducing content. **Gap allowed** means the section may be left out when its records are
missing, and the run reports it as a gap.

| Slot | Mode | Intent | Draws on (CCR) | Max | Tone | Gap allowed |
|---|---|---|---|---|---|---|
| meta_title | write | Radiant Digital, then the positioning theme | organization.radiant-digital, ref_theme | 60 | plain | no |
| meta_description | write | The positioning, then the markets served | ref_messages, ref_markets_featured, ref_sub_markets | 155 | plain | no |
| eyebrow | write | The positioning theme's name as a label | ref_theme | 30 | label | no |
| headline | copy | The approved headline message, word for word | ref_messages (type headline) | 70 | as approved | no |
| summary_line | copy | The approved supporting statement, word for word | ref_messages (type supporting statement) | 120 | as approved | no |
| stat | copy | One outcome metric, from the featured claim, with its source link | ref_featured_claim | 12 | as approved | yes |
| clients | list | Client names with logo permission | ref_client_references | | | yes |
| solutions.heading | write | The solutions, framed as a way to the autonomous enterprise | ref_theme, ref_messages, ref_solutions | 50 | confident, concrete | no |
| solutions.text | write | What kinds of solution are listed and what they work on | ref_messages, ref_solutions | 140 | concrete | no |
| solutions.items | list | Name; one-line summary of what it does, from its own definition | ref_solutions | 110 | concrete | no |
| enablers.line | write | Lead-in: the services as the other way customers get there | ref_theme, ref_messages, ref_services | 100 | concrete | no |
| enablers.items | list | Name; what the service covers, from its definition | ref_services | 110 | concrete | no |
| markets.heading | write | Names or counts the markets and sub-markets | ref_markets_featured, ref_sub_markets | 50 | plain | no |
| markets.text | write | Who Radiant serves across the markets | organization.radiant-digital, ref_markets_featured, ref_sub_markets | 140 | plain | no |
| markets.items | list | Market names, each with its sub-markets | ref_markets_featured, ref_sub_markets | | | no |
| use_cases.heading | write | The problems these markets face | ref_use_cases | 50 | plain | no |
| use_cases.text | write | One sentence on the kinds of problem | ref_use_cases | 120 | plain | no |
| use_cases.items | list | Name, market, the problem from its problem statement; no promise | ref_use_cases | 110 | plain | no |
| leadership.heading | write | Introduces the leaders; no claim about them | ref_executives, ref_senior_leaders, ref_practice_leaders | 50 | plain | no |
| leadership.text | write | How many leaders, in which groups | ref_executives, ref_senior_leaders, ref_practice_leaders | 120 | plain | no |
| leadership.groups | list | Names and job titles, in three groups | ref_executives, ref_senior_leaders, ref_practice_leaders | | | no |
| careers.heading | write | An invitation to work here, tied to what Radiant does | organization.radiant-digital, ref_services | 50 | warm, plain | no |
| careers.text | write | The kind of work; no open roles or benefits | organization.radiant-digital, ref_services, ref_markets_featured, ref_sub_markets | 140 | warm, plain | no |
| closing | write | Invite a conversation about where the reader wants to take their organization | ref_theme, ref_messages, ref_personas | 100 | direct | no |
| address | copy | Headquarters street address, city, region | organization.radiant-digital (ref_hq) | | | no |

## Messaging rules

- Lead with the autonomous enterprise. The headline and summary line are the approved positioning,
  copied, never reworded.
- Outcomes and metrics over service lists. A figure appears only in the stat block, from an
  approved claim with its source link. With no approved claim the stat block is left out.
- Concise. Every written line stays under this spec's limit; say one thing per sentence.
- Product- and solution-led. Describe solutions and services by what they do and as how customers
  get to the autonomous enterprise.
- Do not describe Radiant as a digital transformation company or a services company, and do not use
  the phrases listed under "Not on this page".
- Write in the CCR brand voice (`brand_voice.radiant-digital`): its principles, style rules and
  prohibited words.

## Not on this page

- digital transformation
- transformation services
- applied AI
- AI-first
- one-stop shop
- end-to-end

## Hard rule: every factual claim traces to a CCR record

A factual claim is any statement that could be true or false about Radiant, its offerings, its
markets, its people or its results. Every one must trace to a CCR record and field. No invented
numbers, clients, names, capabilities or results.

How the generator enforces it:

1. The writer returns, for every written field, each sentence with the CCR records and fields it
   states (`trace`). A sentence with no fact is marked `non_factual` and may only invite or direct
   the reader.
2. The generator checks each sentence itself: every name and number in it must appear in a cited
   record, every cited record must be in the context bundle at the cited revision, and a
   `non_factual` sentence may not name anything, count anything or say what Radiant is or does.
3. A second model reads each factual sentence beside the exact values it cites and answers whether
   those values support it. An unsupported sentence fails the run.
4. The site MCP's `site_check_home_page` runs the publish server's checks against the CCR.

Any failure, after up to three attempts in which the writer is shown the problems, fails the run and
nothing is published.
