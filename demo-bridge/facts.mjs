#!/usr/bin/env node
// Changes CCR facts the way an agent does: through the CCR MCP's
// ccr_propose_fact_update and ccr_apply_fact_update tools, over the same
// stdio bridge Claude Desktop uses. Nothing here touches the database.
//
//   node facts.mjs propose fact-changes/2026-12-07-home-page.json   # show, write nothing
//   node facts.mjs apply   fact-changes/2026-12-07-home-page.json   # propose all, then apply all
//
//   node facts.mjs set <key> <field> "<value>" --doc "<document>" --at "<location>" \
//        [--url <url>] [--quote "<words>"] --reason "<why>" [--by "<person>"] [--yes]
//
// A file is a JSON array of tool arguments (key, bundle, create, changes,
// source, reason, requested_by). Apply proposes every change first and stops
// before writing anything if one is refused: a duplicate, a missing source,
// an unknown field. `set` shows the proposal and applies it only with --yes.

import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { HERE } from './local.mjs';

const [command, ...rest] = process.argv.slice(2);

function flags(args) {
  const out = { _: [] };
  for (let i = 0; i < args.length; i++) {
    if (args[i].startsWith('--')) {
      const name = args[i].slice(2);
      out[name] = args[i + 1] && !args[i + 1].startsWith('--') ? args[++i] : true;
    }
    else {
      out._.push(args[i]);
    }
  }
  return out;
}

function changesFrom() {
  if (command === 'set') {
    const f = flags(rest);
    const [key, field, value] = f._;
    if (!key || !field || value === undefined || !f.reason || (!f.doc && !f.url)) {
      usage();
    }
    let parsed = value;
    try {
      parsed = /^[[{]/.test(value) ? JSON.parse(value) : value;
    }
    catch {
      // A plain string.
    }
    return {
      list: [{
        key,
        changes: { [field]: parsed },
        source: Object.fromEntries(Object.entries({ document: f.doc, location: f.at, url: f.url, quote: f.quote }).filter(([, v]) => v)),
        reason: f.reason,
        requested_by: f.by || process.env.USER || '',
      }],
      apply: Boolean(f.yes),
    };
  }
  if (!['propose', 'apply'].includes(command) || !rest[0]) {
    usage();
  }
  return { list: JSON.parse(readFileSync(rest[0], 'utf8')), apply: command === 'apply' };
}

function usage() {
  console.error('Usage: node facts.mjs <propose|apply> <file.json>\n       node facts.mjs set <key> <field> "<value>" --doc "<document>" --at "<location>" --reason "<why>" [--url u] [--quote q] [--by name] [--yes]');
  process.exit(2);
}

const show = (value) => (value === null || value === undefined ? '(empty)' : typeof value === 'string' ? `"${value}"` : JSON.stringify(value));

function print(result, label) {
  if (result.status !== 'ok') {
    console.log(`  REFUSED ${result.key || ''}: ${result.message || result.error}`);
    (result.problems || []).forEach((p) => console.log(`    - ${p}`));
    (result.duplicates || []).forEach((d) => console.log(`    - ${d.field}: ${d.detail || `${d.match} in ${d.key}.${d.field}: "${d.held}"`}`));
    (result.errors || []).forEach((e) => console.log(`    - ${e}`));
    return;
  }
  console.log(`  ${label} ${result.key} (${result.bundle})${result.create ? ', new record' : ''}${result.revision ? `: revision ${result.from_revision ?? 'new'} -> ${result.revision}, ${result.state}` : ''}`);
  for (const c of result.changes || []) {
    console.log(`    ${c.field}\n      was: ${show(c.from)}\n      now: ${show(c.to)}`);
  }
  if (result.referenced_by?.length) {
    console.log(`    used by ${result.referenced_by.length} records: ${result.referenced_by.map((r) => r.key).join(', ')}`);
  }
}

const { list, apply } = changesFrom();
const client = new Client({ name: process.env.MCP_CLIENT_NAME || 'facts-cli', version: '0.3.0' });
await client.connect(new StdioClientTransport({ command: process.execPath, args: [join(HERE, 'ccr.mjs')], env: { ...process.env }, stderr: 'ignore' }));
const call = async (name, args) => {
  const result = await client.callTool({ name, arguments: args });
  return JSON.parse(result.content[0].text);
};

try {
  console.log(`Proposing ${list.length} change${list.length === 1 ? '' : 's'} through ccr_propose_fact_update:`);
  const proposals = [];
  for (const args of list) {
    const p = await call('ccr_propose_fact_update', args);
    print(p, 'would change');
    proposals.push(p);
  }
  const refused = proposals.filter((p) => p.status !== 'ok');
  if (refused.length) {
    console.log(`\n${refused.length} refused. Nothing was applied.`);
    process.exitCode = 1;
  }
  else if (!apply) {
    console.log('\nNothing written.' + (command === 'set' ? ' Add --yes to apply.' : ''));
  }
  else {
    console.log(`\nApplying through ccr_apply_fact_update:`);
    for (const args of list) {
      const a = await call('ccr_apply_fact_update', args);
      print(a, 'applied');
      if (a.status !== 'ok') {
        console.log('Stopped. Changes above this line were applied; the rest were not.');
        process.exitCode = 1;
        break;
      }
    }
  }
}
finally {
  await client.close();
}
