#!/usr/bin/env node
// Part 1's test: what the CCR hands a model for the home page contains none
// of the design preview's wording and no link to the preview.
//
//   node check-no-preview.mjs            # summary
//   node check-no-preview.mjs --dump     # also writes logs/model-input.json
//
// It asks the CCR for everything the radiant-digital-home skill asks for
// (the context bundle for each recipe, the claims, the generation rules, the
// skills themselves), then compares every string with preview-copy.json:
// a short preview sentence must not appear as a whole value, and no four
// words in a row of a longer one may appear anywhere. Exits 1 on a match.

import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { CcrClient } from './ccr-client.mjs';
import { SCOPE, previewCorpus, recordNames, repeats } from './checks.mjs';
import { loadEnv, paths } from './local.mjs';

loadEnv();
const ASSEMBLY = 'home_page.radiant-digital';
const ccr = new CcrClient();
const preview = previewCorpus();
const HOST = 'radiant-site-two.vercel.app';

const input = {};
input.bundle = await ccr.tool('ccr_get_context_bundle', { assembly_key: ASSEMBLY, ...SCOPE });
const org = input.bundle.assembly.references.ref_org;
input.claims = await ccr.tool('ccr_list_claims', { subject_key: org, ...SCOPE });
input.rules = await ccr.tool('ccr_get_generation_rules', { scope_key: org, ...SCOPE });
input.skills = (await ccr.tool('ccr_list_skills', {})).skills;
input.skill_bodies = {};
for (const skill of input.skills.filter((s) => s.name.startsWith('radiant-digital-home'))) {
  input.skill_bodies[skill.name] = (await ccr.tool('ccr_get_skill', { name: skill.name })).skill;
  const recipe = input.skill_bodies[skill.name].render_recipe?.key;
  if (recipe && recipe !== input.bundle.generation.render_recipe?.key) {
    input[`bundle:${recipe}`] = await ccr.tool('ccr_get_context_bundle', { assembly_key: ASSEMBLY, recipe_key: recipe, ...SCOPE });
  }
}

// Every string the model could read, with where it sits.
const strings = [];
const walk = (value, path) => {
  if (typeof value === 'string') {
    strings.push({ path, value });
  }
  else if (Array.isArray(value)) {
    value.forEach((v, i) => walk(v, `${path}[${i}]`));
  }
  else if (value && typeof value === 'object') {
    for (const [k, v] of Object.entries(value)) {
      walk(k, `${path}.{key}`);
      walk(v, `${path}.${k}`);
    }
  }
};
walk(input, 'input');

const names = recordNames(input.bundle);
const hits = [];
for (const s of strings) {
  if (s.value.includes(HOST)) {
    hits.push(`${s.path} links to the preview: ${s.value.slice(0, 120)}`);
  }
  // A stable key reads like its title: compare it as words too.
  const text = s.path.endsWith('{key}') || /^[a-z_]+\.[a-z0-9-]+$/.test(s.value) ? s.value.replace(/^[a-z_]+\./, '').replace(/-/g, ' ') : s.value;
  const match = preview.find((sentence) => repeats(text, sentence, names));
  if (match) {
    hits.push(`${s.path} repeats the preview ("${match.slice(0, 60)}"): ${s.value.slice(0, 120)}`);
  }
}

const records = Object.values(input.bundle.records);
const byBundle = {};
for (const r of records) {
  byBundle[r.bundle] = (byBundle[r.bundle] || 0) + 1;
}
console.log(`Context bundle for ${ASSEMBLY} (${SCOPE.channel}, ${SCOPE.use}): ${records.length + 1} records, ${input.bundle.excluded.length} excluded.`);
console.table(byBundle);
if (input.bundle.excluded.length) {
  console.log('Excluded by the CCR:');
  input.bundle.excluded.forEach((e) => console.log(`  ${e.key} (${e.test}), referenced by ${e.referenced_by}`));
}
console.log(`Approved claims for this channel and use: ${input.claims.claims.length}.`);
console.log(`Recipes checked: ${[input.bundle.generation.render_recipe?.key, ...Object.keys(input).filter((k) => k.startsWith('bundle:')).map((k) => k.slice(7))].join(', ')}.`);
console.log(`Messages (stored wording) in the bundle: ${byBundle.f_message || 0}.`);
console.log(`\n${strings.length} strings compared with ${preview.length} preview sentences and the preview's address.`);
if (process.argv.includes('--dump')) {
  mkdirSync(paths.logs, { recursive: true });
  writeFileSync(join(paths.logs, 'model-input.json'), JSON.stringify(input, null, 2));
  console.log(`Wrote ${join(paths.logs, 'model-input.json')}`);
}
if (hits.length) {
  console.log(`\nFAILED: ${hits.length} matches.`);
  hits.forEach((h) => console.log(`  ${h}`));
  process.exit(1);
}
console.log('\nPASSED: nothing the CCR hands the model repeats the design preview or links to it.');
