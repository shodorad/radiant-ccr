#!/usr/bin/env node
// One action: spec + CCR facts -> a generated, checked, rendered page.
//
//   npm run generate-page -- home              # generate, check, publish to the preview site
//   node generate-page.mjs home --no-publish   # generate and check only
//   node generate-page.mjs home --no-judge     # skip the second-model fact check (not for the demo)
//
// Steps, each printed as it runs:
//  1. Load the spec (specs/<page>.md).
//  2. Pull the facts through the CCR MCP (ccr_get_context_bundle: the
//     assembly with every reference resolved two levels deep, the recipe, the
//     brand voice and the guardrails, filtered by governance), and the page
//     model through the site MCP (site_get_home_page_model).
//  3. Generate the page with a model that sees only those inputs (writer.mjs).
//  4. Check it here (trace-check.mjs): every sentence traced to a CCR record
//     and field, no unsourced claim, the spec's rules. Then a second model
//     checks each factual sentence against the values it cites.
//  5. site_check_home_page: the publish server's own checks against the CCR.
//     Steps 3 to 5 repeat up to three times, the writer seeing the problems.
//     If any remain the run fails and nothing is published.
//  6. Publish to the preview site only (site_publish_home_page), log the
//     rendition in the CCR (ccr_log_rendition), and write the page, the
//     traceability map and the gaps to generated/<page>/<time>/.

import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { HERE, loadEnv } from './local.mjs';
import { isPreview, previewUrl } from './preview.mjs';
import { allowedKeys, parseSpec } from './spec.mjs';
import { coverage, verifyPage } from './trace-check.mjs';
import { judge, write } from './writer.mjs';

loadEnv();
const argv = process.argv.slice(2);
const name = argv.find((a) => !a.startsWith('--')) || 'home';
const publish = !argv.includes('--no-publish');
const useJudge = !argv.includes('--no-judge');
const attempts = Number((argv.find((a) => a.startsWith('--attempts=')) || '').split('=')[1] || 3);
const started = Date.now();
const stamp = new Date().toISOString().replace(/[:.]/g, '-');
const outDir = join(HERE, 'generated', name, stamp);
const say = (line) => console.log(`[${((Date.now() - started) / 1000).toFixed(0).padStart(3)}s] ${line}`);
const fail = (message, extra = {}) => {
  finish({ status: 'failed', message, ...extra });
  console.error(`\nFAILED: ${message}`);
  process.exit(1);
};

const run = { page: name, started_at: new Date().toISOString(), publish_target: previewUrl(), attempts: [] };

function finish(result) {
  mkdirSync(outDir, { recursive: true });
  Object.assign(run, result, { finished_at: new Date().toISOString(), seconds: Math.round((Date.now() - started) / 1000) });
  writeFileSync(join(outDir, 'run.json'), JSON.stringify(run, null, 2));
  if (run.final?.page) {
    writeFileSync(join(outDir, 'page.json'), JSON.stringify(run.final.page, null, 2));
  }
  if (run.final?.claims) {
    writeFileSync(join(outDir, 'traceability.json'), JSON.stringify({ page: name, generated_at: run.finished_at, model: run.final.model, coverage: run.final.coverage, claims: run.final.claims }, null, 2));
    writeFileSync(join(outDir, 'traceability.md'), traceabilityMarkdown(run));
  }
  writeFileSync(join(outDir, 'report.md'), reportMarkdown(run));
}

// ------------------------------------------------------------------ 1. spec
const specFile = join(HERE, '..', 'specs', `${name}.md`);
let spec;
try {
  spec = parseSpec(readFileSync(specFile, 'utf8'), name);
}
catch (e) {
  fail(`Could not read the spec ${specFile}: ${e.message}`);
}
run.spec = { file: `specs/${name}.md`, version: spec.version, sections: spec.sections.length, sha256: createHash('sha256').update(spec.markdown).digest('hex').slice(0, 16) };
say(`1. Spec loaded: specs/${name}.md v${spec.version}, ${spec.sections.length} sections, ${spec.rules.length} messaging rules, ${spec.banned.length} banned phrases.`);
if (spec.settings.assembly !== 'home_page.radiant-digital') {
  fail('Only the home page has a page model and publish tools in the site MCP today.');
}
if (publish && !isPreview(previewUrl())) {
  fail(`${previewUrl()} is not a preview site. This command publishes to preview only.`);
}

// --------------------------------------------------------- 2. facts, model
const connect = async (script) => {
  const client = new Client({ name: 'generate-page', version: '0.3.0' });
  await client.connect(new StdioClientTransport({ command: process.execPath, args: [join(HERE, script)], env: { ...process.env }, stderr: 'ignore' }));
  return client;
};
const call = async (client, tool, args = {}) => {
  const result = await client.callTool({ name: tool, arguments: args });
  return { value: JSON.parse(result.content.map((c) => c.text).join('')), isError: Boolean(result.isError) };
};
const ccr = await connect('ccr.mjs');
const site = await connect('site.mjs');
try {
  const scope = { channel: spec.settings.channel, use: spec.settings.use };
  const { value: bundle, isError } = await call(ccr, 'ccr_get_context_bundle', { assembly_key: spec.settings.assembly, recipe_key: spec.settings.recipe, ...scope });
  if (isError || bundle.status !== 'ok') {
    fail(`The CCR refused the context bundle: ${bundle.message || bundle.error}`);
  }
  const { value: pageModel } = await call(site, 'site_get_home_page_model');
  const recipe = bundle.generation?.render_recipe;
  run.inputs = {
    assembly: { key: bundle.assembly.key, revision: bundle.assembly.revision_id },
    recipe: { key: recipe?.key, revision: recipe?.revision_id, version: recipe?.fields?.recipe_version },
    records: Object.keys(bundle.records).length,
    excluded: bundle.excluded,
    records_used: bundle.meta?.records_used || [],
  };
  say(`2. Facts pulled through the CCR MCP: ${bundle.assembly.key} rev ${bundle.assembly.revision_id}, ${Object.keys(bundle.records).length} records resolved, ${bundle.excluded.length} withheld by governance, recipe ${recipe?.key} v${recipe?.fields?.recipe_version}. Page model from the site MCP.`);

  // Slots the spec allows to be empty, whose records the CCR does not supply.
  const allowed = allowedKeys(spec, bundle);
  const excluded = new Map(bundle.excluded.map((e) => [e.key, e.test]));
  const plannedGaps = [];
  for (const s of spec.sections.filter((x) => x.gap_allowed)) {
    const refs = s.draws_on.flatMap((d) => [].concat(bundle.assembly.references?.[d.split(' ')[0]] || []));
    const missing = refs.filter((k) => !bundle.records[k]);
    if (refs.length && !missing.length) {
      continue;
    }
    // A reference the governance filter removed does not show on the
    // assembly, so name the withheld records of the kind this slot needs.
    const kinds = { stat: ['f_claim', 'f_metric'], clients: ['f_client_reference', 'd_client'] }[s.slot.split('.')[0]] || [];
    const withheld = bundle.excluded.filter((e) => kinds.includes(e.bundle) || kinds.some((k) => e.key.startsWith(`${k.slice(2)}.`)));
    const reason = missing.length
      ? missing.map((k) => `${k} is withheld by the CCR (failed test: ${excluded.get(k) || 'not in bundle'})`).join('; ')
      : withheld.length
        ? `no approved record: ${withheld.map((e) => `${e.key} is withheld (failed test: ${e.test})`).join('; ')}`
        : `the CCR holds no approved ${kinds.join(' or ') || s.draws_on.join(', ')} for this page`;
    plannedGaps.push({ section: s.slot.split('.')[0], reason });
  }
  plannedGaps.forEach((g) => say(`   gap: ${g.section}: ${g.reason}`));

  // ------------------------------------------------- 3 to 5. write, check
  let feedback = [];
  let previous = null;
  let final = null;
  for (let attempt = 1; attempt <= attempts; attempt++) {
    say(`3. Writing (attempt ${attempt} of ${attempts})${feedback.length ? `, with ${feedback.length} problems from the last attempt` : ''}...`);
    const w = await write({ spec, pageModel, bundle, allowed, gaps: plannedGaps, feedback, previous });
    const record = { attempt, model: w.model, usage: w.usage, cost_usd: w.cost_usd, seconds: Math.round(w.ms / 1000) };
    run.attempts.push(record);
    if (w.error || !w.page) {
      record.problems = [w.error || 'The writer returned no page.'];
      feedback = record.problems;
      say(`   ${record.problems[0]}`);
      continue;
    }
    w.page.generated_by = { model: w.model, client: 'generate-page' };
    say(`   written by ${w.model} in ${record.seconds}s.`);

    const checked = verifyPage({ page: w.page, trace: w.trace, bundle, spec, allowed });
    let problems = checked.errors;
    say(`4. Trace and spec checks: ${checked.claims.filter((c) => c.kind === 'factual').length} factual sentences, ${problems.length} problems.`);
    if (!problems.length && useJudge) {
      const j = await judge(checked.claims);
      record.judge = { model: j.model, cost_usd: j.cost_usd, verdicts: j.verdicts };
      const unsupported = j.verdicts.filter((v) => !v.supported).map((v) => `${v.path}: "${v.sentence}" is not supported by the values it cites${v.unsupported ? ` ("${v.unsupported}")` : ''}. Say only what they state, or cite the record that states it.`);
      const missed = (j.missing || []).map((m) => `${m.path}: "${m.sentence}" was not checked by the judge.`);
      problems = [...unsupported, ...missed];
      say(`   fact judge (${j.model}): ${j.verdicts.length - unsupported.length} of ${j.verdicts.length} factual sentences supported by the values they cite.`);
    }
    let siteCheck = null;
    if (!problems.length) {
      const { value } = await call(site, 'site_check_home_page', { page: w.page });
      siteCheck = value;
      record.site_check = { status: value.status, checks: value.checks?.map((c) => `${c.id}: ${c.status}`) };
      problems = value.status === 'would_publish' ? [] : (value.errors || ['site_check_home_page refused the page.']);
      say(`5. site_check_home_page: ${value.status}${problems.length ? `, ${problems.length} problems` : ` (${value.checks.filter((c) => c.status === 'passed').length} checks passed, ${value.checks.filter((c) => c.status !== 'passed').length} not applicable or for review)`}.`);
    }
    record.problems = problems;
    if (!problems.length) {
      final = { page: w.page, trace: w.trace, claims: checked.claims, gaps: checked.gaps, coverage: coverage(checked.claims), model: w.model, site_check: siteCheck, judge: record.judge };
      break;
    }
    problems.slice(0, 8).forEach((p) => say(`   - ${p}`));
    if (problems.length > 8) {
      say(`   ... and ${problems.length - 8} more.`);
    }
    feedback = problems;
    previous = { page: w.page, trace: w.trace };
  }
  if (!final) {
    fail(`The page did not pass its checks in ${attempts} attempts. Nothing was published. Problems are in ${outDir}/run.json.`);
  }
  run.final = final;
  const cov = final.coverage;
  say(`   traceability: ${cov.factual_traced} of ${cov.factual_sentences} factual sentences traced to CCR records, ${cov.copied_values} copied values, ${cov.non_factual_sentences} non-factual sentences, 0 unsourced claims.`);

  // ------------------------------------------------------------ 6. publish
  if (!publish) {
    finish({ status: 'checked', message: 'Generated and checked; not published (--no-publish).' });
    say(`Done. Not published. Output: ${outDir}`);
    process.exit(0);
  }
  const { value: published, isError: refused } = await call(site, 'site_publish_home_page', { page: final.page });
  if (refused || published.status !== 'published') {
    fail(`site_publish_home_page refused the page: ${(published.errors || [published.message]).join(' ')}`);
  }
  run.published = { page_url: published.page_url, review_url: published.review_url, cms_url: published.cms_url, action: published.action, nodes: published.nodes, guardrail_results: published.guardrail_results };
  say(`6. Published to the preview site: ${published.page_url} (review notes: ${published.review_url}).`);
  const { value: rendition } = await call(ccr, 'ccr_log_rendition', {
    assembly_key: bundle.assembly.key,
    records_used: bundle.meta.records_used,
    skill_version: `generate-page ${spec.name} spec ${spec.version}`,
    recipe_key: recipe?.key,
    recipe_version: recipe?.fields?.recipe_version,
    model: final.model,
    provider: 'anthropic (claude -p, no tools)',
    prompt_hash: published.page_hash,
    output_location: published.page_url,
    guardrail_results: published.guardrail_results,
    ...scope,
  });
  run.rendition = rendition;
  say(`   rendition logged in the CCR: ${rendition.status === 'ok' ? `#${rendition.rendition_id}` : rendition.errors?.join(' ')}`);
  finish({ status: 'published', message: 'Generated, checked and published to the preview site.' });
  say(`Done. Page, traceability map and gaps: ${outDir}`);
}
finally {
  await ccr.close().catch(() => {});
  await site.close().catch(() => {});
}

// ---------------------------------------------------------------- reports
function traceabilityMarkdown(r) {
  const f = r.final;
  const cov = f.coverage;
  const cell = (v) => String(v ?? '').replace(/\|/g, '\\|').replace(/\n/g, ' ');
  const lines = [
    `# Traceability map: ${r.page} page`,
    '',
    `Generated ${r.finished_at} by ${f.model}, from ${r.inputs.assembly.key} rev ${r.inputs.assembly.revision} and ${r.inputs.recipe.key} v${r.inputs.recipe.version}, spec ${r.spec.file} v${r.spec.version}.`,
    '',
    `**${cov.factual_traced} of ${cov.factual_sentences} factual sentences trace to a CCR record and field. ${cov.copied_values} copied values trace to their record. ${cov.non_factual_sentences} sentences state no fact. Unsourced claims: 0.** ${cov.records_cited} CCR records are cited.`,
    '',
    '## Written sentences',
    '',
    '| Field | Sentence | CCR record (revision) | Field | Value it states |',
    '|---|---|---|---|---|',
  ];
  for (const c of f.claims.filter((x) => x.kind !== 'copied')) {
    if (!c.sources.length) {
      lines.push(`| ${c.path} | ${cell(c.sentence)} | (no fact: ${c.kind}) | | |`);
    }
    c.sources.forEach((s, i) => lines.push(`| ${i ? '' : c.path} | ${i ? '' : cell(c.sentence)} | ${s.ccr_key} (${s.ccr_revision}) | ${s.field} | ${cell(String(s.value).slice(0, 160))} |`));
  }
  lines.push('', '## Copied values', '', '| Field | Value | CCR record (revision) |', '|---|---|---|');
  for (const c of f.claims.filter((x) => x.kind === 'copied')) {
    lines.push(`| ${c.path} | ${cell(c.sentence)} | ${c.sources[0]?.ccr_key} (${c.sources[0]?.ccr_revision}) |`);
  }
  if (f.gaps.length) {
    lines.push('', '## Gaps (sections the CCR cannot fill yet)', '');
    f.gaps.forEach((g) => lines.push(`- **${g.slot}**: ${g.reason}`));
  }
  return lines.join('\n') + '\n';
}

function reportMarkdown(r) {
  const lines = [`# generate-page ${r.page}: ${r.status}`, '', r.message || '', ''];
  if (r.inputs) {
    lines.push(`- Inputs: ${r.inputs.assembly.key} rev ${r.inputs.assembly.revision}; ${r.inputs.recipe.key} v${r.inputs.recipe.version} rev ${r.inputs.recipe.revision}; ${r.inputs.records} records; spec ${r.spec.file} v${r.spec.version}.`);
    lines.push(`- Withheld by the CCR: ${r.inputs.excluded.map((e) => `${e.key} (${e.test})`).join(', ') || 'none'}.`);
  }
  r.attempts.forEach((a) => lines.push(`- Attempt ${a.attempt}: ${a.model}, ${a.seconds}s, ${a.problems?.length ? `${a.problems.length} problems` : 'passed'}${a.judge ? `; judge ${a.judge.model}` : ''}.`));
  if (r.final) {
    lines.push(`- Coverage: ${JSON.stringify(r.final.coverage)}.`);
    lines.push(`- Gaps: ${r.final.gaps.map((g) => g.slot).join(', ') || 'none'}.`);
  }
  if (r.published) {
    lines.push(`- Published to ${r.published.page_url} (${r.published.action}); rendition ${r.rendition?.rendition_id ?? 'not logged'}.`);
    lines.push(`- Guardrails: ${Object.entries(r.published.guardrail_results || {}).map(([k, v]) => `${k} ${v}`).join('; ')}.`);
  }
  return lines.join('\n') + '\n';
}
