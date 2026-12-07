// Writes a page's traceability map and run record to generated/<page>/<time>/,
// for a page published from Claude Desktop (site.mjs) or by generate-page.

import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { HERE } from './local.mjs';

export function runFolder(page = 'home', stamp = new Date().toISOString().replace(/[:.]/g, '-')) {
  const dir = join(HERE, 'generated', page, stamp);
  mkdirSync(dir, { recursive: true });
  return dir;
}

/**
 * @param {object} t { page, generated_at, model, client, inputs: { assembly, recipe, spec }, coverage, claims, gaps, judge }
 */
export function traceabilityMarkdown(t) {
  const cov = t.coverage;
  const cell = (v) => String(v ?? '').replace(/\|/g, '\\|').replace(/\n/g, ' ');
  const lines = [
    `# Traceability map: ${t.page} page`,
    '',
    `Generated ${t.generated_at} by ${t.model || 'an unnamed model'}${t.client ? ` (client: ${t.client})` : ''}, from ${t.inputs.assembly.key} rev ${t.inputs.assembly.revision} and ${t.inputs.recipe.key} v${t.inputs.recipe.version}, spec ${t.inputs.spec}.`,
    '',
    `**${cov.factual_traced} of ${cov.factual_sentences} factual sentences trace to a CCR record and field. ${cov.copied_values} copied values trace to their record. ${cov.non_factual_sentences} sentences state no fact. Unsourced claims: 0.** ${cov.records_cited} CCR records are cited.${t.judge?.model ? ` Fact judge: ${t.judge.model}.` : ''}`,
    '',
    '## Written sentences',
    '',
    '| Field | Sentence | CCR record (revision) | Field | Value it states |',
    '|---|---|---|---|---|',
  ];
  for (const c of t.claims.filter((x) => x.kind !== 'copied')) {
    if (!c.sources.length) {
      lines.push(`| ${c.path} | ${cell(c.sentence)} | (no fact: ${c.kind}) | | |`);
    }
    c.sources.forEach((s, i) => lines.push(`| ${i ? '' : c.path} | ${i ? '' : cell(c.sentence)} | ${s.ccr_key} (${s.ccr_revision}) | ${s.field} | ${cell(String(s.value).slice(0, 160))} |`));
  }
  lines.push('', '## Copied values', '', '| Field | Value | CCR record (revision) |', '|---|---|---|');
  for (const c of t.claims.filter((x) => x.kind === 'copied')) {
    lines.push(`| ${c.path} | ${cell(c.sentence)} | ${c.sources[0]?.ccr_key} (${c.sources[0]?.ccr_revision}) |`);
  }
  if (t.gaps?.length) {
    lines.push('', '## Gaps (sections the CCR cannot fill yet)', '');
    t.gaps.forEach((g) => lines.push(`- **${g.slot}**: ${g.reason}`));
  }
  return lines.join('\n') + '\n';
}

export function writeTraceability(dir, t, page) {
  writeFileSync(join(dir, 'traceability.json'), JSON.stringify(t, null, 2));
  writeFileSync(join(dir, 'traceability.md'), traceabilityMarkdown(t));
  if (page) {
    writeFileSync(join(dir, 'page.json'), JSON.stringify(page, null, 2));
  }
  return join(dir, 'traceability.md');
}
