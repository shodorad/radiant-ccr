// The generator's own checks, run before the page goes to the site MCP.
//
// The writer returns the page and a trace: for every written field, each
// sentence with the CCR records and fields it states. This file does not
// take the writer's word for any of it:
//
//  - every sentence of every written field must be in the trace;
//  - every cited record must be in the context bundle, with the field named,
//    and listed in that field's sources (and every source must be cited by a
//    sentence: no padding);
//  - every record cited for a slot must be one the spec lets that slot draw
//    on;
//  - every name and number in a sentence must appear in the values it cites;
//  - a sentence the writer marks non_factual may not name, count or say what
//    Radiant is or does: if it does, it is an unsourced claim;
//  - the spec's rules: required sections, copy fields, limits, banned
//    phrases.
//
// The result is the list of problems and the traceability map: one row per
// claim on the page with the record, field, revision and value behind it.

import { citations, generatedFields } from './site-cms.mjs';
import { slotOf } from './spec.mjs';

/** How to write the trace: given to the writer, in Claude Desktop through site_get_home_page_model and in generate-page through its prompt. */
export const TRACE_FORMAT = `trace: an object keyed by the path of every generated field: meta_title, meta_description, eyebrow, headline, summary_line, solutions.heading, solutions.text, enablers.line, markets.heading, markets.text, use_cases.heading, use_cases.text, leadership.heading, leadership.text, careers.heading, careers.text, closing, and each written item summary as solutions.items[i].summary, enablers.items[i].summary, use_cases.items[i].summary (i from 0). The value is a list with one entry per sentence, in order:
  { "sentence": "<the sentence exactly as on the page>", "facts": [{ "ccr_key": "<record key>", "field": "<field name as in the record's fields or references, or title>" }], "non_factual": false }
A sentence that states no fact: "facts": [], "non_factual": true. It may then only invite or direct the reader: no name, no number, nothing about what Radiant is or does.
Cite the field that actually holds what the sentence says. For an item summary, cite the item's own record and field (for example definition or problem_statement). A field's sources list exactly the records its sentences cite (an item may also list the records its own record links to).
Checked before publishing: every sentence is in the trace; every cited record is in the context bundle, has the field, and is one the page spec lets that slot draw on (site_get_page_spec); every name and number in a sentence appears in the values it cites; a count equals what the page lists; the spec's limits and banned phrases; then a second model reads each factual sentence beside the values it cites and refuses any it does not support.`;

const ABBREVIATIONS = /\b(U\.S|Inc|e\.g|i\.e|Dr|St|Ltd|Co|No|vs)\./g;

/** Sentences of a text. Headings and labels with no full stop are one sentence. */
export function sentences(text) {
  const safe = String(text || '').replace(ABBREVIATIONS, (m) => m.replace(/\./g, '․'));
  return safe.split(/(?<=[.!?])\s+(?=["“(]?[A-Z0-9])/).map((s) => s.replace(/․/g, '.').trim()).filter(Boolean);
}

const normal = (text) => String(text).toLowerCase().replace(/[’‘]/g, "'").replace(/[^a-z0-9'%]+/g, ' ').replace(/\s+/g, ' ').trim();

const NUMBER_WORDS = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen', 'twenty', 'hundred', 'thousand', 'million', 'billion'];
const COUNTED = { market: 1, 'sub-market': 1, segment: 1, solution: 1, service: 1, enabler: 1, 'use case': 1, problem: 1, leader: 1, executive: 1, 'senior leader': 1, 'practice leader': 1, group: 1 };
// A sentence that says what the company is or does is a claim, however it is phrased.
const COMPANY_CLAIM = /\b(we|our|radiant|the company)\b[^.!?]*\b(are|is|was|have|has|deliver|delivers|serve|serves|help|helps|support|supports|provide|provides|offer|offers|build|builds|bring|brings|work|works|lead|leads|take|takes|enable|enables|partner|partners|power|powers|drive|drives)\b/i;

/** The value a fact citation points at, as text, or null if the record or field is not there. */
export function factValue(bundle, key, field) {
  const assembly = bundle.assembly || {};
  const r = key === assembly.key ? assembly : bundle.records?.[key];
  if (!r) {
    return null;
  }
  const titles = (v) => [].concat(v).map((k) => (k === assembly.key ? assembly.title : bundle.records?.[k]?.title || k)).join(', ');
  if (field === 'title') {
    return r.title ?? null;
  }
  for (const group of ['fields', 'references', 'governance']) {
    if (r[group] && Object.prototype.hasOwnProperty.call(r[group], field)) {
      const v = r[group][field];
      if (group === 'references') {
        return titles(v);
      }
      return typeof v === 'object' ? JSON.stringify(v) : String(v);
    }
  }
  return null;
}

const revisionOf = (bundle, key) => (key === bundle.assembly?.key ? bundle.assembly.revision_id : bundle.records?.[key]?.revision_id);

/** Names in a sentence: capitalised words, plus the first word when it is not ordinary English. */
export function names(sentence) {
  // A possessive is the name it belongs to: "Radiant Digital's" is "Digital".
  const words = (sentence.match(/[A-Za-z][A-Za-z0-9&.'’-]*[A-Za-z0-9]|[A-Z]/g) || []).map((w) => w.replace(/['’]s$/, ''));
  return words.filter((w, i) => {
    if (!/^[A-Z]/.test(w) && !/[A-Z]/.test(w.slice(1)) && !/\d/.test(w)) {
      return false;
    }
    // The first word is capitalised anyway: it counts as a name only when it
    // looks like one (Cockpit.ai, RAIN, K-12).
    if (i === 0 && !/[A-Z0-9.&-]/.test(w.slice(1))) {
      return false;
    }
    return !FUNCTION_WORDS.has(w.toLowerCase());
  });
}

/**
 * Numbers in a sentence. `noun` is set when the number counts something the
 * page lists ("six senior leaders", "four markets"): such a count is checked
 * against the page, not looked up in a record. "one" alone is a pronoun.
 */
export function numbers(sentence) {
  const out = [];
  const re = new RegExp(`(?<![\\w.])(\\d[\\d,.]*%?|${NUMBER_WORDS.join('|')})(?![\\w])(?=((?:\\s+[a-z][a-z-]*){0,3}))`, 'gi');
  for (const m of sentence.matchAll(re)) {
    const after = (m[2] || '').trim().toLowerCase().split(/\s+/).filter(Boolean);
    let noun = null;
    for (let i = 0; i < after.length && !noun; i++) {
      const one = after[i];
      const two = after.slice(i, i + 2).join(' ');
      noun = [two, one].find((w) => COUNTED[w.replace(/s$/, '')]) || null;
      if (i >= 1 && !noun) {
        break;
      }
    }
    if (/^one$/i.test(m[1]) && !noun) {
      continue;
    }
    out.push({ text: m[1], noun: noun ? noun.replace(/s$/, '') : null, count: Boolean(noun) });
  }
  return out;
}

// Title case capitalises these ("Radiant Digital: The Autonomous Enterprise"); they are not names.
const FUNCTION_WORDS = new Set(['i', 'a', 'an', 'the', 'and', 'or', 'of', 'for', 'to', 'in', 'on', 'at', 'by', 'with', 'from', 'into', 'your', 'our', 'we', 'you', 'its', 'their', 'what', 'where', 'how', 'who', 'why']);

const WORD_VALUE = Object.fromEntries(NUMBER_WORDS.slice(0, 20).map((w, i) => [w, i + 1]));

/** What the page lists, for checking counts. */
function pageCounts(page) {
  const g = page.leadership?.groups || {};
  const segments = (page.markets?.items || []).reduce((n, m) => n + (m.segments || []).length, 0);
  return {
    market: page.markets?.items?.length || 0,
    'sub-market': segments,
    segment: segments,
    solution: page.solutions?.items?.length || 0,
    service: page.enablers?.items?.length || 0,
    enabler: page.enablers?.items?.length || 0,
    'use case': page.use_cases?.items?.length || 0,
    problem: page.use_cases?.items?.length || 0,
    leader: Object.values(g).reduce((n, list) => n + (list || []).length, 0),
    executive: (g.executive || []).length,
    'senior leader': (g.senior || []).length,
    'practice leader': (g.practice || []).length,
    group: Object.values(g).filter((list) => list?.length).length,
  };
}

/**
 * @returns {{ errors: string[], claims: object[], gaps: object[] }}
 */
export function verifyPage({ page, trace, bundle, spec, allowed }) {
  const errors = [];
  const claims = [];
  const gaps = [];
  const traceMap = trace && typeof trace === 'object' ? trace : {};
  const fields = generatedFields(page);
  const known = new Set([bundle.assembly?.key, ...Object.keys(bundle.records || {})]);
  const specOf = Object.fromEntries(spec.sections.map((s) => [s.slot, s]));
  const counts = pageCounts(page);

  // 1. Every sentence of every written field is traced, and checked.
  for (const field of fields) {
    const slot = slotOf(field.path);
    const entries = Array.isArray(traceMap[field.path]) ? traceMap[field.path] : null;
    if (!entries) {
      errors.push(`trace has no entry for ${field.path}. Every written field needs its sentences traced.`);
      continue;
    }
    const traced = new Map(entries.map((e) => [normal(e.sentence || ''), e]));
    const cited = new Set();
    for (const sentence of sentences(field.text)) {
      const entry = traced.get(normal(sentence));
      if (!entry) {
        errors.push(`${field.path}: the sentence "${sentence}" is not in the trace.`);
        continue;
      }
      const facts = Array.isArray(entry.facts) ? entry.facts : [];
      if (!facts.length) {
        const why = [];
        if (!entry.non_factual) {
          why.push('it cites no CCR record and is not marked non_factual');
        }
        if (numbers(sentence).length) {
          why.push('it states a number');
        }
        const named = names(sentence);
        if (named.length) {
          why.push(`it names ${named.join(', ')}`);
        }
        if (COMPANY_CLAIM.test(sentence)) {
          why.push('it says what Radiant is or does');
        }
        if (why.length) {
          errors.push(`${field.path}: unsourced claim "${sentence}": ${why.join('; ')}. Cite the records it states, or say something that states no fact.`);
        }
        claims.push({ path: field.path, slot, sentence, kind: 'non_factual', sources: [] });
        continue;
      }
      const sources = [];
      for (const fact of facts) {
        const value = factValue(bundle, fact.ccr_key, fact.field);
        if (!known.has(fact.ccr_key)) {
          errors.push(`${field.path}: "${sentence}" cites ${fact.ccr_key}, which is not in the context bundle.`);
          continue;
        }
        if (value === null) {
          errors.push(`${field.path}: "${sentence}" cites ${fact.ccr_key}.${fact.field}, which that record does not have.`);
          continue;
        }
        if (allowed?.[slot] && !allowed[slot].has(fact.ccr_key)) {
          errors.push(`${field.path}: cites ${fact.ccr_key}, which the spec does not let ${slot} draw on (${specOf[slot]?.draws_on.join(', ')}).`);
        }
        if (!field.sources.some((s) => s.ccr_key === fact.ccr_key)) {
          errors.push(`${field.path}: the trace cites ${fact.ccr_key} for "${sentence}", but the field's sources do not list it.`);
        }
        cited.add(fact.ccr_key);
        sources.push({ ccr_key: fact.ccr_key, ccr_revision: revisionOf(bundle, fact.ccr_key), field: fact.field, value });
      }
      const haystack = ` ${normal(sources.map((s) => `${s.value} ${bundle.records?.[s.ccr_key]?.title || ''}`).join(' '))} `;
      for (const name of names(sentence)) {
        if (!haystack.includes(` ${normal(name)} `) && !haystack.includes(` ${normal(name).replace(/s$/, '')} `)) {
          errors.push(`${field.path}: "${sentence}" names "${name}", which none of its cited values contain.`);
        }
      }
      for (const n of numbers(sentence)) {
        if (n.count) {
          const stated = WORD_VALUE[n.text.toLowerCase()] ?? Number(n.text);
          if (counts[n.noun] !== undefined && counts[n.noun] !== stated) {
            errors.push(`${field.path}: "${sentence}" says ${n.text} ${n.noun}s; the page lists ${counts[n.noun]}.`);
          }
        }
        else if (!haystack.includes(` ${normal(n.text)} `)) {
          errors.push(`${field.path}: "${sentence}" states "${n.text}", which none of its cited values contain.`);
        }
      }
      claims.push({ path: field.path, slot, sentence, kind: 'factual', sources });
    }
    // An item's own record, and the records it links to (a use case's
    // sub-market and market, which give the card its market label), may be
    // listed without a sentence citing them.
    const own = field.path.match(/\.items\[\d+\]\.summary$/) ? field.sources[0]?.ccr_key : null;
    const linked = new Set();
    for (const k of [own].filter(Boolean)) {
      Object.values(bundle.records?.[k]?.references || {}).flat().forEach((r) => {
        linked.add(r);
        Object.values(bundle.records?.[r]?.references || {}).flat().forEach((rr) => linked.add(rr));
      });
    }
    for (const s of field.sources) {
      if (s.ccr_key !== own && !linked.has(s.ccr_key) && !cited.has(s.ccr_key)) {
        errors.push(`${field.path}: sources list ${s.ccr_key}, but no sentence in the trace states anything from it. Cite only what the text uses.`);
      }
    }
  }

  // 2. Copied values are claims too: names, job titles, the address, the
  // statistic. The site MCP checks each equals its record; here they enter
  // the traceability map.
  for (const c of citations(page)) {
    if (/^(page|recipe)$|\.sources\[/.test(c.path)) {
      continue;
    }
    const r = c.ccr_key === bundle.assembly?.key ? bundle.assembly : bundle.records?.[c.ccr_key];
    claims.push({ path: c.path, slot: slotOf(c.path), sentence: r?.title || c.ccr_key, kind: 'copied', sources: [{ ccr_key: c.ccr_key, ccr_revision: c.ccr_revision, field: 'title', value: r?.title ?? null }] });
  }
  if (page.address?.text) {
    const key = page.address.sources?.[0]?.ccr_key;
    claims.push({ path: 'address', slot: 'address', sentence: page.address.text, kind: 'copied', sources: [{ ccr_key: key, ccr_revision: page.address.sources?.[0]?.ccr_revision, field: 'street_address, city, region', value: page.address.text }] });
  }

  // 3. The spec: sections present or reported, copy fields, limits, banned phrases.
  const omitted = new Map((page.omitted || []).map((o) => [o.section, o.reason]));
  const present = (slot) => {
    const [top, sub] = slot.split('.');
    const v = page[top];
    if (sub === 'items') {
      return Array.isArray(v?.items) && v.items.length > 0;
    }
    if (sub === 'groups') {
      return Object.values(v?.groups || {}).some((g) => g?.length);
    }
    if (sub) {
      return Boolean(v?.[sub]?.text);
    }
    return Array.isArray(v) ? v.length > 0 : Boolean(v && (v.text || v.value || v.length));
  };
  for (const s of spec.sections) {
    const top = s.slot.split('.')[0];
    if (present(s.slot)) {
      continue;
    }
    if (s.gap_allowed && omitted.has(top)) {
      gaps.push({ slot: s.slot, reason: omitted.get(top) });
    }
    else if (s.gap_allowed) {
      errors.push(`${s.slot} is missing and not listed under omitted with a reason.`);
    }
    else {
      errors.push(`${s.slot} is missing. The spec requires it${omitted.has(top) ? ` (the writer gave: ${omitted.get(top)})` : ''}.`);
    }
  }
  for (const field of fields) {
    const s = specOf[slotOf(field.path)];
    if (s?.max && field.text.length > s.max) {
      errors.push(`${field.path} is ${field.text.length} characters; the spec allows ${s.max}. Say less.`);
    }
    for (const phrase of spec.banned) {
      if (normal(field.text).includes(normal(phrase))) {
        errors.push(`${field.path} uses "${phrase}", which the spec does not allow on this page.`);
      }
    }
  }
  return { errors, claims, gaps };
}

/** Coverage numbers for the run report. */
export function coverage(claims) {
  const factual = claims.filter((c) => c.kind === 'factual');
  const copied = claims.filter((c) => c.kind === 'copied');
  return {
    sentences_written: claims.filter((c) => c.kind !== 'copied').length,
    factual_sentences: factual.length,
    factual_traced: factual.filter((c) => c.sources.length).length,
    non_factual_sentences: claims.filter((c) => c.kind === 'non_factual').length,
    copied_values: copied.length,
    records_cited: new Set(claims.flatMap((c) => c.sources.map((s) => s.ccr_key))).size,
  };
}
