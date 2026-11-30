import assert from 'node:assert/strict';
import { test } from 'node:test';
import { LIMITS, validatePage } from './site-cms.mjs';

const src = (key, text) => ({ text, ccr_key: key, ccr_revision: 7 });
const page = () => ({
  ccr_key: 'home_page.radiant-digital',
  ccr_revision: 1,
  meta_title: 'Radiant Digital',
  meta_description: 'Radiant Digital home page.',
  eyebrow: src('message.theme', 'AI-first digital transformation'),
  headline: src('message.home-headline', 'Intelligence for enterprises.'),
  summary_line: src('message.home-everything-we-do', 'Four markets.'),
  solutions: {
    heading: src('message.home-solutions', 'Solutions'),
    text: src('message.home-solutions-detail', 'Each one is already built.'),
    items: [{ name: 'RAIN', summary: '', placeholder: true, ccr_key: 'solution.rain', ccr_revision: 3 }],
  },
  enablers: { line: src('message.home-enablers', 'Our teams run each one'), items: [{ name: 'Cloud Transformation', summary: 'Cloud.', ccr_key: 'service.cloud-transformation', ccr_revision: 4 }] },
  markets: { heading: src('message.home-markets', 'Four markets.'), text: src('message.home-markets-detail', 'Pick your world.'), items: [{ name: 'Federal', segments: ['Defense'], ccr_key: 'market.federal', ccr_revision: 5 }] },
  use_cases: { heading: src('message.home-use-cases', 'Proof'), text: src('message.home-use-cases-detail', 'Every card.'), items: [] },
  leadership: { heading: src('message.home-leadership', 'The people'), text: src('message.home-leadership-detail', 'The leaders.'), groups: { executive: [{ name: 'A Person', job_title: 'CEO', ccr_key: 'person.a-person', ccr_revision: 6 }] } },
  careers: { heading: src('message.home-careers', 'Build'), text: src('message.home-careers-detail', 'Work on assets.') },
  closing: src('message.home-closing', 'Bring us the problem.'),
  omitted: [{ section: 'stat', reason: 'The claim is excluded (state).' }],
});

test('a complete page passes', () => {
  assert.deepEqual(validatePage(page()), []);
});

test('an item without a CCR key and revision is refused', () => {
  const p = page();
  delete p.headline.ccr_key;
  p.leadership.groups.executive[0].ccr_revision = 0;
  const errors = validatePage(p);
  assert.ok(errors.some((e) => e.startsWith('headline.ccr_key')));
  assert.ok(errors.some((e) => e.startsWith('leadership.groups.executive[0].ccr_revision')));
});

test('placeholder, mock and assumed text is refused', () => {
  for (const marker of ['PLACEHOLDER. To come.', '[MOCK] Invented', '[ASSUMED] Inferred']) {
    const p = page();
    p.enablers.items[0].summary = marker;
    assert.ok(validatePage(p).some((e) => e.includes('placeholder marker')), marker);
  }
});

test('a placeholder solution may have no summary; any other solution needs one', () => {
  const p = page();
  p.solutions.items[0].placeholder = false;
  assert.ok(validatePage(p).some((e) => e.startsWith('solutions.items[0].summary')));
});

test('text over a limit is refused', () => {
  const p = page();
  p.headline.text = 'x'.repeat(LIMITS.headline + 1);
  assert.ok(validatePage(p).some((e) => e.includes(`the limit is ${LIMITS.headline}`)));
});

test('a statistic needs a source link', () => {
  const p = page();
  p.stat = { value: '5×', label: 'service capacity', ccr_key: 'claim.telecom-service-capacity', ccr_revision: 9 };
  assert.ok(validatePage(p).some((e) => e.startsWith('stat.source_url')));
  p.stat.source_url = 'https://example.com/case-study';
  assert.deepEqual(validatePage(p), []);
});

test('a missing section must be listed under omitted', () => {
  const p = page();
  delete p.careers;
  assert.ok(validatePage(p).some((e) => e.startsWith('careers is missing')));
  p.omitted.push({ section: 'careers', reason: 'No careers messages passed.' });
  assert.deepEqual(validatePage(p), []);
});

test('markup is refused', () => {
  const p = page();
  p.closing.text = '<b>Bring us the problem.</b>';
  assert.ok(validatePage(p).some((e) => e.includes('markup')));
});
