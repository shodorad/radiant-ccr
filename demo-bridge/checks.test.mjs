// What the publish server refuses after reading the CCR. Each test changes
// one thing on a page that passes and names the refusal it expects.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { checkPage, recipeRules, recipeSectionOrder, repeated, repeats } from './checks.mjs';
import { page, truth, withStat } from './fixtures.test-data.mjs';

const run = (p, t = truth(), preview = []) => checkPage(p, t, { preview });
const refused = (result, pattern) => assert.ok(result.errors.some((e) => pattern.test(e)), `expected ${pattern} in:\n${result.errors.join('\n') || '(no errors)'}`);
const status = (result, id) => result.checks.find((c) => c.id === id)?.status;

test('a page written from the bundle passes every check', () => {
  const result = run(page());
  assert.deepEqual(result.errors, []);
  assert.deepEqual(result.warnings, []);
  assert.equal(status(result, 'sources-in-the-ccr'), 'passed');
  assert.equal(status(result, 'recipe-followed'), 'passed');
});

test('a record that is not in the bundle is refused', () => {
  const p = page();
  p.headline.sources.push({ ccr_key: 'message.home-headline', ccr_revision: 7 });
  refused(run(p), /headline\.sources\[2\] cites message\.home-headline, which is not in the CCR's context bundle/);
});

test('a stale revision is refused', () => {
  const p = page();
  p.eyebrow.sources[0].ccr_revision = 10;
  refused(run(p), /eyebrow\.sources\[0\] cites organization\.acme revision 10; the CCR's current revision is 11/);
});

test('a record the CCR excludes is refused, with the failed test', () => {
  const p = page();
  p.clients = [{ name: 'Big Telecom', ccr_key: 'client.big-telecom', ccr_revision: 3 }];
  refused(run(p), /clients\[0\] cites client\.big-telecom, which the CCR excludes from this page \(failed test: state\)/);
});

test('the page must follow the recipe the CCR returns', () => {
  const p = page();
  p.recipe = { ccr_key: 'render_recipe.something-else', ccr_revision: 80 };
  refused(run(p), /recipe names render_recipe\.something-else; the CCR's recipe for this page is render_recipe\.acme-home/);
});

test('a field may cite only the kinds of record its recipe line names', () => {
  const p = page();
  p.headline.sources.push({ ccr_key: 'person.a', ccr_revision: 61 });
  refused(run(p), /headline cites person\.a \(d_person\); the recipe allows d_organization, d_market/);
});

test('sections follow the order the recipe lists them in', () => {
  const t = truth();
  assert.deepEqual(recipeSectionOrder(t.bundle.generation.render_recipe), ['markets', 'solutions', 'use_cases', 'leadership', 'careers']);
  assert.deepEqual(recipeRules(t.bundle.generation.render_recipe).get('headline').bundles, ['d_organization', 'd_market']);
  const p = page();
  p.section_order = ['solutions', 'markets', 'use_cases', 'leadership', 'careers'];
  refused(run(p), /section_order is solutions, markets.*the recipe lists the sections as markets, solutions/);
});

test('a name or job title that differs from the record is refused', () => {
  const p = page();
  p.solutions.items[0].name = 'Alpha AI';
  p.leadership.groups.executive[0].job_title = 'CEO';
  const result = run(p);
  refused(result, /solutions\.items\[0\]\.name is "Alpha AI"; the record's title is "Alpha\.ai"/);
  refused(result, /job_title is "CEO"; the record's job title is "Chief Executive Officer"/);
});

test('a sub-market must sit under its own market, and items keep the assembly order', () => {
  const p = page();
  p.markets.items[1].segments = [{ name: 'Defense', ccr_key: 'sub_market.federal-defense', ccr_revision: 42 }];
  p.markets.items[0].segments = [];
  refused(run(p), /segments\[0\] \(sub_market\.federal-defense\) belongs to market market\.federal, not market\.commercial/);
  const m = page();
  m.markets.items.push({ name: 'Defense', ccr_key: 'sub_market.federal-defense', ccr_revision: 42, segments: [] });
  m.markets.items[0].segments = [];
  refused(run(m), /markets\.items\[2\] \(sub_market\.federal-defense\) is a sub-market of market\.federal; list it under that market/);
  const q = page();
  q.enablers.items.reverse();
  refused(run(q), /enablers\.items is not in the order the assembly's ref_services gives/);
});

test('a placeholder definition gets no summary', () => {
  const p = page();
  p.solutions.items[2] = { ...p.solutions.items[2], placeholder: false, summary: 'A platform for everything.' };
  refused(run(p), /solutions\.items\[2\] \(solution\.beta\) has a placeholder definition/);
});

test('the address is copied from the location record', () => {
  const p = page();
  p.address.text = '1 Main Street, Springfield';
  refused(run(p), /address\.text is "1 Main Street, Springfield"; the record's street address, city, region is "1 Main St, Suite 9, Springfield, VA"/);
});

test('the statistic is the featured claim, verbatim, with the source link the CCR holds', () => {
  assert.deepEqual(run(withStat(page())).errors, []);
  const p = withStat(page());
  p.stat.value = '5×';
  refused(run(p), /stat\.value and stat\.label together must be the claim's statement, verbatim/);
  const q = withStat(page());
  q.stat.source_url = 'https://example.com/somewhere-else';
  refused(run(q), /stat\.source_url is not the source the CCR holds for claim\.capacity/);
});

test('a figure no cited record contains is refused', () => {
  const p = page();
  p.markets.text.text = 'Acme Digital has served federal departments for 20 years.';
  refused(run(p), /markets\.text states "20"; no record cited for this field contains it/);
});

test('a figure the cited record contains is allowed', () => {
  const p = page();
  p.address.text = '1 Main St, Suite 9, Springfield, VA';
  p.solutions.items[1].summary = 'A vehicle tracking bundle built on an OBD-II device, model 9.';
  refused(run(p), /solutions\.items\[1\]\.summary states "9"/);
  p.solutions.items[1].summary = 'A vehicle tracking bundle built on an OBD-II device.';
  assert.deepEqual(run(p).errors, []);
});

test('a statistic in running text is refused, even an approved one', () => {
  const p = page();
  p.headline.text = 'Digital services that process 50% more tickets each month.';
  p.headline.sources.push({ ccr_key: 'claim.capacity', ccr_revision: 71 });
  const result = run(p);
  refused(result, /headline states "50%": a statistic in running text cannot carry its source link/);
  assert.equal(result.guardrail_results['guardrail.web-statistics-link-to-source'], 'blocked');
});

test('a count must equal what the page lists', () => {
  const p = page();
  p.summary_line.text = 'Four markets, two services and three solutions.';
  refused(run(p), /summary_line says "Four markets"; the page lists 2/);
});

test('a ranking with no record behind it is refused', () => {
  const p = page();
  p.eyebrow.text = 'The leading digital services company';
  refused(run(p), /eyebrow says "leading": a ranking or comparative needs an approved claim/);
});

test('prohibited vocabulary follows the severity the CCR gives the guardrail', () => {
  const p = page();
  p.closing.text = 'We leverage what we have built. Tell us what you need.';
  const warned = run(p);
  assert.deepEqual(warned.errors, []);
  assert.ok(warned.warnings.some((w) => /closing uses "leverage"/.test(w)));
  assert.equal(warned.guardrail_results['guardrail.prohibited-vocabulary'], 'warned');

  const t = truth();
  t.bundle.generation.guardrails.find((g) => g.key === 'guardrail.prohibited-vocabulary').fields.severity = 'block_output';
  const blocked = run(p, t);
  refused(blocked, /closing uses "leverage"/);
  assert.equal(blocked.guardrail_results['guardrail.prohibited-vocabulary'], 'blocked');
});

test('em dashes and contrast statements are refused when the brand voice forbids them', () => {
  const p = page();
  p.careers.text.text = 'Join the teams — all two service areas.';
  refused(run(p), /careers\.text contains an em dash/);
  for (const text of ['You start with a working product, not a project plan.', 'Not just software, but outcomes.', 'We deliver products rather than plans.']) {
    const q = page();
    q.solutions.text.text = text;
    refused(run(q), /solutions\.text reads as a contrast statement/);
  }
  const t = truth();
  t.bundle.generation.brand_voice.fields.style_rules = [];
  const untested = run(p, t);
  assert.equal(status(untested, 'brand-voice-style'), 'not_checked');
});

test('an excluded client named in the text is refused', () => {
  const p = page();
  p.markets.text.text = 'Acme Digital works with Big Telecom and federal departments.';
  refused(run(p), /markets\.text names "big telecom", a client the CCR excludes/);
});

test('a price with no package record is refused', () => {
  const p = page();
  p.solutions.items[1].summary = 'A vehicle tracking bundle from $9 per month.';
  refused(run(p), /solutions\.items\[1\]\.summary states a price/);
});

test('a restricted record needs human review and does not block', () => {
  const t = truth();
  t.bundle.records['market.federal'].governance.sensitivity = 'restricted';
  const result = run(page(), t);
  assert.deepEqual(result.errors, []);
  assert.ok(result.review.some((r) => /market\.federal is restricted/.test(r)));
  assert.equal(result.guardrail_results['guardrail.federal-sensitivity'], 'needs_review');
});

test('Tracklynk records other than a product line or product are refused', () => {
  const t = truth();
  t.bundle.records['feature.track-alerts'] = { key: 'feature.track-alerts', bundle: 'd_feature', revision_id: 24, title: 'Alerts', fields: { definition: 'Sends an alert.' }, references: {}, governance: { owning_org: 'organization.tracklynk', sensitivity: 'public' } };
  t.bundle.meta.records_used.push('d_feature:feature.track-alerts:24');
  t.bundle.generation.render_recipe.fields.sections = t.bundle.generation.render_recipe.fields.sections.map((line) => line.replace('solutions.items | Summary from the definition | d_product_line, d_product, d_solution', 'solutions.items | Summary | d_product_line, d_product, d_solution, d_feature'));
  const p = page();
  p.solutions.items[1].sources = [{ ccr_key: 'feature.track-alerts', ccr_revision: 24 }];
  refused(run(p, t), /cites feature\.track-alerts \(d_feature\), a Tracklynk record/);
});

test('wording from the design preview is refused', () => {
  const preview = ['Each one is already built. Our teams connect it to your systems, set it up on your data and keep it running.', 'Four markets.'];
  const p = page();
  p.solutions.text.text = 'Our teams connect it to your systems and set it up.';
  refused(run(p, truth(), preview), /solutions\.text repeats wording from the design preview/);
  const q = page();
  q.markets.heading.text = 'Four markets.';
  refused(run(q, truth(), preview), /markets\.heading repeats wording from the design preview/);
  assert.equal(repeats('Four markets, six services and five solutions.', 'Four markets.'), false);
  // A run of copied record names is a fact, not the preview's wording.
  const about = 'It works in four markets (Federal, State and Local, Education and Commercial), delivers through six enablers.';
  const names = ['state and local', 'commercial', 'education', 'federal'];
  assert.equal(repeats('Services for federal, state and local, education and commercial customers.', about, names), false);
  assert.equal(repeats('Services for federal, state and local, education and commercial customers.', about), true);
  assert.equal(repeated('It delivers through six enablers and offers five solutions today.', 'It works in four markets, delivers through six enablers and offers five solutions.', names), 'delivers through six enablers');
  // Four words in a row are enough; a run of small words is not.
  assert.equal(repeated('Bring us the problem in front of you.', "Bring us the problem. We'll bring something that already runs."), 'bring us the problem');
  assert.equal(repeats('It is on the way to you.', 'Put it on the map for us.'), false);
  // A run of words that crosses a full stop is not a repeated phrase.
  assert.equal(repeats('A services company. It works in four markets.', 'An AI-first digital transformation company. It works in four markets.', ['four markets']), false);
  // "Sub-markets" is counted like any other list on the page.
  const counted = page();
  counted.markets.heading.text = 'Two markets and one sub-market';
  assert.deepEqual(run(counted).errors, []);
  counted.markets.heading.text = 'Two markets and sixteen sub-markets';
  refused(run(counted), /markets\.heading says "sixteen sub-markets"; the page lists 1/);
  // A number with a word before the noun is a subset, not a count of the page.
  const sub = page();
  sub.solutions.text.text = 'Two product lines and one product are listed.';
  assert.deepEqual(run(sub).errors, []);
  assert.equal(status(run(page(), truth(), preview), 'not-the-preview-wording'), 'passed');
});

test('a guardrail with no test here is reported as not checked, never as passed', () => {
  const result = run(page());
  assert.equal(result.guardrail_results['guardrail.something-untestable'], 'not_checked');
  assert.equal(result.guardrail_results['guardrail.approved-claims-only'], 'passed');
});

test('a guardrail the CCR does not return for the channel is not applied', () => {
  const t = truth();
  t.bundle.generation.guardrails = t.bundle.generation.guardrails.filter((g) => g.key !== 'guardrail.pricing-visibility');
  const p = page();
  p.solutions.items[1].summary = 'A vehicle tracking bundle with an OBD-II device, per month.';
  const result = run(p, t);
  assert.equal(result.guardrail_results['guardrail.pricing-visibility'], undefined);
  assert.deepEqual(result.errors, []);
});

test('approved messages are copied word for word and cite their record', () => {
  const t = truth();
  t.bundle.records['message.headline'] = { key: 'message.headline', bundle: 'f_message', revision_id: 81, title: 'Headline', fields: { message_type: 'headline', message_text: 'Where we take our customers.' }, references: {}, governance: { sensitivity: 'public' } };
  t.bundle.assembly.references.ref_messages = ['message.headline'];
  t.bundle.meta.records_used.push('f_message:message.headline:81');
  const p = page();
  refused(run(p, t), /headline is ".*"; the assembly's approved headline \(message\.headline\) is "Where we take our customers\."/);
  p.headline = { text: 'Where we take our customers.', sources: [{ ccr_key: 'organization.acme', ccr_revision: 11 }] };
  refused(run(p, t), /headline copies the approved message; it must cite message\.headline/);
});
