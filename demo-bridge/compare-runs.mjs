#!/usr/bin/env node
// Compares two published runs of the home page: what changed in the wording
// and what changed in the facts. Two runs of the same skill should differ in
// the first and agree on the second.
//
//   node compare-runs.mjs                         # the two newest runs
//   node compare-runs.mjs runs/<a>.json runs/<b>.json
//   node compare-runs.mjs --out compare.md

import { writeFileSync } from 'node:fs';
import { cell, pickRun, who } from './runs.mjs';
import { citations, generatedFields } from './site-cms.mjs';

const args = process.argv.slice(2);
const out = args.includes('--out') ? args[args.indexOf('--out') + 1] : null;
const files = args.filter((a) => a.endsWith('.json'));
const a = files.length === 2 ? pickRun(files[0]) : pickRun(null, 2);
const b = files.length === 2 ? pickRun(files[1]) : pickRun(null, 1);

// Generated text, by field.
const texts = (run) => new Map(generatedFields(run.page).map((f) => [f.group ? `${f.group}: ${f.sources[0].ccr_key}` : f.path, f]));
const ta = texts(a);
const tb = texts(b);
const fields = [...new Set([...ta.keys(), ...tb.keys()])];
const keys = (f) => (f ? f.sources.map((s) => s.ccr_key).sort().join(', ') : '');
let sameText = 0;
let sameSources = 0;
const rows = fields.map((field) => {
  const x = ta.get(field);
  const y = tb.get(field);
  const text = x?.text === y?.text;
  const sources = keys(x) === keys(y);
  sameText += text ? 1 : 0;
  sameSources += sources ? 1 : 0;
  return `| ${cell(field)} | ${cell(x?.text ?? '(absent)')} | ${cell(y?.text ?? '(absent)')} | ${text ? 'same' : 'differs'} | ${sources ? 'same records' : `A: ${keys(x)}<br>B: ${keys(y)}`} |`;
});

// Copied facts: every non-generated value on the page, flattened.
const facts = (run) => {
  const p = run.page;
  const out = [];
  const add = (label, value) => out.push(`${label}: ${value}`);
  (p.solutions?.items || []).forEach((x, i) => add(`solution ${i + 1}`, `${x.name}${x.placeholder ? ' (placeholder)' : ''}`));
  (p.enablers?.items || []).forEach((x, i) => add(`service ${i + 1}`, x.name));
  (p.markets?.items || []).forEach((m, i) => add(`market ${i + 1}`, `${m.name}: ${(m.segments || []).map((s) => s.name).join(', ')}`));
  (p.use_cases?.items || []).forEach((x, i) => add(`use case ${i + 1}`, `${x.name} [${x.market}]`));
  Object.entries(p.leadership?.groups || {}).forEach(([g, list]) => list.forEach((l, i) => add(`leader ${g} ${i + 1}`, `${l.name}, ${l.job_title}`)));
  add('address', p.address?.text || '');
  add('stat', p.stat ? `${p.stat.value} ${p.stat.label} | ${p.stat.qualifier} | ${p.stat.source_url}` : '(none)');
  add('clients', (p.clients || []).map((c) => c.name).join(', ') || '(none)');
  add('omitted', (p.omitted || []).map((o) => o.section).sort().join(', ') || '(none)');
  return out;
};
const fa = facts(a);
const fb = facts(b);
const factDiffs = [...new Set([...fa, ...fb])].filter((line) => !(fa.includes(line) && fb.includes(line)));
const revisions = (run) => new Map(citations(run.page).map((c) => [c.ccr_key, c.ccr_revision]));
const ra = revisions(a);
const rb = revisions(b);
const moved = [...rb.keys()].filter((k) => ra.has(k) && ra.get(k) !== rb.get(k));
const added = [...rb.keys()].filter((k) => !ra.has(k));
const dropped = [...ra.keys()].filter((k) => !rb.has(k));

const md = [
  '# Two runs of the radiant.digital home page',
  '',
  `| | Run A | Run B |`,
  '|---|---|---|',
  `| Published | ${a.published_at} | ${b.published_at} |`,
  `| Through | ${who(a)} | ${who(b)} |`,
  `| Model, as reported | ${a.page.generated_by?.model || 'not reported'} | ${b.page.generated_by?.model || 'not reported'} |`,
  `| Recipe | ${a.page.recipe.ccr_key} r${a.page.recipe.ccr_revision} | ${b.page.recipe.ccr_key} r${b.page.recipe.ccr_revision} |`,
  `| Section order | ${(a.page.section_order || []).join(', ')} | ${(b.page.section_order || []).join(', ')} |`,
  '',
  '## Result',
  '',
  `- **Wording:** ${fields.length - sameText} of ${fields.length} generated texts differ between the runs.`,
  `- **Facts:** ${factDiffs.length === 0 ? `all ${fa.length} copied values (names, job titles, segments, order, address, statistic, omissions) are identical.` : `${factDiffs.length} copied values differ (listed below).`}`,
  `- **Records:** ${sameSources} of ${fields.length} generated texts cite the same set of records. ${moved.length} cited records changed revision between the runs; ${added.length} are cited only in B; ${dropped.length} only in A.`,
  '',
  ...(factDiffs.length ? ['## Copied values that differ', '', ...factDiffs.map((line) => `- ${fa.includes(line) ? 'A only' : 'B only'}: ${line}`), ''] : []),
  ...(moved.length ? ['## Records that changed in the CCR between the runs', '', ...moved.map((k) => `- \`${k}\`: r${ra.get(k)} in A, r${rb.get(k)} in B`), ''] : []),
  ...(added.length ? ['## Records cited only in B', '', ...added.map((k) => `- \`${k}\` r${rb.get(k)}`), ''] : []),
  ...(dropped.length ? ['## Records cited only in A', '', ...dropped.map((k) => `- \`${k}\` r${ra.get(k)}`), ''] : []),
  '## Generated text, field by field',
  '',
  '| Field | Run A | Run B | Wording | Records |',
  '|---|---|---|---|---|',
  ...rows,
  '',
].join('\n');

if (out) {
  writeFileSync(out, md);
  console.log(`Wrote ${out}. Wording differs in ${fields.length - sameText} of ${fields.length} generated texts; ${factDiffs.length} copied values differ.`);
}
else {
  console.log(md);
}
