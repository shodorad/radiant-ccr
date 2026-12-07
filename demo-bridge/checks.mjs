// What the publish server checks against the CCR before it writes a page.
//
// The model brings the page and says which records each line came from. This
// file does not take its word: it reads the same context bundle from the CCR
// and checks the page against it. Nothing here writes copy and nothing here
// is sent to the model except the list of problems.
//
// Checks that carry a guardrail key follow that guardrail's severity in the
// CCR (block output, require human review, warn). A guardrail the CCR does
// not return for this channel is not applied. Guardrails with no mechanical
// test here are reported as "not_checked", never as "passed".

import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { SECTIONS, citations, generatedFields } from './site-cms.mjs';
import { HERE } from './local.mjs';

export const SCOPE = { channel: 'corporate-website', use: 'public' };
const PLACEHOLDER = /^\s*(PLACEHOLDER|\[MOCK\]|\[ASSUMED\])/i;

/** Reads from the CCR what the page will be checked against. */
export async function loadTruth(ccr, page) {
  const args = { assembly_key: page.ccr_key, ...SCOPE };
  if (page.recipe?.ccr_key) {
    args.recipe_key = page.recipe.ccr_key;
  }
  const bundle = await ccr.tool('ccr_get_context_bundle', args);
  const org = bundle.assembly?.references?.ref_org;
  const claims = org ? await ccr.tool('ccr_list_claims', { subject_key: org, ...SCOPE }) : { claims: [] };
  return { bundle, claims: claims.claims || [] };
}

/** "field | what to write | source bundles" lines of the recipe, by field. */
export function recipeRules(recipe) {
  const rules = new Map();
  for (const line of recipe?.fields?.sections || []) {
    const [field, what, sources] = String(line).split('|').map((part) => part.trim());
    if (field) {
      rules.set(field, { what: what || '', bundles: (sources || '').split(',').map((b) => b.trim()).filter(Boolean) });
    }
  }
  return rules;
}

/** The order the recipe lists the body sections in. */
export function recipeSectionOrder(recipe) {
  const order = [];
  for (const field of recipeRules(recipe).keys()) {
    const section = field.split('.')[0];
    if (SECTIONS.includes(section) && !order.includes(section)) {
      order.push(section);
    }
  }
  return order;
}

const NUMBER_WORDS = { one: 1, two: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9, ten: 10, eleven: 11, twelve: 12, thirteen: 13, fourteen: 14, fifteen: 15, sixteen: 16, seventeen: 17, eighteen: 18, nineteen: 19, twenty: 20 };
// A number directly before the noun. "Two platform solutions" is a subset and is not compared.
const COUNT = new RegExp(`\\b(\\d+|${Object.keys(NUMBER_WORDS).join('|')})\\s+(markets?|sub-markets?|segments?|solutions?|services?|enablers?|leaders?|use cases?)\\b`, 'gi');
const STATISTIC = /\d[\d.,]*\s?(?:%|percent\b|×)|\b\d[\d.,]*\s?x\b|\b\d+(?:\s+times\b|-fold\b)|\b(?:two|three|four|five|six|seven|eight|nine|ten)\s+times\b|\btwice\b|\b(?:doubl|tripl|halv)(?:e|es|ed|ing)\b/gi;
const PRICE = /[$€£₹]\s?\d|\b\d[\d,.]*\s?(?:USD|dollars?|rupees|euros?)\b|\bper\s+(?:month|year|seat|device|user)\b/gi;
const RANKING = /\b(?:leading(?!\s+to\b)|leader in|market leader|best(?!\s+practices?\b)|world-class|top-tier|top-rated|number one|#1|largest|fastest|most trusted|award-winning|unmatched|unparalleled|industry-leading|first-of-its-kind)\b/gi;
const CONTRAST = [
  /\bnot\s+(?:just|only|merely|simply)\b/i,
  /,\s+not\s+(?:a|an|the|just|only|another|more|by|with|for|in|on|as|your|our)\b/i,
  /\bnot\b[^.;:!?]{1,60}\bbut\b/i,
  /\b(?:rather than|instead of)\b/i,
  /\b(?:isn't|aren't|is not|are not|wasn't|don't|doesn't|no longer)\b[^.;:!?]{1,60}[,;]\s*(?:it's|it is|they're|they are|we|but)\b/i,
];

const normal = (text) => String(text).toLowerCase().replace(/[’‘]/g, "'").replace(/[^a-z0-9'%× ]+/g, ' ').replace(/\s+/g, ' ').trim();

/** Sentences from the design preview, kept only to prove the page does not repeat them. */
export function previewCorpus() {
  const file = join(HERE, 'preview-copy.json');
  if (!existsSync(file)) {
    return [];
  }
  return JSON.parse(readFileSync(file, 'utf8')).sentences || [];
}

/**
 * The words `text` shares with `sentence`, or null: the whole of a short
 * sentence, or RUN words in a row of a longer one (at least two of them
 * longer than three letters, so a run of small words does not count).
 *
 * `names` are record titles (markets, services, people). A run of copied
 * names is a fact, not wording, so names are taken out of both sides first:
 * listing the four markets in the order the preview happened to list them is
 * not a repeat of the preview.
 */
const RUN = 4;

export function repeated(text, sentence, names = []) {
  const mask = (value) => {
    let out = ` ${normal(value)} `;
    for (const name of names) {
      out = out.split(` ${name} `).join(' | ');
    }
    return out.trim().split(' ').filter(Boolean);
  };
  const whole = mask(sentence);
  if (whole.length <= RUN) {
    return mask(text).join(' ') === whole.join(' ') && !whole.includes('|') ? whole.join(' ') : null;
  }
  // One sentence at a time on both sides: a run of words that crosses a
  // full stop is two thoughts, not a repeated phrase.
  const sentences = (value) => String(value).split(/[.!?]+(?:\s+|$)/).map(mask).filter((words) => words.length);
  const haystacks = sentences(text).map((words) => ` ${words.join(' ')} `);
  for (const b of sentences(sentence)) {
    for (let i = 0; i + RUN <= b.length; i++) {
      const window = b.slice(i, i + RUN);
      if (!window.includes('|') && window.filter((word) => word.length > 3).length >= 2 && haystacks.some((h) => h.includes(` ${window.join(' ')} `))) {
        return window.join(' ');
      }
    }
  }
  return null;
}

export const repeats = (text, sentence, names = []) => repeated(text, sentence, names) !== null;

/** Record titles in a bundle, longest first, for `repeated`. */
export function recordNames(bundle) {
  const titles = Object.values(bundle?.records || {}).map((r) => normal(r.title || '')).filter((t) => t.length > 2);
  return [...new Set(titles)].sort((x, y) => y.length - x.length);
}

/**
 * Checks the page against what the CCR returned.
 *
 * @returns {{errors: string[], warnings: string[], review: string[], checks: object[], guardrail_results: object}}
 *   `errors` stop the publish. `checks` is one row per check, for the page's
 *   review notes and the rendition log.
 */
export function checkPage(page, truth, options = {}) {
  const { bundle, claims } = truth;
  const records = bundle.records || {};
  const assembly = bundle.assembly || {};
  const generation = bundle.generation || {};
  const voice = generation.brand_voice;
  const guardrails = new Map((generation.guardrails || []).map((g) => [g.key, g]));
  const fields = generatedFields(page);
  const errors = [];
  const warnings = [];
  const review = [];
  const checks = [];

  const record = (key) => (key === assembly.key ? assembly : records[key]);
  const record_text = (key) => {
    const r = record(key);
    return r ? normal(JSON.stringify([r.title, r.fields])) : '';
  };
  const row = (id, problems, { guardrail, passed, skipped } = {}) => {
    let status = 'passed';
    let detail = passed || '';
    if (skipped) {
      status = 'not_checked';
      detail = skipped;
    }
    else if (problems.length) {
      const severity = guardrail ? guardrails.get(guardrail)?.fields?.severity : 'block_output';
      if (severity === 'warn') {
        status = 'warned';
        warnings.push(...problems);
      }
      else if (severity === 'require_human_review') {
        status = 'needs_review';
        review.push(...problems);
      }
      else {
        status = 'blocked';
        errors.push(...problems);
      }
      detail = problems.join(' ');
    }
    checks.push({ id, guardrail: guardrail || null, status, detail });
  };
  const applies = (key) => guardrails.has(key);

  // 1. Every cited record is in the bundle, at the revision cited.
  {
    const known = new Map();
    for (const line of bundle.meta?.records_used || []) {
      const [, key, revision] = String(line).match(/^[^:]+:(.+):(\d+)$/) || [];
      if (key) {
        known.set(key, Number(revision));
      }
    }
    const excluded = new Map((bundle.excluded || []).map((e) => [e.key, e.test]));
    const problems = [];
    const cited = citations(page);
    for (const c of cited) {
      if (typeof c.ccr_key !== 'string') {
        continue;
      }
      if (excluded.has(c.ccr_key)) {
        problems.push(`${c.path} cites ${c.ccr_key}, which the CCR excludes from this page (failed test: ${excluded.get(c.ccr_key)}).`);
      }
      else if (!known.has(c.ccr_key)) {
        problems.push(`${c.path} cites ${c.ccr_key}, which is not in the CCR's context bundle for ${assembly.key}.`);
      }
      else if (known.get(c.ccr_key) !== c.ccr_revision) {
        problems.push(`${c.path} cites ${c.ccr_key} revision ${c.ccr_revision}; the CCR's current revision is ${known.get(c.ccr_key)}.`);
      }
    }
    row('sources-in-the-ccr', problems, { passed: `${cited.length} citations looked up in the CCR's context bundle; all present at the revision cited.` });
  }

  // 2. The recipe: the right recipe, the right kinds of source, the right order.
  const recipe = generation.render_recipe;
  {
    const problems = [];
    if (!recipe) {
      problems.push('The CCR returned no approved render recipe for this page.');
    }
    else if (page.recipe?.ccr_key !== recipe.key) {
      problems.push(`recipe names ${page.recipe?.ccr_key}; the CCR's recipe for this page is ${recipe.key}.`);
    }
    else {
      const rules = recipeRules(recipe);
      let ruled = 0;
      for (const field of fields) {
        const rule = rules.get(field.group || field.path);
        if (!rule || !rule.bundles.length) {
          continue;
        }
        ruled++;
        for (const source of field.sources) {
          const r = record(source.ccr_key);
          if (r && !rule.bundles.includes(r.bundle)) {
            problems.push(`${field.path} cites ${source.ccr_key} (${r.bundle}); the recipe allows ${rule.bundles.join(', ')} for this field.`);
          }
        }
      }
      const wanted = recipeSectionOrder(recipe).filter((section) => page[section]);
      const given = (page.section_order || SECTIONS).filter((section) => page[section]);
      if (wanted.length && wanted.join() !== given.join()) {
        problems.push(`section_order is ${given.join(', ')}; the recipe lists the sections as ${wanted.join(', ')}.`);
      }
      row('recipe-followed', problems, { passed: `${recipe.key} version ${recipe.fields?.recipe_version}: ${ruled} generated fields cite only the kinds of record their recipe line names; sections in recipe order.` });
    }
    if (!recipe || page.recipe?.ccr_key !== recipe?.key) {
      row('recipe-followed', problems);
    }
  }

  // 3. Copied values equal their record.
  {
    const problems = [];
    const refs = assembly.references || {};
    const list = (value) => [].concat(value || []);
    const same = (path, value, expected, what) => {
      if ((value ?? '') !== (expected ?? '')) {
        problems.push(`${path} is "${value}"; the record's ${what} is "${expected ?? ''}". Copy it exactly.`);
      }
    };
    const inOrder = (path, keys, field) => {
      const allowed = list(refs[field]);
      const stray = keys.filter((key) => !allowed.includes(key));
      if (stray.length) {
        problems.push(`${path} lists ${stray.join(', ')}, which the assembly's ${field} does not.`);
        return;
      }
      const positions = keys.map((key) => allowed.indexOf(key));
      if (positions.some((p, i) => i > 0 && p < positions[i - 1])) {
        problems.push(`${path} is not in the order the assembly's ${field} gives.`);
      }
    };
    const named = (items, path) => (items || []).forEach((item, i) => {
      const r = record(item.ccr_key);
      if (r) {
        same(`${path}[${i}].name`, item.name, r.title, 'title');
      }
    });

    named(page.solutions?.items, 'solutions.items');
    inOrder('solutions.items', (page.solutions?.items || []).map((x) => x.ccr_key), 'ref_solutions');
    (page.solutions?.items || []).forEach((item, i) => {
      const r = record(item.ccr_key);
      const isPlaceholder = PLACEHOLDER.test(r?.fields?.definition || '');
      if (isPlaceholder && (!item.placeholder || item.summary)) {
        problems.push(`solutions.items[${i}] (${item.ccr_key}) has a placeholder definition: send placeholder: true and no summary.`);
      }
      if (!isPlaceholder && item.placeholder) {
        problems.push(`solutions.items[${i}] (${item.ccr_key}) is marked placeholder, and its record has a definition.`);
      }
    });
    named(page.enablers?.items, 'enablers.items');
    inOrder('enablers.items', (page.enablers?.items || []).map((x) => x.ccr_key), 'ref_services');
    named(page.markets?.items, 'markets.items');
    inOrder('markets.items', (page.markets?.items || []).map((x) => x.ccr_key), 'ref_markets_featured');
    // A sub-market is a d_sub_market record that names its market. (A market
    // with a parent market, the spec's older form, is read the same way.)
    const marketOf = (key) => record(key)?.references?.ref_market || record(key)?.references?.ref_parent_market;
    (page.markets?.items || []).forEach((market, i) => {
      if (marketOf(market.ccr_key)) {
        problems.push(`markets.items[${i}] (${market.ccr_key}) is a sub-market of ${marketOf(market.ccr_key)}; list it under that market, in its segments.`);
      }
      named(market.segments, `markets.items[${i}].segments`);
      inOrder(`markets.items[${i}].segments`, (market.segments || []).map((x) => x.ccr_key), 'ref_sub_markets');
      (market.segments || []).forEach((segment, j) => {
        if (record(segment.ccr_key) && marketOf(segment.ccr_key) !== market.ccr_key) {
          problems.push(`markets.items[${i}].segments[${j}] (${segment.ccr_key}) belongs to market ${marketOf(segment.ccr_key) || 'none'}, not ${market.ccr_key}.`);
        }
      });
    });
    named(page.use_cases?.items, 'use_cases.items');
    inOrder('use_cases.items', (page.use_cases?.items || []).map((x) => x.ccr_key), 'ref_use_cases');
    (page.use_cases?.items || []).forEach((item, i) => {
      const r = record(item.ccr_key);
      if (!r || !item.market) {
        return;
      }
      const names = list(r.references?.ref_markets).flatMap((key) => [record(key)?.title, record(marketOf(key))?.title]).filter(Boolean);
      if (!names.includes(item.market)) {
        problems.push(`use_cases.items[${i}].market is "${item.market}"; the record's markets are ${names.join(', ') || 'not in the bundle'}.`);
      }
    });
    for (const [group, field] of [['executive', 'ref_executives'], ['senior', 'ref_senior_leaders'], ['practice', 'ref_practice_leaders']]) {
      const leaders = page.leadership?.groups?.[group] || [];
      named(leaders, `leadership.groups.${group}`);
      inOrder(`leadership.groups.${group}`, leaders.map((x) => x.ccr_key), field);
      leaders.forEach((leader, i) => {
        const r = record(leader.ccr_key);
        if (r) {
          same(`leadership.groups.${group}[${i}].job_title`, leader.job_title, r.fields?.job_title, 'job title');
        }
      });
    }
    if (page.address) {
      const location = record(page.address.sources?.[0]?.ccr_key);
      if (location?.bundle !== 'd_location') {
        problems.push('address must cite the headquarters location record.');
      }
      else {
        same('address.text', page.address.text, [location.fields?.street_address, location.fields?.city, location.fields?.region].filter(Boolean).join(', '), 'street address, city, region');
      }
    }
    if (page.stat) {
      const claim = record(page.stat.ccr_key);
      const featured = list(refs.ref_featured_claim);
      if (!claim || claim.bundle !== 'f_claim' || !featured.includes(page.stat.ccr_key)) {
        problems.push(`stat must be the assembly's featured claim (${featured.join(', ') || 'none passes the filter'}).`);
      }
      else {
        const statement = normal(claim.fields?.claim_statement || '');
        if (normal(`${page.stat.value} ${page.stat.label}`) !== statement) {
          problems.push(`stat.value and stat.label together must be the claim's statement, verbatim: "${claim.fields?.claim_statement}".`);
        }
        same('stat.qualifier', page.stat.qualifier || '', claim.fields?.claim_qualifier || '', 'qualifier');
      }
    }
    // Approved messages the assembly references are copied word for word:
    // headline from the headline message, summary_line from the supporting
    // statement, each citing its message record.
    const messages = list(refs.ref_messages).map((key) => record(key)).filter(Boolean);
    for (const [path, type] of [['headline', 'headline'], ['summary_line', 'supporting_statement']]) {
      const message = messages.find((m) => m.bundle === 'f_message' && m.fields?.message_type === type);
      if (!message) {
        continue;
      }
      if ((page[path]?.text ?? '') !== message.fields.message_text) {
        problems.push(`${path} is "${page[path]?.text ?? ''}"; the assembly's approved ${type.replace('_', ' ')} (${message.key}) is "${message.fields.message_text}". Copy it word for word.`);
      }
      else if (!(page[path].sources || []).some((source) => source.ccr_key === message.key)) {
        problems.push(`${path} copies the approved message; it must cite ${message.key}.`);
      }
    }
    (page.clients || []).forEach((client, i) => {
      const r = record(client.ccr_key);
      const clientRecord = r?.bundle === 'f_client_reference' ? record(r.references?.ref_client) : r;
      if (clientRecord) {
        same(`clients[${i}].name`, client.name, clientRecord.title, 'title');
      }
    });
    row('copied-values', problems, { passed: 'Names, job titles, sub-markets, order, the address, the statistic and the approved messages equal their CCR records.' });
  }

  // 4. Figures. Guardrail: approved claims only.
  {
    const counts = {
      market: page.markets?.items?.length || 0,
      segment: (page.markets?.items || []).reduce((n, m) => n + (m.segments || []).length, 0),
      'sub-market': (page.markets?.items || []).reduce((n, m) => n + (m.segments || []).length, 0),
      solution: page.solutions?.items?.length || 0,
      service: page.enablers?.items?.length || 0,
      enabler: page.enablers?.items?.length || 0,
      leader: Object.values(page.leadership?.groups || {}).reduce((n, g) => n + g.length, 0),
      'use case': page.use_cases?.items?.length || 0,
    };
    const statistics = [];
    const problems = [];
    for (const field of fields) {
      let rest = field.text;
      for (const match of field.text.matchAll(STATISTIC)) {
        statistics.push(`${field.path} states "${match[0].trim()}": a statistic in running text cannot carry its source link. Statistics go in the stat block only, from an approved claim.`);
      }
      rest = rest.replace(STATISTIC, ' ');
      for (const match of rest.matchAll(COUNT)) {
        const stated = NUMBER_WORDS[match[1].toLowerCase()] ?? Number(match[1]);
        const noun = match[2].toLowerCase().replace(/s$/, '');
        if (counts[noun] !== stated) {
          problems.push(`${field.path} says "${match[0]}"; the page lists ${counts[noun]}.`);
        }
      }
      rest = rest.replace(COUNT, ' ');
      const sourceText = field.sources.map((source) => record_text(source.ccr_key)).join(' ');
      for (const match of rest.matchAll(/\d[\d,.]*\d|\d/g)) {
        if (!sourceText.includes(normal(match[0]))) {
          problems.push(`${field.path} states "${match[0]}"; no record cited for this field contains it.`);
        }
      }
      for (const match of field.text.matchAll(RANKING)) {
        if (!sourceText.includes(normal(match[0]))) {
          problems.push(`${field.path} says "${match[0]}": a ranking or comparative needs an approved claim, and no record cited for this field says it.`);
        }
      }
    }
    const approved = claims.length;
    if (applies('guardrail.approved-claims-only')) {
      row('figures-and-counts', problems, { guardrail: 'guardrail.approved-claims-only', passed: `${fields.length} generated texts scanned: every figure is in a cited record, every count equals the page, no ranking without a record. Approved claims for this channel: ${approved}.` });
    }
    if (applies('guardrail.web-statistics-link-to-source')) {
      const statProblems = [...statistics];
      if (page.stat) {
        const claim = record(page.stat.ccr_key);
        const links = [].concat(claim?.governance?.source || [], ...[].concat(claim?.references?.ref_metrics || []).map((key) => record(key)?.governance?.source || []));
        if (!links.includes(page.stat.source_url)) {
          statProblems.push(`stat.source_url is not the source the CCR holds for ${page.stat.ccr_key} (${links.join(', ') || 'none'}).`);
        }
      }
      row('statistics-link-to-source', statProblems, { guardrail: 'guardrail.web-statistics-link-to-source', passed: page.stat ? 'The statistic carries the source link its CCR claim holds; no statistic in running text.' : 'No statistic on the page and none in running text.' });
    }
    else if (statistics.length) {
      row('statistics-link-to-source', statistics);
    }
  }

  // 5. Brand voice: prohibited vocabulary (a guardrail) and style rules.
  {
    const banned = voice?.fields?.vocab_prohibited || [];
    const problems = [];
    for (const field of fields) {
      for (const word of banned) {
        const stem = String(word).toLowerCase().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const pattern = new RegExp(`\\b${stem.replace(/e$/, '')}(?:e|es|ed|ing|s)?\\b|\\b${stem}\\b`, 'i');
        if (pattern.test(field.text)) {
          problems.push(`${field.path} uses "${word}", which the brand voice prohibits.`);
        }
      }
    }
    if (applies('guardrail.prohibited-vocabulary')) {
      row('prohibited-vocabulary', problems, voice
        ? { guardrail: 'guardrail.prohibited-vocabulary', passed: `${fields.length} generated texts scanned for ${banned.length} prohibited words (${banned.join(', ')}).` }
        : { guardrail: 'guardrail.prohibited-vocabulary', skipped: 'The CCR returned no brand voice for this page.' });
    }
    const style = (voice?.fields?.style_rules || []).join(' ');
    const styleProblems = [];
    const tested = [];
    if (/em dash/i.test(style)) {
      tested.push('no em dashes');
      fields.filter((f) => /—/.test(f.text)).forEach((f) => styleProblems.push(`${f.path} contains an em dash; the brand voice does not allow them.`));
    }
    if (/contrast/i.test(style)) {
      tested.push('no contrast statements');
      fields.filter((f) => CONTRAST.some((p) => p.test(f.text))).forEach((f) => styleProblems.push(`${f.path} reads as a contrast statement ("not X, but Y"); the brand voice does not allow them. Say what it is.`));
    }
    row('brand-voice-style', styleProblems, tested.length
      ? { passed: `${voice.key}: ${tested.join('; ')}, in ${fields.length} generated texts.` }
      : { skipped: 'The brand voice has no style rule this server can test.' });
  }

  // 6. Client naming.
  if (applies('guardrail.client-naming')) {
    const names = (bundle.excluded || []).filter((e) => e.bundle === 'd_client' && !e.key.startsWith('client.anonymized-')).map((e) => e.key.replace(/^client\./, '').replace(/-/g, ' '));
    const problems = [];
    for (const field of fields) {
      names.filter((name) => normal(field.text).includes(name)).forEach((name) => problems.push(`${field.path} names "${name}", a client the CCR excludes from this page.`));
    }
    (page.clients || []).forEach((client, i) => {
      if (record(client.ccr_key)?.anonymized) {
        problems.push(`clients[${i}] is an anonymized client and may appear only by its anonymized label.`);
      }
    });
    row('client-naming', problems, (names.length || (page.clients || []).length)
      ? { guardrail: 'guardrail.client-naming', passed: `${(page.clients || []).length} clients listed, all in the bundle; text scanned for ${names.length} excluded client names.` }
      : { guardrail: 'guardrail.client-naming', skipped: 'The page lists no clients and the bundle names none to scan for.' });
  }

  // 7. Pricing.
  if (applies('guardrail.pricing-visibility')) {
    const problems = [];
    for (const field of fields) {
      const hasPackage = field.sources.some((source) => record(source.ccr_key)?.bundle === 'd_package');
      for (const match of field.text.matchAll(PRICE)) {
        if (!hasPackage) {
          problems.push(`${field.path} states a price ("${match[0].trim()}") and cites no package record.`);
        }
      }
    }
    row('pricing', problems, { guardrail: 'guardrail.pricing-visibility', passed: `No price in ${fields.length} generated texts.` });
  }

  // 8. Federal sensitivity.
  if (applies('guardrail.federal-sensitivity')) {
    const restricted = [...new Set(citations(page).filter((c) => record(c.ccr_key)?.governance?.sensitivity === 'restricted').map((c) => c.ccr_key))];
    row('federal-sensitivity', restricted.map((key) => `${key} is restricted: the page needs human review and may not go to a public channel.`), { guardrail: 'guardrail.federal-sensitivity', passed: 'No cited record is restricted.' });
  }

  // 9. Brand separation (Tracklynk and Radiant).
  if (applies('guardrail.brand-separation')) {
    const problems = [];
    const notes = new Set();
    for (const field of fields) {
      for (const source of field.sources) {
        const r = record(source.ccr_key);
        if (r?.governance?.owning_org !== 'organization.tracklynk') {
          continue;
        }
        if (r.bundle === 'd_product') {
          notes.add(`${source.ccr_key} is a Tracklynk product shown from its own record; the rule names product line records only. Lam to confirm.`);
        }
        else if (r.bundle !== 'd_product_line') {
          problems.push(`${field.path} cites ${source.ccr_key} (${r.bundle}), a Tracklynk record. A Radiant page may use Tracklynk's product line record only.`);
        }
      }
    }
    row('brand-separation', problems, { guardrail: 'guardrail.brand-separation', passed: ['No Tracklynk messaging, feature or claim record is cited.', ...notes].join(' ') });
  }

  // 10. The page does not repeat the design preview's wording.
  {
    const corpus = options.preview ?? previewCorpus();
    const names = recordNames(bundle);
    const problems = [];
    for (const field of fields) {
      const words = corpus.map((sentence) => repeated(field.text, sentence, names)).find(Boolean);
      if (words) {
        problems.push(`${field.path} repeats wording from the design preview ("${words}"). Write it from the cited records, in other words.`);
      }
    }
    row('not-the-preview-wording', problems, corpus.length
      ? { passed: `${fields.length} generated texts compared with ${corpus.length} sentences from the design preview (record names set aside); none repeated.` }
      : { skipped: 'preview-copy.json is not present.' });
  }

  // Every guardrail the CCR returned gets a result, tested or not.
  const guardrail_results = {};
  for (const key of guardrails.keys()) {
    const check = checks.find((c) => c.guardrail === key);
    guardrail_results[key] = check ? check.status : 'not_checked';
  }
  if (voice) {
    guardrail_results[`${voice.key}:style`] = checks.find((c) => c.id === 'brand-voice-style')?.status || 'not_checked';
  }
  return { errors, warnings, review, checks, guardrail_results };
}
