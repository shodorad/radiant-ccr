#!/usr/bin/env node
// Evidence for "who published this page, and how?". It reads three records
// that do not depend on each other and prints them side by side:
//
//   1. this bridge's own call log (logs/calls.jsonl): every tool call, with
//      the name the MCP client gave when it connected;
//   2. Claude Desktop's connector logs (~/Library/Logs/Claude): the tool
//      calls Claude Desktop itself recorded sending;
//   3. the page in the website CMS and the newest renditions in the CCR.
//
//   node evidence.mjs               # the last 60 minutes
//   node evidence.mjs --minutes 15
//
// A page written by Claude Desktop shows the client "claude-ai" in (1),
// matching tools/call lines in (2), and a rendition naming a model in (3).
// A page written by rehearse.mjs shows "rehearsal-site" in (1), nothing in
// (2), and a rendition whose model is "none (scripted chain check)".

import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { HERE, loadEnv, paths } from './local.mjs';
import { SiteCms } from './site-cms.mjs';

loadEnv();
const args = process.argv.slice(2);
const minutes = args.includes('--minutes') ? Number(args[args.indexOf('--minutes') + 1]) : 60;
const since = Date.now() - minutes * 60000;
const hhmmss = (iso) => new Date(iso).toLocaleTimeString('en-GB');

console.log(`\n1. The bridge's call log, last ${minutes} minutes (${paths.calls})\n`);
const calls = existsSync(paths.calls)
  ? readFileSync(paths.calls, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)).filter((c) => Date.parse(c.at) >= since)
  : [];
const byClient = {};
for (const c of calls) {
  const name = c.client ? `${c.client.name} ${c.client.version || ''}`.trim() : 'unknown';
  (byClient[name] ||= []).push(c);
}
if (!calls.length) {
  console.log('   No calls.');
}
for (const [name, list] of Object.entries(byClient)) {
  console.log(`   Client "${name}": ${list.length} calls`);
  for (const c of list) {
    const what = c.tool || `${c.method} ${c.name || ''}`.trim();
    const outcome = c.ok ? (c.action ? `published (${c.action})` : 'ok') : (c.errors ? `refused${c.refused_at ? ` at ${c.refused_at}` : ''}: ${c.errors.length} problems` : `failed${c.error ? `: ${c.error}` : ''}`);
    console.log(`     ${hhmmss(c.at)}  ${c.server.padEnd(12)} ${what.padEnd(34)} ${outcome}`);
  }
}

console.log(`\n2. Claude Desktop's own connector logs, last ${minutes} minutes\n`);
for (const server of ['ccr-d11', 'radiant-site']) {
  const file = join(homedir(), 'Library', 'Logs', 'Claude', `mcp-server-${server}.log`);
  if (!existsSync(file)) {
    console.log(`   ${server}: no log file (${file})`);
    continue;
  }
  const lines = readFileSync(file, 'utf8').split('\n').filter((l) => /"method":"(tools\/call|prompts\/get)"/.test(l));
  const recent = lines.map((l) => ({ at: Date.parse(l.slice(0, 24)), method: l.match(/"method":"([^"]+)"/)?.[1], name: l.match(/"name":"([^"]+)"/)?.[1] })).filter((l) => l.at >= since);
  console.log(`   ${server}: ${recent.length} tool calls or prompt requests in the window (${lines.length} in the whole file)`);
  recent.forEach((l) => console.log(`     ${hhmmss(l.at)}  ${l.method.padEnd(11)} ${l.name || ''}`));
}

console.log('\n3. The page in the website CMS\n');
try {
  const cms = new SiteCms({ url: process.env.SITE_CMS_URL || 'http://radiant-site.ddev.site', user: 'publisher', pass: process.env.SITE_PUBLISHER_PASS || '' });
  const page = await cms.readHomePage();
  if (!page) {
    console.log('   No home page is published.');
  }
  else {
    console.log(`   Changed:          ${page.changed}`);
    console.log(`   Published through: ${page.published_by || 'not recorded'}`);
    console.log(`   Model, as reported: ${page.generated_by || 'not reported'}`);
    console.log(`   Recipe:           ${page.recipe || 'not recorded'}`);
    console.log(`   Headline:         ${page.headline}`);
    console.log(`   Checks:           ${page.checks.map((c) => `${c.id} ${c.status}`).join('; ') || 'none recorded'}`);
  }
}
catch (error) {
  console.log(`   Could not read the website CMS: ${error.message}`);
}

console.log('\n4. The newest renditions in the CCR\n');
try {
  const php = `
    $s = \\Drupal::entityTypeManager()->getStorage('ccr_rendition');
    $ids = $s->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 5)->execute();
    foreach ($s->loadMultiple($ids) as $r) {
      print implode(' | ', ['#' . $r->id(), date('Y-m-d H:i:s', (int) $r->get('created')->value), 'model: ' . $r->get('model')->value, 'provider: ' . $r->get('provider')->value, 'recipe ' . $r->get('recipe_version')->value, count($r->get('records_used')) . ' record revisions', $r->get('guardrail_results')->value]) . "\\n";
    }`;
  const outText = execFileSync('ddev', ['drush', 'php:eval', php], { cwd: join(HERE, '..', 'ccr-d11'), encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  console.log(outText.trim().split('\n').map((l) => `   ${l}`).join('\n') || '   No renditions.');
}
catch (error) {
  console.log(`   Could not read the CCR's renditions (is ccr-d11 running?): ${String(error.stderr || error.message).split('\n')[0]}`);
}
console.log('');
