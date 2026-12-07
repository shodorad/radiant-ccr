#!/usr/bin/env node
// Chain check, with no model. It does not write a home page.
//
// It starts both bridges the way Claude Desktop does (stdio), makes the calls
// the radiant-digital-home skill makes, and proves the publish server's
// checks are live: a stand-in page built from the bundle must pass, and the
// same page with one invented citation must be refused. Every generated
// field of the stand-in page reads "Chain check: <field>", so it can never be
// mistaken for page copy.
//
//   node rehearse.mjs                      # checks only; writes nothing
//   node rehearse.mjs --recipe render_recipe.radiant-digital-home-markets-first
//   node rehearse.mjs --publish            # ALSO publishes the stand-in page
//
// --publish replaces the page in the website CMS with the stand-in page and
// logs a rendition that names the model as "none (scripted chain check)".
// Use it only to test the write path, never before a review: it overwrites
// whatever Claude last published. This script was the cause of the confusion
// on 1 Dec 2026, when its output was shown as the generated page.

import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { recipeRules, recipeSectionOrder } from './checks.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const publish = process.argv.includes('--publish');
const recipeArg = process.argv.includes('--recipe') ? process.argv[process.argv.indexOf('--recipe') + 1] : null;
const ASSEMBLY = 'home_page.radiant-digital';
const SCOPE = { channel: 'corporate-website', use: 'public' };

async function connect(script, name) {
  const client = new Client({ name: `rehearsal-${name}`, version: '0.2.0' });
  await client.connect(new StdioClientTransport({ command: process.execPath, args: [join(here, script)], env: { ...process.env }, stderr: 'inherit' }));
  return client;
}
async function call(client, name, args = {}, allowError = false) {
  const result = await client.callTool({ name, arguments: args });
  const value = JSON.parse(result.content[0].text);
  if (result.isError && !allowError) {
    const error = new Error(`${name} failed: ${value.message || value.error || 'see details'}`);
    error.details = value;
    throw error;
  }
  return value;
}
const step = (n, text) => console.log(`\n${n}. ${text}`);
const unpublishable = (value) => /^\s*(PLACEHOLDER|\[MOCK\]|\[ASSUMED\])/i.test(value || '');

const ccr = await connect('ccr.mjs', 'ccr');
const site = await connect('site.mjs', 'site');
let failed = false;

try {
  step(1, 'Skills the CCR offers as prompts');
  const prompts = await ccr.listPrompts();
  console.log('   ' + prompts.prompts.map((p) => p.name).join(', '));

  step(2, `ccr_get_context_bundle ${ASSEMBLY} (${SCOPE.channel}, ${SCOPE.use})${recipeArg ? `, recipe ${recipeArg}` : ''}`);
  const bundle = await call(ccr, 'ccr_get_context_bundle', { assembly_key: ASSEMBLY, ...(recipeArg ? { recipe_key: recipeArg } : {}), ...SCOPE });
  const records = bundle.records;
  const refs = bundle.assembly.references;
  const recipe = bundle.generation.render_recipe;
  console.log(`   ${bundle.meta.record_count} records in ${bundle.meta.elapsed_ms} ms; ${bundle.excluded.length} excluded; ${Object.values(records).filter((r) => r.bundle === 'f_message').length} stored messages`);
  console.log(`   recipe ${recipe.key} version ${recipe.fields.recipe_version}, ${recipe.fields.sections.length} field rules`);

  step(3, 'ccr_list_claims organization.radiant-digital');
  const claims = await call(ccr, 'ccr_list_claims', { subject_key: refs.ref_org, ...SCOPE });
  console.log(`   ${(claims.claims || []).length} approved claims for this channel and use`);

  step(4, 'ccr_get_generation_rules organization.radiant-digital');
  const rules = await call(ccr, 'ccr_get_generation_rules', { scope_key: refs.ref_org, ...SCOPE });
  console.log(`   voice: ${rules.brand_voice?.title}; guardrails: ${rules.guardrails.length}`);

  step(5, 'site_get_home_page_model');
  const model = await call(site, 'site_get_home_page_model');
  console.log(`   limits: ${Object.entries(model.limits_in_characters).map(([k, v]) => `${k} ${v}`).join(', ')}`);

  step(6, 'Build a stand-in page from the bundle (no copy is written)');
  const fieldRules = recipeRules(recipe);
  const present = (keys) => [].concat(keys || []).filter((key) => records[key]);
  const source = (key) => (key === bundle.assembly.key ? { ccr_key: key, ccr_revision: bundle.assembly.revision_id } : { ccr_key: key, ccr_revision: records[key].revision_id });
  // A stand-in line cites one record of the first kind its recipe line allows.
  const stub = (field) => {
    const kinds = fieldRules.get(field)?.bundles || ['d_organization'];
    const key = kinds.includes('a_home_page') ? bundle.assembly.key : Object.keys(records).find((k) => kinds.includes(records[k].bundle)) || refs.ref_org;
    return { text: `Chain check: ${field}`, sources: [source(key)] };
  };
  const parents = present(refs.ref_markets_featured);
  const hq = present(refs.ref_locations)[0];
  const page = {
    ccr_key: bundle.assembly.key,
    ccr_revision: bundle.assembly.revision_id,
    recipe: { ccr_key: recipe.key, ccr_revision: recipe.revision_id },
    section_order: recipeSectionOrder(recipe),
    generated_by: { model: 'none (scripted chain check)' },
    meta_title: stub('meta_title'),
    meta_description: stub('meta_description'),
    eyebrow: stub('eyebrow'),
    headline: stub('headline'),
    summary_line: stub('summary_line'),
    solutions: {
      heading: stub('solutions.heading'),
      text: stub('solutions.text'),
      items: present(refs.ref_solutions).map((key) => {
        const placeholder = unpublishable(records[key].fields.definition);
        return { name: records[key].title, summary: placeholder ? '' : 'Chain check: summary', placeholder, ...source(key) };
      }),
    },
    enablers: { line: stub('enablers.line'), items: present(refs.ref_services).map((key) => ({ name: records[key].title, summary: 'Chain check: summary', ...source(key) })) },
    markets: {
      heading: stub('markets.heading'),
      text: stub('markets.text'),
      items: parents.map((key) => ({
        name: records[key].title, ...source(key),
        segments: present(refs.ref_sub_markets).filter((child) => records[child].references.ref_market === key).map((child) => ({ name: records[child].title, ...source(child) })),
      })),
    },
    use_cases: {
      heading: stub('use_cases.heading'),
      text: stub('use_cases.text'),
      items: present(refs.ref_use_cases).map((key) => {
        const market = records[[].concat(records[key].references.ref_markets || [])[0]];
        return { name: records[key].title, market: records[market?.references.ref_market]?.title || market?.title || '', summary: 'Chain check: summary', ...source(key) };
      }),
    },
    leadership: {
      heading: stub('leadership.heading'),
      text: stub('leadership.text'),
      groups: Object.fromEntries([['executive', refs.ref_executives], ['senior', refs.ref_senior_leaders], ['practice', refs.ref_practice_leaders]]
        .map(([group, keys]) => [group, present(keys).map((key) => ({ name: records[key].title, job_title: records[key].fields.job_title, ...source(key) }))])),
    },
    careers: { heading: stub('careers.heading'), text: stub('careers.text') },
    closing: stub('closing'),
    address: hq ? { text: [records[hq].fields.street_address, records[hq].fields.city, records[hq].fields.region].filter(Boolean).join(', '), sources: [source(hq)] } : undefined,
    omitted: [],
  };
  const excludedBy = (prefix) => bundle.excluded.filter((e) => e.referenced_by === ASSEMBLY && e.key.startsWith(prefix));
  if (!present(refs.ref_featured_claim).length) {
    const refused = excludedBy('claim.')[0];
    page.omitted.push({ section: 'stat', reason: refused ? `${refused.key} is excluded by the CCR (failed test: ${refused.test}).` : 'The assembly has no featured claim that passes for this channel and use.' });
  }
  if (!present(refs.ref_client_refs).length) {
    page.omitted.push({ section: 'clients', reason: 'The assembly has no client reference with logo display permission.' });
  }
  const segments = page.markets.items.reduce((n, m) => n + m.segments.length, 0);
  console.log(`   ${page.solutions.items.length} solutions, ${page.enablers.items.length} services, ${page.markets.items.length} markets with ${segments} sub-markets, ${page.use_cases.items.length} use cases, ${Object.values(page.leadership.groups).flat().length} leaders`);
  page.omitted.forEach((o) => console.log(`   left out: ${o.section}: ${o.reason}`));

  step(7, 'site_check_home_page: the stand-in page must pass');
  const good = await call(site, 'site_check_home_page', { page }, true);
  good.checks.forEach((c) => console.log(`   ${c.status.padEnd(12)} ${c.id}${c.guardrail ? ` (${c.guardrail})` : ''}`));
  if (good.status !== 'would_publish') {
    failed = true;
    console.log('   FAILED: the stand-in page was refused:');
    good.errors.forEach((e) => console.log(`     ${e}`));
  }

  step(8, 'site_check_home_page: the same page with wrong citations must be refused');
  const probes = [
    ['a record that is not in the CCR bundle', (p) => p.headline.sources.push({ ccr_key: 'message.home-headline', ccr_revision: 1 }), /not in the CCR's context bundle/],
    ['a stale revision', (p) => { p.eyebrow.sources[0].ccr_revision += 1000; }, /the CCR's current revision is/],
    ['a changed name', (p) => { p.enablers.items[0].name += ' Plus'; }, /Copy it exactly/],
    ['a statistic in running text', (p) => { p.headline.text = 'Chain check: 5x capacity'; }, /statistic in running text/],
    ['a line of the design preview', (p) => { p.closing.text = "Bring us the problem. We'll bring something that already runs."; }, /repeats wording from the design preview/],
  ];
  for (const [what, change, expected] of probes) {
    const bad = structuredClone(page);
    change(bad);
    const result = await call(site, 'site_check_home_page', { page: bad }, true);
    const ok = result.status === 'would_refuse' && result.errors.some((e) => expected.test(e));
    failed ||= !ok;
    console.log(`   ${ok ? 'refused ' : 'NOT REFUSED'}  ${what}${ok ? `: ${result.errors.find((e) => expected.test(e))}` : ''}`);
  }

  if (!publish) {
    console.log(`\n${failed ? 'CHAIN CHECK FAILED.' : 'Chain check passed.'} Nothing was written to the website CMS or the CCR.`);
  }
  else if (failed) {
    console.log('\nCHAIN CHECK FAILED. Nothing was published.');
  }
  else {
    step(9, 'site_publish_home_page (the stand-in page: this overwrites the published home page)');
    const published = await call(site, 'site_publish_home_page', { page });
    console.log(`   ${published.action}; nodes ${JSON.stringify(published.nodes)}; ${published.page_url}`);

    step(10, 'ccr_log_rendition');
    const rendition = await call(ccr, 'ccr_log_rendition', {
      assembly_key: ASSEMBLY,
      records_used: bundle.meta.records_used,
      skill_key: bundle.generation.skill.key,
      skill_version: bundle.generation.skill.version,
      recipe_key: recipe.key,
      recipe_version: recipe.fields.recipe_version,
      model: 'none (scripted chain check)',
      provider: 'demo-bridge/rehearse.mjs',
      prompt_hash: published.page_hash,
      output_location: published.page_url,
      guardrail_results: published.guardrail_results,
      ...SCOPE,
    });
    console.log(`   rendition ${rendition.rendition_id}, ${bundle.meta.records_used.length} record revisions logged`);

    step(11, 'site_get_home_page (read back)');
    const back = await call(site, 'site_get_home_page');
    console.log(`   "${back.page.headline}" published through ${back.page.published_by}`);
    console.log('\nThe website CMS now holds the stand-in page, not page copy. Run the skill in Claude Desktop to replace it.');
  }
}
catch (error) {
  failed = true;
  console.error(`\nStopped: ${error.message}`);
  if (error.details) {
    console.error(JSON.stringify(error.details, null, 2));
  }
}
finally {
  await ccr.close();
  await site.close();
  process.exitCode = failed ? 1 : 0;
}
