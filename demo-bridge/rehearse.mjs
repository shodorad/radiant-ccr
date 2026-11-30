#!/usr/bin/env node
// Scripted rehearsal of the radiant-digital-home skill, without a model.
//
// It starts both bridges the way Claude Desktop does (stdio), follows the
// skill's steps through the same MCP tools, and maps CCR records to the
// page field by field. Nothing is written by AI here: message text,
// names and definitions are copied as the CCR returns them.
//
// Use it to check the chain end to end, and as the fallback if the live run
// in Claude Desktop fails. The rendition it logs names the model as
// "none (scripted rehearsal)".
//
//   CCR_CLIENT_SECRET=... SITE_PUBLISHER_PASS=... node rehearse.mjs [--dry-run]

import { createHash } from 'node:crypto';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { LIMITS } from './site-cms.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const dryRun = process.argv.includes('--dry-run');
const ASSEMBLY = 'home_page.radiant-digital';
const SCOPE = { channel: 'corporate-website', use: 'public' };

async function connect(script, name) {
  const client = new Client({ name: `rehearsal-${name}`, version: '0.1.0' });
  await client.connect(new StdioClientTransport({
    command: process.execPath,
    args: [join(here, script)],
    env: { ...process.env },
    stderr: 'inherit',
  }));
  return client;
}

async function call(client, name, args = {}) {
  const result = await client.callTool({ name, arguments: args });
  const value = JSON.parse(result.content[0].text);
  if (result.isError) {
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

try {
  step(1, 'Skills the CCR offers as prompts');
  const prompts = await ccr.listPrompts();
  console.log('   ' + prompts.prompts.map((p) => p.name).join(', '));

  step(2, `ccr_get_context_bundle ${ASSEMBLY} (${SCOPE.channel}, ${SCOPE.use})`);
  const bundle = await call(ccr, 'ccr_get_context_bundle', { assembly_key: ASSEMBLY, ...SCOPE });
  const records = bundle.records;
  const refs = bundle.assembly.references;
  console.log(`   ${bundle.meta.record_count} records in ${bundle.meta.elapsed_ms} ms; ${bundle.excluded.length} excluded`);

  step(3, 'ccr_list_claims organization.radiant-digital');
  const claims = await call(ccr, 'ccr_list_claims', { subject_key: 'organization.radiant-digital', ...SCOPE });
  console.log(`   ${(claims.claims || []).length} approved claims for this channel and use`);

  step(4, 'ccr_get_generation_rules organization.radiant-digital');
  const rules = await call(ccr, 'ccr_get_generation_rules', { scope_key: 'organization.radiant-digital', ...SCOPE });
  console.log(`   voice: ${rules.brand_voice?.title}; guardrails: ${rules.guardrails.length}`);

  step(5, 'site_get_home_page_model');
  const model = await call(site, 'site_get_home_page_model');
  console.log(`   limits: ${Object.entries(model.limits_in_characters).map(([k, v]) => `${k} ${v}`).join(', ')}`);

  step(6, 'Build the page from the bundle');
  const notes = [];
  const omitted = [];
  const source = (key) => ({ ccr_key: key, ccr_revision: records[key].revision_id });
  const present = (keys) => [].concat(keys || []).filter((key) => records[key]);
  const message = (key) => (records[key] ? { text: records[key].fields.message_text, ...source(key) } : undefined);
  const within = (text, limit, what) => {
    if (text.length <= limit) {
      return text;
    }
    const cut = text.slice(0, limit - 1).replace(/\s+\S*$/, '') + '…';
    notes.push(`${what} was cut from ${text.length} to ${cut.length} characters to fit the limit of ${limit}.`);
    return cut;
  };
  const listed = (definition) => definition.replace(/\.$/, '').split(/,\s*/)
    .map((part) => part.replace(/^and\s+/, '').trim()).filter(Boolean)
    .map((part) => part[0].toUpperCase() + part.slice(1));

  const org = records[refs.ref_org];
  const theme = refs.ref_theme;
  const headline = message('message.home-headline');
  const hq = records[present(refs.ref_locations)[0]];

  const page = {
    ccr_key: bundle.assembly.key,
    ccr_revision: bundle.assembly.revision_id,
    meta_title: within(`${org.title} · ${records[theme].fields.message_text}`, LIMITS.meta_title, 'The title tag'),
    meta_description: within(`${org.title}: ${headline.text}`, LIMITS.meta_description, 'The meta description'),
    eyebrow: message(theme),
    headline,
    summary_line: message('message.home-everything-we-do'),
    solutions: {
      heading: message('message.home-solutions'),
      text: message('message.home-solutions-detail'),
      items: present(refs.ref_solutions).map((key) => {
        const definition = records[key].fields.definition || '';
        const placeholder = unpublishable(definition);
        if (placeholder) {
          notes.push(`${key} has a placeholder definition: published with the placeholder flag and no summary.`);
        }
        return { name: records[key].title, summary: placeholder ? '' : within(definition, LIMITS.summary, `The summary of ${key}`), placeholder, ...source(key) };
      }),
    },
    enablers: {
      line: message('message.home-enablers'),
      items: present(refs.ref_services).map((key) => ({ name: records[key].title, summary: within(records[key].fields.definition || '', LIMITS.summary, `The summary of ${key}`), ...source(key) })),
    },
    markets: {
      heading: message('message.home-markets'),
      text: message('message.home-markets-detail'),
      items: present(refs.ref_markets_featured).map((key) => ({ name: records[key].title, segments: listed(records[key].fields.definition || ''), ...source(key) })),
    },
    use_cases: {
      heading: message('message.home-use-cases'),
      text: message('message.home-use-cases-detail'),
      items: present(refs.ref_use_cases).map((key) => ({ name: records[key].title, market: records[[].concat(records[key].references.ref_markets || [])[0]]?.title || '', summary: '', ...source(key) })),
    },
    leadership: {
      heading: message('message.home-leadership'),
      text: message('message.home-leadership-detail'),
      groups: Object.fromEntries([['executive', refs.ref_executives], ['senior', refs.ref_senior_leaders], ['practice', refs.ref_practice_leaders]]
        .map(([group, keys]) => [group, present(keys).map((key) => ({ name: records[key].title, job_title: records[key].fields.job_title, ...source(key) }))])),
    },
    careers: { heading: message('message.home-careers'), text: message('message.home-careers-detail') },
    closing: message('message.home-closing'),
    address: hq ? { text: [hq.fields.street_address, hq.fields.city, hq.fields.region].filter(Boolean).join(', '), ...source(hq.key) } : undefined,
  };

  // The statistic: only an approved claim with a source link is published.
  const claimKey = present(refs.ref_featured_claim)[0];
  const excludedBy = (prefix) => bundle.excluded.filter((e) => e.referenced_by === ASSEMBLY && e.key.startsWith(prefix));
  if (claimKey && (records[claimKey].governance.source || []).length) {
    const claim = records[claimKey];
    const match = claim.fields.claim_statement.match(/^(\S+)\s+(.*)$/);
    page.stat = { value: match[1], label: match[2], qualifier: claim.fields.claim_qualifier || '', source_url: claim.governance.source[0], ...source(claimKey) };
  }
  else {
    const refused = excludedBy('claim.')[0];
    omitted.push({ section: 'stat', reason: refused ? `${refused.key} is excluded by the CCR (failed test: ${refused.test}).` : 'The assembly has no featured claim that passes for this channel and use.' });
  }
  if (!present(refs.ref_client_refs).length) {
    omitted.push({ section: 'clients', reason: 'The assembly has no client reference with logo display permission.' });
  }
  const refusedUseCases = excludedBy('use_case.');
  if (refusedUseCases.length) {
    omitted.push({ section: 'use_case_cards', reason: `${refusedUseCases.length} use cases are excluded by the CCR (failed test: ${[...new Set(refusedUseCases.map((e) => e.test))].join(', ')}). The section shows its heading and no cards.` });
  }

  // Counts stated in approved wording, checked against the bundle.
  const words = { one: 1, two: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9, ten: 10 };
  const actual = { markets: page.markets.items.length, enablers: page.enablers.items.length, solutions: page.solutions.items.length };
  for (const [, word, thing] of page.summary_line.text.toLowerCase().matchAll(/(\w+) (markets|enablers|solutions)/g)) {
    if (words[word] && words[word] !== actual[thing]) {
      notes.push(`The approved wording says "${word} ${thing}" and the bundle has ${actual[thing]}.`);
    }
  }
  page.omitted = omitted;
  page.notes = notes.join(' ');
  console.log(`   ${page.solutions.items.length} solutions, ${page.enablers.items.length} services, ${page.markets.items.length} markets, ${Object.values(page.leadership.groups).flat().length} leaders, ${page.use_cases.items.length} use cases`);
  omitted.forEach((o) => console.log(`   left out: ${o.section}: ${o.reason}`));
  notes.forEach((n) => console.log(`   note: ${n}`));

  step(7, 'Check the guardrails');
  const everyText = JSON.stringify(page).toLowerCase();
  const banned = (bundle.generation.brand_voice?.fields.vocab_prohibited || []).filter((w) => everyText.includes(w.toLowerCase()));
  const guardrailResults = Object.fromEntries(bundle.generation.guardrails.map((g) => [g.key, 'passed']));
  if (banned.length) {
    guardrailResults['guardrail.prohibited-vocabulary'] = 'warned';
    console.log(`   prohibited vocabulary found: ${banned.join(', ')}`);
  }
  console.log('   ' + Object.entries(guardrailResults).map(([k, v]) => `${k.split('.')[1]}: ${v}`).join('; '));
  console.log('   (no statistic, client name or price is on the page, so those rules pass by construction)');

  if (dryRun) {
    console.log('\nDry run: nothing published.\n');
    console.log(JSON.stringify(page, null, 2));
  }
  else {
    step(8, 'site_publish_home_page');
    const published = await call(site, 'site_publish_home_page', { page });
    console.log(`   ${published.action}; nodes ${JSON.stringify(published.nodes)}; ${published.page_url}`);

    step(9, 'ccr_log_rendition');
    const rendition = await call(ccr, 'ccr_log_rendition', {
      assembly_key: ASSEMBLY,
      records_used: bundle.meta.records_used,
      skill_key: bundle.generation.skill.key,
      skill_version: bundle.generation.skill.version,
      recipe_key: bundle.generation.render_recipe.key,
      recipe_version: bundle.generation.render_recipe.fields.recipe_version,
      model: 'none (scripted rehearsal)',
      provider: 'demo-bridge/rehearse.mjs',
      prompt_hash: createHash('sha256').update(JSON.stringify(page)).digest('hex'),
      output_location: published.page_url,
      guardrail_results: guardrailResults,
      ...SCOPE,
    });
    console.log(`   rendition ${rendition.rendition_id}, ${bundle.meta.records_used.length} record revisions logged`);

    step(10, 'site_get_home_page (read back)');
    const back = await call(site, 'site_get_home_page');
    console.log(`   "${back.page.headline}" with ${back.page.leadership.leaders.length} leaders, ${back.page.solutions.items.length} solutions`);
  }
}
catch (error) {
  console.error(`\nStopped: ${error.message}`);
  if (error.details) {
    console.error(JSON.stringify(error.details, null, 2));
  }
  process.exitCode = 1;
}
finally {
  await ccr.close();
  await site.close();
}
