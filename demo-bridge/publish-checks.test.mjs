// The publish gate's trace and judge stages (publish-checks.mjs). The judge
// is replaced by a stub: these tests never call a model.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { examinePage, judgeStage } from './publish-checks.mjs';
import { parseSpec } from './spec.mjs';
import { page, truth } from './fixtures.test-data.mjs';

const fakeCcr = (t) => ({ tool: async (name) => (name === 'ccr_get_context_bundle' ? t.bundle : { claims: t.claims }) });
const spec = parseSpec(`Version 1.0
## Settings
| Setting | Value |
|---|---|
| assembly | home_page.acme |
| recipe | r |
| channel | c |
| use | public |
## Sections
| Slot | Mode | Intent | Draws on (CCR) | Max | Tone | Gap allowed |
|---|---|---|---|---|---|---|
| headline | write | x | ref_org | 70 | plain | no |
`);
const claim = (sentence, value = 'Acme Digital') => ({ path: 'headline', kind: 'factual', sentence, sources: [{ ccr_key: 'organization.acme', field: 'title', value }] });

test('a page with no trace is refused at the trace stage, after the CCR checks pass', async () => {
  const result = await examinePage({ page: page(), ccr: fakeCcr(truth()), spec, judgeFn: async () => { throw new Error('must not be called'); } });
  assert.equal(result.stage, 'trace');
  assert.ok(result.errors.some((e) => /^trace is missing/.test(e)));
  assert.equal(result.checks.find((c) => c.id === 'sources-in-the-ccr').status, 'passed');
});

test('an unsupported sentence is refused', async () => {
  const r = await judgeStage([claim('Acme Digital is the largest firm.')], async (c) => ({ verdicts: c.map((_, id) => ({ id, supported: false, unsupported: 'the largest firm' })), model: 'stub' }));
  assert.equal(r.ok, false);
  assert.match(r.errors[0], /is not supported by the values it cites \("the largest firm"\)/);
});

test('the gate fails closed when the judge cannot run or skips a sentence', async () => {
  const down = await judgeStage([claim('Acme Digital builds things.')], async () => { throw new Error('claude not found'); });
  assert.equal(down.ok, false);
  assert.match(down.errors[0], /could not run \(claude not found\)/);
  const skipped = await judgeStage([claim('Acme Digital ships software.')], async () => ({ verdicts: [], missing: [{ id: 0 }], model: 'stub' }));
  assert.equal(skipped.ok, false);
});

test('a verdict is reused for the same sentence and values, and asked again when a value changes', async () => {
  let asked = 0;
  const stub = async (c) => { asked += c.length; return { verdicts: c.map((_, id) => ({ id, supported: true })), model: 'stub' }; };
  await judgeStage([claim('Acme Digital is a company.')], stub);
  await judgeStage([claim('Acme Digital is a company.')], stub);
  assert.equal(asked, 1);
  await judgeStage([claim('Acme Digital is a company.', 'Acme Digital Inc')], stub);
  assert.equal(asked, 2);
});
