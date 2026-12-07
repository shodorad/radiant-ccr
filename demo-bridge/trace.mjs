#!/usr/bin/env node
// The trace table for a published home page: for every line, the text, the
// CCR records and revisions it was written from, and the recipe rule that
// applied. Answers "how did this get here?" for any field.
//
//   node trace.mjs                 # the newest published run, to stdout
//   node trace.mjs --out trace.md  # write it to a file
//   node trace.mjs runs/<file>     # a named run
//
// The page and its citations come from the run archive (what the publish
// server accepted). The rules come from the CCR's render recipe, read now.

import { writeFileSync } from 'node:fs';
import { CcrClient } from './ccr-client.mjs';
import { SCOPE, recipeRules } from './checks.mjs';
import { loadEnv } from './local.mjs';
import { cell, pickRun, who } from './runs.mjs';
import { generatedFields } from './site-cms.mjs';

loadEnv();
const args = process.argv.slice(2);
const out = args.includes('--out') ? args[args.indexOf('--out') + 1] : null;
const run = pickRun(args.find((a) => a.endsWith('.json') && a !== out));
const page = run.page;

const ccr = new CcrClient();
const bundle = await ccr.tool('ccr_get_context_bundle', { assembly_key: page.ccr_key, recipe_key: page.recipe.ccr_key, ...SCOPE });
const recipe = bundle.generation.render_recipe;
const rules = recipeRules(recipe);
const title = (key) => (key === bundle.assembly.key ? bundle.assembly.title : bundle.records[key]?.title) || '';
const now = (key) => (key === bundle.assembly.key ? bundle.assembly.revision_id : bundle.records[key]?.revision_id);
const cite = (sources) => sources.map((s) => {
  const current = now(s.ccr_key);
  const moved = current && current !== s.ccr_revision ? ` (now ${current})` : '';
  return `\`${s.ccr_key}\` r${s.ccr_revision}${moved}`;
}).join('<br>');

const rows = [];
const row = (field, text, how, sources, ruleKey) => rows.push(`| ${cell(field)} | ${cell(text)} | ${how} | ${cite(sources)} | ${cell(rules.get(ruleKey)?.what || '')} |`);
const own = (item) => [{ ccr_key: item.ccr_key, ccr_revision: item.ccr_revision }];

for (const field of generatedFields(page).filter((f) => !f.group)) {
  row(field.path, field.text, 'generated', field.sources, field.path);
}
if (page.stat) {
  row('stat', `${page.stat.value} ${page.stat.label} (${page.stat.qualifier}) ${page.stat.source_url}`, 'copied', own(page.stat), 'stat');
}
(page.clients || []).forEach((c) => row(`client: ${c.name}`, c.name, 'copied', own(c), 'clients'));
(page.solutions?.items || []).forEach((x) => row(`solution: ${x.name}`, x.placeholder ? '(placeholder: name only)' : x.summary, 'name copied, summary generated', [...own(x), ...(x.sources || [])], 'solutions.items'));
(page.enablers?.items || []).forEach((x) => row(`service: ${x.name}`, x.summary, 'name copied, summary generated', [...own(x), ...(x.sources || [])], 'enablers.items'));
(page.markets?.items || []).forEach((m) => {
  row(`market: ${m.name}`, m.name, 'copied', own(m), 'markets.items');
  (m.segments || []).forEach((s) => row(`segment: ${m.name} / ${s.name}`, s.name, 'copied', own(s), 'markets.items'));
});
(page.use_cases?.items || []).forEach((x) => row(`use case: ${x.name}`, `[${x.market}] ${x.summary}`, 'name and market copied, summary generated', [...own(x), ...(x.sources || [])], 'use_cases.items'));
for (const [group, leaders] of Object.entries(page.leadership?.groups || {})) {
  leaders.forEach((l) => row(`leader (${group}): ${l.name}`, l.job_title, 'copied', own(l), 'leadership.groups'));
}
if (page.address) {
  row('address', page.address.text, 'copied', page.address.sources, 'address');
}

const md = [
  '# Trace: radiant.digital home page',
  '',
  `Published ${run.published_at} through **${who(run)}**. Model, as it reported itself: ${page.generated_by?.model || 'not reported'}.`,
  `Assembly \`${page.ccr_key}\` r${page.ccr_revision}${bundle.assembly.revision_id !== page.ccr_revision ? ` (now ${bundle.assembly.revision_id})` : ''}. Recipe \`${page.recipe.ccr_key}\` r${page.recipe.ccr_revision}${recipe.revision_id !== page.recipe.ccr_revision ? ` (now r${recipe.revision_id}, version ${recipe.fields.recipe_version}: the rules shown below are the current ones)` : ` (version ${recipe.fields.recipe_version})`}. Section order: ${(page.section_order || []).join(', ')}.`,
  `Page hash \`${run.page_hash}\`.`,
  '',
  '## Checks the publish server ran against the CCR',
  '',
  '| Check | Guardrail | Result | What was checked |',
  '|---|---|---|---|',
  ...run.checks.map((c) => `| ${c.id} | ${c.guardrail || ''} | ${c.status} | ${cell(c.detail)} |`),
  '',
  '## Every line',
  '',
  'A revision followed by "(now N)" means the record has changed in the CCR since this page was published.',
  '',
  '| Field | Text on the page | How | CCR records and revisions | Recipe rule |',
  '|---|---|---|---|---|',
  ...rows,
  '',
  '## Left out',
  '',
  ...(page.omitted || []).map((o) => `- \`${o.section}\`: ${o.reason}`),
  ...(page.notes ? ['', '## Notes from the model', '', page.notes] : []),
  '',
].join('\n');

if (out) {
  writeFileSync(out, md);
  console.log(`Wrote ${out}: ${rows.length} lines traced, ${[...new Set(md.match(/`[a-z_]+\.[a-z0-9-]+` r\d+/g))].length} record revisions cited.`);
}
else {
  console.log(md);
}
