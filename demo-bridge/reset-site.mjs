#!/usr/bin/env node
// Removes the published home page from the PREVIEW website CMS, so the demo
// can start from "the page does not exist". The CCR is not touched.
//
//   node reset-site.mjs          # shows what it would delete
//   node reset-site.mjs --yes    # deletes it
//
// Refuses any site that is not a local preview (preview.mjs).

import { loadEnv } from './local.mjs';
import { isPreview, previewUrl } from './preview.mjs';
import { SiteCms } from './site-cms.mjs';

loadEnv();
const url = previewUrl();
if (!isPreview(url)) {
  console.error(`Refused: ${url} is not a preview site. This script only clears a local preview.`);
  process.exit(2);
}
const cms = new SiteCms({ url, user: process.env.SITE_PUBLISHER_USER || 'publisher', pass: process.env.SITE_PUBLISHER_PASS || '' });
if (!process.argv.includes('--yes')) {
  const counts = {};
  for (const type of ['home_page', 'solution', 'service', 'market', 'use_case', 'leader']) {
    counts[type] = (await cms.all(type)).length;
  }
  console.log(`${url} holds: ${Object.entries(counts).map(([t, n]) => `${n} ${t}`).join(', ')}.\nRun with --yes to delete them.`);
}
else {
  const deleted = await cms.clearHomePage();
  console.log(`Cleared the preview home page at ${url}: deleted ${Object.entries(deleted).map(([t, n]) => `${n} ${t}`).join(', ')}.`);
}
