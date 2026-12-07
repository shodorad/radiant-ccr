// Everything the site MCP checks before it publishes, in one place, so a
// page written in Claude Desktop and a page written by generate-page pass
// the same gate.
//
//   1. shape      the page model's structure and limits (site-cms.mjs)
//   2. checks     the page against the CCR: cited records, recipe, copied
//                 values, figures, brand voice, guardrails (checks.mjs)
//   3. trace      every sentence traced to a CCR record and field the spec
//                 allows; names, numbers and counts grounded; no unsourced
//                 claim; the spec's rules (trace-check.mjs)
//   4. judge      a second model reads each factual sentence beside the
//                 exact values it cites (writer.mjs)
//
// Stages 2 and 3 report together, so a writer can fix everything at once.
// The judge runs only on a page that passed them. Any error refuses the
// page. If the judge cannot run, the page is refused: the gate fails closed.

import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { checkPage, loadTruth } from './checks.mjs';
import { HERE } from './local.mjs';
import { validatePage } from './site-cms.mjs';
import { allowedKeys, parseSpec } from './spec.mjs';
import { coverage, verifyPage } from './trace-check.mjs';
import { judge as modelJudge } from './writer.mjs';

export const SPEC_FILE = process.env.SPEC_FILE || join(HERE, '..', 'specs', 'home.md');

export function loadSpec(file = SPEC_FILE) {
  return parseSpec(readFileSync(file, 'utf8'), 'home');
}

// Verdicts are kept for the life of the process, keyed by the sentence and
// the exact values it cites: a check followed by a publish of the same page
// asks the judge once. Any change to the sentence or a cited value asks again.
const verdictCache = new Map();
const verdictKey = (claim) => createHash('sha256').update(JSON.stringify([claim.sentence, claim.sources.map((s) => [s.ccr_key, s.field, s.value])])).digest('hex');

async function judged(claims, judgeFn) {
  const factual = claims.filter((c) => c.kind === 'factual');
  const fresh = factual.filter((c) => !verdictCache.has(verdictKey(c)));
  let meta = { model: null, asked: fresh.length, cached: factual.length - fresh.length };
  if (fresh.length) {
    const j = await judgeFn(fresh);
    if ((j.missing || []).length) {
      throw new Error(`the judge returned no verdict for ${j.missing.length} sentences`);
    }
    j.verdicts.forEach((v) => verdictCache.set(verdictKey(fresh[v.id]), { supported: Boolean(v.supported), unsupported: v.unsupported || '' }));
    meta = { ...meta, model: j.model, cost_usd: j.cost_usd };
  }
  const verdicts = factual.map((c) => ({ path: c.path, sentence: c.sentence, ...verdictCache.get(verdictKey(c)) }));
  return { verdicts, meta };
}

/**
 * @returns {Promise<{ok: boolean, stage: string, errors: string[], warnings?: string[], review?: string[], checks: object[], guardrail_results?: object, recipe_version?: string, traceability?: object, truth?: object}>}
 */
export async function examinePage({ page, trace, ccr, spec = loadSpec(), judgeFn = modelJudge }) {
  const shape = validatePage(page);
  if (shape.length) {
    return { ok: false, stage: 'shape', errors: shape, checks: [] };
  }
  let truth;
  try {
    truth = await loadTruth(ccr, page);
  }
  catch (error) {
    return { ok: false, stage: 'ccr', errors: [`The publish server could not read the CCR to check this page, so nothing can be published: ${error.message}`], checks: [] };
  }
  const result = checkPage(page, truth);
  const recipe_version = truth.bundle.generation?.render_recipe?.fields?.recipe_version || '';

  const traceErrors = [];
  let traced = { errors: [], claims: [], gaps: [] };
  if (!trace || typeof trace !== 'object' || Array.isArray(trace)) {
    traceErrors.push('trace is missing. Send trace with the page: for every written field, each sentence with the CCR records and fields it states (see site_get_home_page_model, "trace").');
  }
  else {
    traced = verifyPage({ page, trace, bundle: truth.bundle, spec, allowed: allowedKeys(spec, truth.bundle) });
    traceErrors.push(...traced.errors);
  }
  const traceability = { coverage: coverage(traced.claims), claims: traced.claims, gaps: traced.gaps };
  const checks = [...result.checks, {
    id: 'every-sentence-traced',
    guardrail: null,
    status: traceErrors.length ? 'blocked' : 'passed',
    detail: traceErrors.length ? traceErrors.join(' ') : `${traceability.coverage.factual_sentences} factual sentences and ${traceability.coverage.copied_values} copied values traced to CCR records and fields; no unsourced claim; spec ${spec.version} rules met.`,
  }];
  const errors = [...result.errors, ...traceErrors];
  const base = { warnings: result.warnings, review: result.review, guardrail_results: result.guardrail_results, recipe_version, traceability, truth };
  if (errors.length) {
    return { ok: false, stage: result.errors.length ? 'checks' : 'trace', errors, checks, ...base };
  }

  const j = await judgeStage(traced.claims, judgeFn);
  checks.push(j.check);
  if (!j.ok) {
    return { ok: false, stage: 'judge', errors: j.errors, checks, ...base };
  }
  traceability.judge = j.meta;
  return { ok: true, stage: 'done', errors: [], checks, ...base };
}

/**
 * The judge stage on its own: refuses unsupported sentences, and refuses
 * everything when the judge cannot run or skips a sentence (fails closed).
 */
export async function judgeStage(claims, judgeFn = modelJudge) {
  let j;
  try {
    j = await judged(claims, judgeFn);
  }
  catch (error) {
    const message = `The fact judge could not run (${error.message}), so the page cannot be published. Nothing was written.`;
    return { ok: false, errors: [message], check: { id: 'fact-judge', guardrail: null, status: 'blocked', detail: message } };
  }
  const errors = j.verdicts.filter((v) => !v.supported).map((v) => `${v.path}: "${v.sentence}" is not supported by the values it cites${v.unsupported ? ` ("${v.unsupported}")` : ''}. Say only what they state, or cite the record that states it.`);
  return {
    ok: !errors.length,
    errors,
    meta: j.meta,
    check: {
      id: 'fact-judge',
      guardrail: null,
      status: errors.length ? 'blocked' : 'passed',
      detail: errors.length ? errors.join(' ') : `${j.verdicts.length} factual sentences read beside the values they cite by ${j.meta.model || 'the judge (cached verdicts)'}; all supported.`,
    },
  };
}
