# Front end (radiant.digital home page)

Next.js (App Router). One page, `app/page.tsx`, rendered on the server from
the website CMS at request time with caching off, so a publish shows on
refresh. It reads the website CMS only (`CMS_URL` in `.env.local`) and never
calls the CCR.

```bash
cp .env.example .env.local
npm install
npm run dev          # http://localhost:3010
```

Add `?notes=1` to see, under the footer, which sections were left out and
why, and the CCR record and revision behind every item.

## What comes from where

| Part | Source |
|---|---|
| Every word of content: eyebrow, headline, section headings and paragraphs, solutions, enablers, markets, leaders, closing line, address | The website CMS (`lib/cms.ts`), published there from the CCR |
| Layout and styles | The designer's stylesheet, unchanged, in `app/globals.css` (from the design preview, 30 Nov 2026). Additions are in `app/site.css` |
| Navigation, button labels, the ask panel and its prompts, photographs, the film | `lib/chrome.ts` and `public/assets/` (from the design preview). Images are matched to records by CCR key |

A section with no content is not rendered. The use-case library shows its
heading and the empty state when it has no cards.

## Not built

Static in this build, as planned for 1 Dec: the ask panel does not answer,
the use-case filters do not filter, the leadership photographs have no
name tags on hover, and the client logo strip would list names as text.
