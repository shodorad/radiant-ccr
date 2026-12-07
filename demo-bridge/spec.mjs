// Reads a page specification (specs/<page>.md). The spec is written for
// people; the generator reads its "Settings" and "Sections" tables and its
// "Messaging rules" and "Not on this page" lists.

/** The rows of the first Markdown table under `## heading`, as objects keyed by lower-case column name. */
function table(markdown, heading) {
  const body = section(markdown, heading);
  const lines = body.split('\n').filter((line) => line.trim().startsWith('|'));
  if (lines.length < 2) {
    return [];
  }
  const cells = (line) => line.trim().replace(/^\||\|$/g, '').split('|').map((c) => c.trim());
  const head = cells(lines[0]).map((h) => h.toLowerCase());
  return lines.slice(2).map((line) => Object.fromEntries(cells(line).map((value, i) => [head[i], value])));
}

function section(markdown, heading) {
  const start = markdown.search(new RegExp(`^## ${heading.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*$`, 'm'));
  if (start < 0) {
    return '';
  }
  const rest = markdown.slice(start).split('\n').slice(1).join('\n');
  const end = rest.search(/^## /m);
  return end < 0 ? rest : rest.slice(0, end);
}

function bullets(markdown, heading) {
  const out = [];
  for (const line of section(markdown, heading).split('\n')) {
    if (/^\s*- /.test(line)) {
      out.push(line.replace(/^\s*- /, '').trim());
    }
    else if (out.length && /^\s{2,}\S/.test(line)) {
      out[out.length - 1] += ` ${line.trim()}`;
    }
  }
  return out;
}

export function parseSpec(markdown, name = 'page') {
  const settings = Object.fromEntries(table(markdown, 'Settings').map((row) => [row.setting, row.value]));
  const sections = table(markdown, 'Sections').map((row) => ({
    slot: row.slot,
    mode: row.mode,
    intent: row.intent,
    draws_on: (row['draws on (ccr)'] || '').split(',').map((s) => s.trim()).filter(Boolean),
    max: row.max ? Number(row.max) : null,
    tone: row.tone || '',
    gap_allowed: /^yes$/i.test(row['gap allowed'] || ''),
  }));
  const version = (markdown.match(/^Version ([\d.]+)/m) || [])[1] || '';
  const problems = [];
  for (const key of ['assembly', 'recipe', 'channel', 'use']) {
    if (!settings[key]) {
      problems.push(`The spec's Settings table has no ${key}.`);
    }
  }
  if (!sections.length) {
    problems.push('The spec has no Sections table.');
  }
  for (const s of sections) {
    if (!['write', 'copy', 'list'].includes(s.mode)) {
      problems.push(`Section ${s.slot}: mode must be write, copy or list.`);
    }
  }
  if (problems.length) {
    throw new Error(problems.join(' '));
  }
  return { name, version, settings, sections, rules: bullets(markdown, 'Messaging rules'), banned: bullets(markdown, 'Not on this page'), markdown };
}

/** The spec slot a page path belongs to: "solutions.items[2].summary" -> "solutions.items". */
export function slotOf(path) {
  return path.replace(/\[\d+\].*$/, '').replace(/\.sources.*$/, '');
}

/**
 * The CCR keys each slot may draw on, from its "Draws on" column: a key is
 * taken as written, `ref_x` is the assembly's reference, and `key (ref_x)`
 * is that record's reference. A qualifier in brackets that is not a ref
 * ("(type headline)") narrows nothing here; copy checks handle it.
 */
export function allowedKeys(spec, bundle) {
  const assembly = bundle.assembly || {};
  const records = bundle.records || {};
  const list = (v) => [].concat(v || []);
  const out = {};
  for (const s of spec.sections) {
    const keys = new Set([assembly.key]);
    for (const entry of s.draws_on) {
      const [, head, inner] = entry.match(/^([^\s(]+)\s*(?:\(([^)]+)\))?$/) || [];
      if (!head) {
        continue;
      }
      const base = head.startsWith('ref_') ? list(assembly.references?.[head]) : [head];
      base.forEach((k) => keys.add(k));
      if (inner && inner.startsWith('ref_')) {
        base.forEach((k) => list(records[k]?.references?.[inner]).forEach((r) => keys.add(r)));
      }
    }
    // One level further: an item may cite what its own record references
    // (a use case its sub-market, a sub-market its market).
    for (const k of [...keys]) {
      Object.values(records[k]?.references || {}).forEach((v) => list(v).forEach((r) => keys.add(r)));
    }
    out[s.slot] = keys;
  }
  return out;
}
