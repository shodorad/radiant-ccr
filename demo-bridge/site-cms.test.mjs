// The shape of the page: what the publish server refuses before it reads the CCR.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { page } from './fixtures.test-data.mjs';
import { LIMITS, citations, generatedFields, sourceLines, validatePage } from './site-cms.mjs';

test('a complete page passes', () => {
  assert.deepEqual(validatePage(page()), []);
});

test('a generated text with no sources is refused', () => {
  const p = page();
  delete p.headline.sources;
  p.closing.sources = [];
  const errors = validatePage(p);
  assert.ok(errors.some((e) => e.startsWith('headline.sources must list every CCR record')));
  assert.ok(errors.some((e) => e.startsWith('closing.sources')));
});

test('the old one-key shape is refused', () => {
  const p = page();
  p.headline = { text: 'Digital services.', ccr_key: 'message.home-headline', ccr_revision: 7 };
  assert.ok(validatePage(p).some((e) => e.startsWith('headline.sources')));
});

test('a source or item without a CCR key and revision is refused', () => {
  const p = page();
  delete p.headline.sources[0].ccr_key;
  p.leadership.groups.executive[0].ccr_revision = 0;
  const errors = validatePage(p);
  assert.ok(errors.some((e) => e.startsWith('headline.sources[0].ccr_key')));
  assert.ok(errors.some((e) => e.startsWith('leadership.groups.executive[0].ccr_revision')));
});

test('the page must name its render recipe', () => {
  const p = page();
  delete p.recipe;
  assert.ok(validatePage(p).some((e) => e.startsWith('recipe')));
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
  p.solutions.items[2].placeholder = false;
  assert.ok(validatePage(p).some((e) => e.startsWith('solutions.items[2].summary')));
});

test('text over a limit is refused', () => {
  const p = page();
  p.headline.text = 'x'.repeat(LIMITS.headline + 1);
  assert.ok(validatePage(p).some((e) => e.includes(`the limit is ${LIMITS.headline}`)));
});

test('a statistic needs a source link', () => {
  const p = page();
  p.stat = { value: '50%', label: 'more tickets processed each month.', ccr_key: 'claim.capacity', ccr_revision: 71 };
  assert.ok(validatePage(p).some((e) => e.startsWith('stat.source_url')));
  p.stat.source_url = 'https://example.com/case-study';
  assert.deepEqual(validatePage(p), []);
});

test('a missing section must be listed under omitted', () => {
  const p = page();
  delete p.careers;
  assert.ok(validatePage(p).some((e) => e.startsWith('careers is missing')));
  p.omitted.push({ section: 'careers', reason: 'No record states what working here involves.' });
  assert.deepEqual(validatePage(p), []);
});

test('markup is refused', () => {
  const p = page();
  p.closing.text = '<b>Tell us what you need to fix.</b>';
  assert.ok(validatePage(p).some((e) => e.includes('markup')));
});

test('section_order takes known sections once each', () => {
  const p = page();
  p.section_order = ['markets', 'markets'];
  assert.ok(validatePage(p).some((e) => e.startsWith('section_order')));
  p.section_order = ['hero'];
  assert.ok(validatePage(p).some((e) => e.startsWith('section_order')));
});

test('every source of every line is stored with the page', () => {
  const lines = sourceLines(page());
  assert.ok(lines.includes('headline | organization.acme | 11'));
  assert.ok(lines.includes('headline | market.federal | 41'));
  assert.ok(lines.includes('segment: Federal / Defense | sub_market.federal-defense | 42'));
  assert.ok(lines.includes('address | location.hq | 12'));
  assert.equal(generatedFields(page()).filter((f) => f.path.endsWith('.summary')).length, 5);
  assert.ok(citations(page()).some((c) => c.path === 'recipe' && c.ccr_key === 'render_recipe.acme-home'));
});
