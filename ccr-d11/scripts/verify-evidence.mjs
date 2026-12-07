#!/usr/bin/env node
// Checks that the facts in homepage/ can be traced to their source.
//
//   node scripts/verify-evidence.mjs            # summary
//   node scripts/verify-evidence.mjs --list     # every record and its quotes
//
// Each fact record in homepage/ carries "_evidence": the quotes its facts
// were restated from. (The seed loader ignores keys that start with "_", so
// the evidence never enters the CCR.) A quote that names a file must be an
// exact substring of that file in homepage/sources/, the verbatim text of
// radiant.digital as retrieved on 27 Jul 2026. A quote with "file": null was
// read from the live site on 2 Dec 2026 and cannot be checked by machine; it
// is counted separately. Exits 1 if any quote is not found.

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', 'homepage');
const sources = join(root, 'sources', 'radiant.digital-2026-07-27');
const list = process.argv.includes('--list');
const cache = new Map();
const read = (file) => cache.get(file) ?? cache.set(file, existsSync(join(sources, file)) ? readFileSync(join(sources, file), 'utf8') : null).get(file);

const rows = [];
let failed = 0;
for (const layer of readdirSync(root, { withFileTypes: true }).filter((d) => d.isDirectory() && !['sources', 'retired'].includes(d.name))) {
  for (const name of readdirSync(join(root, layer.name)).filter((f) => f.endsWith('.json'))) {
    const records = JSON.parse(readFileSync(join(root, layer.name, name), 'utf8'));
    const row = { file: `${layer.name}/${name}`, records: records.length, with_evidence: 0, checked: 0, live: 0, missing: 0 };
    for (const record of records) {
      const evidence = record._evidence || [];
      if (evidence.length) {
        row.with_evidence++;
      }
      if (list && evidence.length) {
        console.log(`\n${record.field_ccr_key}`);
      }
      for (const e of evidence) {
        if (e.file === null) {
          row.live++;
          list && console.log(`  live   ${e.supports}: "${e.quote}"`);
          continue;
        }
        const text = read(e.file);
        if (text === null || !text.includes(e.quote)) {
          row.missing++;
          failed++;
          console.log(`  NOT FOUND in ${e.file} (${record.field_ccr_key}): "${e.quote}"`);
          continue;
        }
        row.checked++;
        list && console.log(`  ok     ${e.supports}: "${e.quote}" [${e.file}]`);
      }
    }
    rows.push(row);
  }
}
console.log('');
console.table(rows);
const total = (key) => rows.reduce((n, r) => n + r[key], 0);
console.log(`${total('checked')} quotes found word for word in the 27 Jul 2026 snapshot; ${total('live')} read from the live site on 2 Dec 2026 (not machine-checked); ${failed} not found.`);
console.log(`${total('with_evidence')} of ${total('records')} records carry evidence. Records without it are either taken from the spec, generation rules, or facts from the designer's preview (leaders, clients): see homepage/README.md.`);
process.exit(failed ? 1 : 0);
