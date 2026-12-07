// The generator's own checks: the spec parser and the sentence-level trace.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { allowedKeys, parseSpec, slotOf } from './spec.mjs';
import { names, numbers, sentences, verifyPage } from './trace-check.mjs';

const homeSpec = () => parseSpec(readFileSync(new URL('../specs/home.md', import.meta.url), 'utf8'), 'home');

test('the home spec parses: settings, sections in order, rules and banned phrases', () => {
  const spec = homeSpec();
  assert.equal(spec.settings.assembly, 'home_page.radiant-digital');
  assert.equal(spec.sections[0].slot, 'meta_title');
  assert.equal(spec.sections.find((s) => s.slot === 'headline').mode, 'copy');
  assert.equal(spec.sections.find((s) => s.slot === 'stat').gap_allowed, true);
  assert.equal(spec.sections.find((s) => s.slot === 'eyebrow').max, 30);
  assert.ok(spec.banned.includes('digital transformation'));
  assert.ok(spec.rules.length >= 5);
});

test('slots and sentences', () => {
  assert.equal(slotOf('solutions.items[2].summary'), 'solutions.items');
  assert.deepEqual(sentences('Radiant Digital acquired Beacon Systems, Inc. (BeaconGov). It serves U.S. K-12 schools.'), ['Radiant Digital acquired Beacon Systems, Inc. (BeaconGov).', 'It serves U.S. K-12 schools.']);
  assert.deepEqual(names('Cockpit.ai connects data for Federal agencies.'), ['Cockpit.ai', 'Federal']);
  assert.deepEqual(names('Problems our markets face'), []);
  assert.deepEqual(names("Radiant Digital's solutions bring customers there."), ['Digital']);
  assert.deepEqual(names('Radiant Digital: The Autonomous Enterprise'), ['Digital', 'Autonomous', 'Enterprise']);
  assert.deepEqual(numbers('Four markets and 16 sub-markets, 50% faster.').map((n) => [n.text, n.count]), [['Four', true], ['16', true], ['50%', false]]);
  assert.deepEqual(numbers('Two executives, six senior leaders and five practice leaders.').map((n) => [n.text, n.noun]), [['Two', 'executive'], ['six', 'senior leader'], ['five', 'practice leader']]);
  assert.deepEqual(numbers('Records audit data for each one.'), []);
});

// A tiny bundle and spec, invented for the test.
const bundle = {
  assembly: { key: 'home_page.acme', revision_id: 5, title: 'Acme home', references: { ref_solutions: ['solution.a'], ref_theme: 'message.theme' } },
  records: {
    'solution.a': { key: 'solution.a', bundle: 'd_solution', revision_id: 7, title: 'Alpha', fields: { definition: 'Routes AI requests and records audit data.' }, references: {} },
    'message.theme': { key: 'message.theme', bundle: 'f_message', revision_id: 8, title: 'Theme', fields: { message_text: 'Autonomous Enterprise' }, references: {} },
    'solution.z': { key: 'solution.z', bundle: 'd_solution', revision_id: 9, title: 'Zed', fields: { definition: 'Something else.' }, references: {} },
  },
};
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
| solutions.text | write | x | ref_solutions, ref_theme | 80 | plain | no |
| stat | copy | x | ref_featured_claim | 12 | | yes |
## Not on this page
- digital transformation
`);
const pageWith = (text, sources = [{ ccr_key: 'solution.a', ccr_revision: 7 }]) => ({ solutions: { text: { text, sources } }, omitted: [{ section: 'stat', reason: 'no claim' }] });
const traceOf = (entries) => ({ 'solutions.text': entries });
const verify = (page, trace) => verifyPage({ page, trace, bundle, spec, allowed: allowedKeys(spec, bundle) });

test('a traced, grounded sentence passes and enters the map', () => {
  const r = verify(pageWith('Alpha routes AI requests.'), traceOf([{ sentence: 'Alpha routes AI requests.', facts: [{ ccr_key: 'solution.a', field: 'definition' }] }]));
  assert.deepEqual(r.errors, []);
  assert.equal(r.claims[0].sources[0].value, 'Routes AI requests and records audit data.');
  assert.deepEqual(r.gaps, [{ slot: 'stat', reason: 'no claim' }]);
});

test('an untraced sentence, a padded source and an ungrounded name are refused', () => {
  const r = verify(pageWith('Alpha routes AI requests. Trusted by NASA.', [{ ccr_key: 'solution.a', ccr_revision: 7 }, { ccr_key: 'message.theme', ccr_revision: 8 }]),
    traceOf([{ sentence: 'Alpha routes AI requests.', facts: [{ ccr_key: 'solution.a', field: 'definition' }] }]));
  assert.ok(r.errors.some((e) => /"Trusted by NASA\." is not in the trace/.test(e)));
  assert.ok(r.errors.some((e) => /sources list message\.theme, but no sentence/.test(e)));
  const r2 = verify(pageWith('Alpha serves NASA.'), traceOf([{ sentence: 'Alpha serves NASA.', facts: [{ ccr_key: 'solution.a', field: 'definition' }] }]));
  assert.ok(r2.errors.some((e) => /names "NASA", which none of its cited values contain/.test(e)));
});

test('a claim marked non_factual is an unsourced claim', () => {
  const r = verify(pageWith('We help 40 agencies.', []), traceOf([{ sentence: 'We help 40 agencies.', facts: [], non_factual: true }]));
  assert.ok(r.errors.some((e) => /unsourced claim "We help 40 agencies\.": it states a number; it says what Radiant is or does/.test(e)));
  const ok = verify(pageWith('Start a conversation.', []), traceOf([{ sentence: 'Start a conversation.', facts: [], non_factual: true }]));
  assert.deepEqual(ok.errors, []);
  const invite = verify(pageWith('Tell us where you want to take your organization.', []), traceOf([{ sentence: 'Tell us where you want to take your organization.', facts: [], non_factual: true }]));
  assert.deepEqual(invite.errors, []);
  const claim = verify(pageWith('Our teams build platforms.', []), traceOf([{ sentence: 'Our teams build platforms.', facts: [], non_factual: true }]));
  assert.ok(claim.errors.some((e) => /it says what Radiant is or does/.test(e)));
});

test('the spec decides which records a slot may cite, its limit and its banned phrases', () => {
  const r = verify(pageWith('Zed does something else in digital transformation for everyone at once, at length.', [{ ccr_key: 'solution.z', ccr_revision: 9 }]),
    traceOf([{ sentence: 'Zed does something else in digital transformation for everyone at once, at length.', facts: [{ ccr_key: 'solution.z', field: 'definition' }] }]));
  assert.ok(r.errors.some((e) => /cites solution\.z, which the spec does not let solutions\.text draw on/.test(e)));
  assert.ok(r.errors.some((e) => /is \d+ characters; the spec allows 80/.test(e)));
  assert.ok(r.errors.some((e) => /uses "digital transformation"/.test(e)));
});

test('a required section that is missing fails; an allowed gap must give a reason', () => {
  const r = verify({ omitted: [] }, {});
  assert.ok(r.errors.some((e) => /solutions\.text is missing\. The spec requires it/.test(e)));
  assert.ok(r.errors.some((e) => /stat is missing and not listed under omitted/.test(e)));
});

test('a count must equal what the page lists', () => {
  const p = pageWith('Alpha is one of two solutions.');
  p.solutions.items = [{ name: 'Alpha', ccr_key: 'solution.a', ccr_revision: 7 }];
  const r = verify(p, traceOf([{ sentence: 'Alpha is one of two solutions.', facts: [{ ccr_key: 'solution.a', field: 'definition' }] }]));
  assert.ok(r.errors.some((e) => /says two solutions; the page lists 1/.test(e)));
});
