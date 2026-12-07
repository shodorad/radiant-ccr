// The website CMS side of the publish server: the page shape, its limits,
// the structural checks and the JSON:API calls. Kept apart from the MCP
// wiring in site.mjs so it can be tested directly. The checks that need the
// CCR (are the cited records real, are the figures approved) are in
// checks.mjs.

// The template's limits, in characters. They belong to the website CMS: the
// CCR's channel spec repeats them for the writer, and this is where they are
// enforced.
export const LIMITS = {
  meta_title: 60,
  meta_description: 155,
  eyebrow: 60,
  headline: 70,
  heading: 60,
  paragraph: 180,
  line: 120,
  summary: 160,
  job_title: 120,
  name: 80,
  stat_value: 12,
};

export const GROUPS = { executive: 'Executive Leaders', senior: 'Senior & Business Leaders', practice: 'Practice Leaders' };

// The body sections a render recipe may reorder. The hero, the summary line,
// the statistic and the client strip stay at the top; the footer stays last.
export const SECTIONS = ['solutions', 'markets', 'use_cases', 'leadership', 'careers'];

const KEY = /^[a-z0-9_]+\.[a-z0-9-]+$/;
const UNPUBLISHABLE = /^\s*(PLACEHOLDER|\[MOCK\]|\[ASSUMED\])/i;

/** What the CMS expects, as told to the model before it writes. */
export function homePageModel() {
  const generated = '{ text, sources: [{ ccr_key, ccr_revision }, ...] }';
  return {
    purpose: 'The radiant.digital home page as structured content. The front end owns layout, navigation, button labels and images.',
    two_kinds_of_field: {
      generated: `${generated}. You write the text. sources lists EVERY CCR record the text was written from, each with the revision the context bundle gave. At least one.`,
      copied: 'Names, job titles, the address and the statistic are copied from their record exactly, with that record\'s ccr_key and ccr_revision.',
    },
    rules: [
      'What to write in each generated field, and which kinds of record may feed it, is in the render recipe (generation.render_recipe in the context bundle). This model gives the shape and the limits only.',
      'Plain text only. No markup.',
      'A value that starts with PLACEHOLDER, [MOCK] or [ASSUMED] is refused. For a solution with such a definition, send placeholder: true and an empty summary.',
      'Leave out a section whose records are missing or excluded, and list it under omitted with the reason.',
      'Text over a limit is refused; write it shorter.',
      'An item (a solution, service, market, sub-market, use case or leader) carries the ccr_key and ccr_revision of its own record. If its summary also draws on other records, list them in the item\'s sources.',
    ],
    checked_by_the_publish_server: [
      'Every ccr_key and ccr_revision you cite is looked up in the CCR. A record that is not in the home page context bundle at that revision is refused.',
      'Each generated field may cite only the kinds of record its recipe line names.',
      'Copied values must equal the record: names, job titles, the address, the statistic and its source link.',
      'A figure in generated text must appear in a record cited for that field. A percentage, multiplier or amount is allowed only in the stat block, from an approved claim.',
      'A count ("four markets") must equal the number of items on the page.',
      'The brand voice\'s prohibited vocabulary and style rules (em dashes, contrast statements).',
      'section_order must be the order the recipe lists its sections in.',
      'No generated line may repeat wording from an earlier design of the page. A refusal quotes the words that matched; say it another way. Lists of record names are not wording and are not compared.',
    ],
    details: {
      section_order: `Only these five are ordered: ${SECTIONS.join(', ')}. enablers is drawn inside solutions and is not listed.`,
      address: 'address.text is the location record\'s street address, city and region joined with ", " (for example "1 Main St, Suite 9, Springfield, VA"); address.sources is that one record.',
      counts: 'The count check reads a number (digits, or one to twenty in words) directly followed by: market(s), sub-market(s), solution(s), service(s), enabler(s), leader(s), use case(s). A solution with a placeholder definition counts as a solution: it is listed by name. A number with a word between it and the noun ("two platform solutions") is not compared.',
      figures: 'A name with digits in it (for example K-12 or 5G) is allowed when a record cited for that field contains it.',
      limits: 'Count characters before publishing, or call site_check_home_page first: it reports every line over its limit.',
      omitted: 'section is one of: stat, clients, solutions, enablers, markets, use_cases, leadership, careers.',
      use_case_market: 'A use case\'s market is the name of the market its sub-market belongs to (Federal for a Defense use case).',
      sources_for_a_heading: 'A heading or lead-in cites the records whose facts it states. It need not cite every item of the list it introduces.',
    },
    limits_in_characters: LIMITS,
    page: {
      ccr_key: 'home_page.radiant-digital (the assembly)',
      ccr_revision: 'integer',
      recipe: '{ ccr_key, ccr_revision }: the render recipe you followed',
      section_order: `the body sections in the order the recipe lists them, from: ${SECTIONS.join(', ')}`,
      generated_by: 'optional { model }: the model writing this page, as you know it',
      meta_title: `${generated}, ${LIMITS.meta_title} max`,
      meta_description: `${generated}, ${LIMITS.meta_description} max`,
      eyebrow: `${generated}, ${LIMITS.eyebrow} max`,
      headline: `${generated}: the H1, ${LIMITS.headline} max`,
      summary_line: `${generated}, ${LIMITS.line} max`,
      stat: `optional, copied from the featured claim: { value (${LIMITS.stat_value} max), label, qualifier, source_url, ccr_key, ccr_revision }; source_url is required`,
      clients: 'optional [{ name, ccr_key, ccr_revision }]',
      solutions: `{ heading: ${generated} (${LIMITS.heading} max), text: ${generated} (${LIMITS.paragraph} max), items: [{ name, summary (${LIMITS.summary} max), placeholder, ccr_key, ccr_revision, sources? }] }`,
      enablers: `{ line: ${generated} (${LIMITS.line} max), items: [{ name, summary (${LIMITS.summary} max), ccr_key, ccr_revision, sources? }] }`,
      markets: `{ heading: ${generated}, text: ${generated}, items: [{ name, ccr_key, ccr_revision, segments: [{ name, ccr_key, ccr_revision }] }] }; a segment is a sub-market record (d_sub_market) whose market is this market`,
      use_cases: `{ heading: ${generated}, text: ${generated}, items: [{ name, market, summary (${LIMITS.summary} max), ccr_key, ccr_revision, sources? }] }; items may be empty`,
      leadership: `{ heading: ${generated}, text: ${generated}, groups: { executive: [leader], senior: [leader], practice: [leader] } }; leader is { name, job_title, ccr_key, ccr_revision }`,
      careers: `{ heading: ${generated}, text: ${generated} }`,
      closing: `${generated}: the closing call to action, ${LIMITS.line} max`,
      address: `${generated}: headquarters street address, city, region, copied from the location record`,
      omitted: '[{ section, reason }]',
      notes: 'optional string: anything the reviewer should know, for example a fact you needed that no record states',
    },
  };
}

/** Every text the model wrote, with the records cited for it. */
export function generatedFields(page) {
  const out = [];
  const add = (path, item) => {
    if (item && typeof item === 'object' && typeof item.text === 'string') {
      out.push({ path, text: item.text, sources: Array.isArray(item.sources) ? item.sources : [] });
    }
  };
  for (const name of ['meta_title', 'meta_description', 'eyebrow', 'headline', 'summary_line', 'closing']) {
    add(name, page[name]);
  }
  for (const section of ['solutions', 'markets', 'use_cases', 'leadership', 'careers']) {
    add(`${section}.heading`, page[section]?.heading);
    add(`${section}.text`, page[section]?.text);
  }
  add('enablers.line', page.enablers?.line);
  for (const [list, section] of [['solutions', 'solutions.items'], ['enablers', 'enablers.items'], ['use_cases', 'use_cases.items']]) {
    (page[list]?.items || []).forEach((item, i) => {
      if (item && typeof item.summary === 'string' && item.summary) {
        const own = { ccr_key: item.ccr_key, ccr_revision: item.ccr_revision };
        out.push({ path: `${section}[${i}].summary`, group: section, text: item.summary, sources: [own, ...(Array.isArray(item.sources) ? item.sources : [])] });
      }
    });
  }
  return out;
}

/** Every record the page cites, with where it is cited: [{ path, ccr_key, ccr_revision }]. */
export function citations(page) {
  const out = [];
  const cite = (path, item) => {
    if (item && typeof item === 'object' && item.ccr_key !== undefined) {
      out.push({ path, ccr_key: item.ccr_key, ccr_revision: item.ccr_revision });
    }
  };
  cite('page', page);
  cite('recipe', page.recipe);
  for (const field of generatedFields(page)) {
    field.sources.forEach((source, i) => cite(`${field.path}.sources[${i}]`, source));
  }
  cite('stat', page.stat);
  (page.clients || []).forEach((c, i) => cite(`clients[${i}]`, c));
  (page.address?.sources || []).forEach((s, i) => cite(`address.sources[${i}]`, s));
  for (const [list, label] of [['solutions', 'solutions.items'], ['enablers', 'enablers.items'], ['markets', 'markets.items'], ['use_cases', 'use_cases.items']]) {
    (page[list]?.items || []).forEach((item, i) => {
      cite(`${label}[${i}]`, item);
      (item?.segments || []).forEach((segment, j) => cite(`${label}[${i}].segments[${j}]`, segment));
    });
  }
  for (const [group, leaders] of Object.entries(page.leadership?.groups || {})) {
    (leaders || []).forEach((leader, i) => cite(`leadership.groups.${group}[${i}]`, leader));
  }
  return out;
}

/** Structural problems; empty means the page has the right shape. Needs no CCR. */
export function validatePage(page) {
  const errors = [];
  const text = (value, path, limit, required = true) => {
    if (value === undefined || value === null || value === '') {
      if (required) {
        errors.push(`${path} is missing.`);
      }
      return;
    }
    if (typeof value !== 'string') {
      errors.push(`${path} must be a string.`);
      return;
    }
    if (UNPUBLISHABLE.test(value)) {
      errors.push(`${path} starts with a placeholder marker and may not be published: "${value.slice(0, 40)}".`);
    }
    if (/<[a-z/][^>]*>/i.test(value)) {
      errors.push(`${path} contains markup; plain text only.`);
    }
    if (limit && value.length > limit) {
      errors.push(`${path} is ${value.length} characters; the limit is ${limit}.`);
    }
  };
  const source = (item, path) => {
    if (!item || typeof item !== 'object') {
      errors.push(`${path} is missing.`);
      return false;
    }
    if (typeof item.ccr_key !== 'string' || !KEY.test(item.ccr_key)) {
      errors.push(`${path}.ccr_key is missing or is not a CCR stable key.`);
    }
    if (!Number.isInteger(item.ccr_revision) || item.ccr_revision < 1) {
      errors.push(`${path}.ccr_revision is missing or is not a revision number.`);
    }
    return true;
  };
  const sources = (list, path, required = true) => {
    if (list === undefined && !required) {
      return;
    }
    if (!Array.isArray(list) || (required && !list.length)) {
      errors.push(`${path}.sources must list every CCR record the text was written from (at least one), each as { ccr_key, ccr_revision }.`);
      return;
    }
    const seen = new Set();
    list.forEach((item, i) => {
      if (source(item, `${path}.sources[${i}]`)) {
        if (seen.has(item.ccr_key)) {
          errors.push(`${path}.sources[${i}] repeats ${item.ccr_key}.`);
        }
        seen.add(item.ccr_key);
      }
    });
  };
  const generated = (item, path, limit, required = true) => {
    if (!item && !required) {
      return;
    }
    if (!item || typeof item !== 'object') {
      errors.push(`${path} is missing.`);
      return;
    }
    text(item.text, `${path}.text`, limit);
    sources(item.sources, path);
  };
  const items = (list, path, each) => {
    if (!Array.isArray(list)) {
      errors.push(`${path} must be a list.`);
      return;
    }
    const seen = new Set();
    list.forEach((item, i) => {
      if (source(item, `${path}[${i}]`)) {
        if (seen.has(item.ccr_key)) {
          errors.push(`${path}[${i}] repeats ${item.ccr_key}.`);
        }
        seen.add(item.ccr_key);
        each(item, `${path}[${i}]`);
      }
    });
  };
  const omitted = (key) => (page.omitted || []).some((o) => o.section === key);

  if (!page || typeof page !== 'object') {
    return ['page is missing.'];
  }
  source(page, 'page');
  if (source(page.recipe, 'recipe') === false) {
    errors.push('recipe names the render recipe the page was written to: { ccr_key, ccr_revision } from generation.render_recipe in the context bundle.');
  }
  if (page.section_order !== undefined) {
    if (!Array.isArray(page.section_order) || page.section_order.some((s) => !SECTIONS.includes(s)) || new Set(page.section_order).size !== page.section_order.length) {
      errors.push(`section_order must list each of these at most once: ${SECTIONS.join(', ')}.`);
    }
  }
  generated(page.meta_title, 'meta_title', LIMITS.meta_title);
  generated(page.meta_description, 'meta_description', LIMITS.meta_description);
  generated(page.eyebrow, 'eyebrow', LIMITS.eyebrow);
  generated(page.headline, 'headline', LIMITS.headline);
  generated(page.summary_line, 'summary_line', LIMITS.line);

  if (page.stat) {
    source(page.stat, 'stat');
    text(page.stat.value, 'stat.value', LIMITS.stat_value);
    text(page.stat.label, 'stat.label', LIMITS.line);
    text(page.stat.qualifier, 'stat.qualifier', LIMITS.line, false);
    if (!/^https?:\/\/\S+$/.test(page.stat.source_url || '')) {
      errors.push('stat.source_url is missing: a statistic is published only with a link to its source.');
    }
  }
  if (page.clients) {
    items(page.clients, 'clients', (c, p) => text(c.name, `${p}.name`, LIMITS.name));
  }

  for (const key of SECTIONS) {
    const section = page[key];
    if (!section) {
      // A section may be left out, as long as the page says so.
      if (!omitted(key)) {
        errors.push(`${key} is missing and is not listed under omitted.`);
      }
      continue;
    }
    generated(section.heading, `${key}.heading`, LIMITS.heading);
    generated(section.text, `${key}.text`, LIMITS.paragraph);
  }
  if (page.solutions) {
    items(page.solutions.items, 'solutions.items', (s, p) => {
      text(s.name, `${p}.name`, LIMITS.name);
      text(s.summary, `${p}.summary`, LIMITS.summary, !s.placeholder);
      sources(s.sources, p, false);
    });
  }
  if (page.enablers) {
    generated(page.enablers.line, 'enablers.line', LIMITS.line);
    items(page.enablers.items, 'enablers.items', (s, p) => {
      text(s.name, `${p}.name`, LIMITS.name);
      text(s.summary, `${p}.summary`, LIMITS.summary, false);
      sources(s.sources, p, false);
    });
  }
  else if (!omitted('enablers')) {
    errors.push('enablers is missing and is not listed under omitted.');
  }
  if (page.markets) {
    items(page.markets.items, 'markets.items', (m, p) => {
      text(m.name, `${p}.name`, LIMITS.name);
      if (m.segments !== undefined) {
        items(m.segments, `${p}.segments`, (s, sp) => text(s.name, `${sp}.name`, LIMITS.name));
      }
    });
  }
  if (page.use_cases) {
    items(page.use_cases.items || [], 'use_cases.items', (u, p) => {
      text(u.name, `${p}.name`, LIMITS.name);
      text(u.market, `${p}.market`, LIMITS.name, false);
      text(u.summary, `${p}.summary`, LIMITS.summary, false);
      sources(u.sources, p, false);
    });
  }
  if (page.leadership) {
    const groups = page.leadership.groups || {};
    for (const group of Object.keys(groups)) {
      if (!GROUPS[group]) {
        errors.push(`leadership.groups.${group} is not a known group (executive, senior, practice).`);
        continue;
      }
      items(groups[group], `leadership.groups.${group}`, (l, p) => {
        text(l.name, `${p}.name`, LIMITS.name);
        text(l.job_title, `${p}.job_title`, LIMITS.job_title);
      });
    }
  }
  generated(page.closing, 'closing', LIMITS.line);
  generated(page.address, 'address', LIMITS.line, false);
  (page.omitted || []).forEach((o, i) => {
    text(o.section, `omitted[${i}].section`, 40);
    text(o.reason, `omitted[${i}].reason`, 900);
  });
  if (page.generated_by !== undefined && (typeof page.generated_by !== 'object' || typeof page.generated_by?.model !== 'string')) {
    errors.push('generated_by must be { model: "..." }.');
  }
  return errors;
}

/** The lines stored on the page as its record of sources: "field | key | revision". */
export function sourceLines(page) {
  const lines = [];
  const add = (label, item) => {
    if (item?.ccr_key) {
      lines.push(`${label} | ${item.ccr_key} | ${item.ccr_revision}`);
    }
  };
  for (const field of generatedFields(page)) {
    if (!field.group) {
      field.sources.forEach((source) => add(field.path, source));
    }
  }
  (page.address?.sources || []).forEach((source) => add('address', source));
  if (page.stat) {
    add('stat', page.stat);
  }
  (page.clients || []).forEach((c) => add(`client: ${c.name}`, c));
  for (const [list, label] of [['solutions', 'solution summary'], ['enablers', 'service summary'], ['use_cases', 'use case summary']]) {
    (page[list]?.items || []).forEach((item) => (item.sources || []).forEach((source) => add(`${label}: ${item.name}`, source)));
  }
  (page.markets?.items || []).forEach((market) => (market.segments || []).forEach((segment) => add(`segment: ${market.name} / ${segment.name}`, segment)));
  return lines.map((line) => line.slice(0, 255));
}

/** A thin JSON:API client for the website CMS. */
export class SiteCms {
  constructor({ url, user, pass }) {
    this.url = url.replace(/\/$/, '');
    this.auth = 'Basic ' + Buffer.from(`${user}:${pass}`).toString('base64');
  }

  async request(method, path, body, authenticated = true) {
    const response = await fetch(`${this.url}${path}`, {
      method,
      headers: {
        Accept: 'application/vnd.api+json',
        ...(body ? { 'Content-Type': 'application/vnd.api+json' } : {}),
        ...(authenticated ? { Authorization: this.auth } : {}),
      },
      body: body ? JSON.stringify(body) : undefined,
    });
    if (response.status === 204) {
      return null;
    }
    const json = await response.json().catch(() => ({}));
    if (!response.ok) {
      const detail = (json.errors || []).map((e) => e.detail || e.title).join('; ');
      throw new Error(`The website CMS answered HTTP ${response.status} to ${method} ${path.split('?')[0]}${detail ? `: ${detail}` : ''}`);
    }
    return json;
  }

  async all(type) {
    const out = [];
    let path = `/jsonapi/node/${type}?page[limit]=50`;
    while (path) {
      const json = await this.request('GET', path);
      out.push(...json.data);
      const next = json.links?.next?.href;
      path = next ? next.replace(this.url, '').replace(/^https?:\/\/[^/]+/, '') : null;
    }
    return out;
  }

  /** Creates or updates the node of this type with this CCR key. */
  async upsert(type, existing, attributes, relationships) {
    // New nodes are published by default; the publisher role cannot (and
    // need not) set the published flag.
    const data = { type: `node--${type}`, attributes: { ...attributes } };
    if (relationships) {
      data.relationships = relationships;
    }
    const current = existing.get(attributes.field_ccr_key);
    if (current) {
      data.id = current.id;
      const json = await this.request('PATCH', `/jsonapi/node/${type}/${current.id}`, { data });
      return { id: json.data.id, action: 'updated' };
    }
    const json = await this.request('POST', `/jsonapi/node/${type}`, { data });
    return { id: json.data.id, action: 'created' };
  }

  /**
   * Publishes the page: child nodes first, then the home page that orders
   * them. Children no longer on the page are deleted, so the CMS holds
   * exactly what the last publish sent.
   *
   * `stamp` is what the publish server knows for itself and the model did
   * not write: the check results, the recipe version and the MCP client.
   */
  async publishHomePage(page, stamp = {}) {
    const counts = { created: 0, updated: 0, deleted: 0 };
    const refs = {};
    const lists = {
      solution: (page.solutions?.items || []).map((s) => ({
        title: s.name, field_summary: s.placeholder ? '' : (s.summary || ''), field_placeholder: Boolean(s.placeholder),
        field_ccr_key: s.ccr_key, field_ccr_revision: s.ccr_revision,
      })),
      service: (page.enablers?.items || []).map((s) => ({
        title: s.name, field_summary: s.summary || '', field_ccr_key: s.ccr_key, field_ccr_revision: s.ccr_revision,
      })),
      market: (page.markets?.items || []).map((m) => ({
        title: m.name, field_segments: (m.segments || []).map((segment) => segment.name), field_ccr_key: m.ccr_key, field_ccr_revision: m.ccr_revision,
      })),
      use_case: (page.use_cases?.items || []).map((u) => ({
        title: u.name, field_market_name: u.market || '', field_summary: u.summary || '',
        field_ccr_key: u.ccr_key, field_ccr_revision: u.ccr_revision,
      })),
      leader: Object.entries(page.leadership?.groups || {}).flatMap(([group, leaders]) => leaders.map((l) => ({
        title: l.name, field_job_title: l.job_title, field_leader_group: group,
        field_ccr_key: l.ccr_key, field_ccr_revision: l.ccr_revision,
      }))),
    };
    for (const [type, records] of Object.entries(lists)) {
      const nodes = await this.all(type);
      const existing = new Map(nodes.map((n) => [n.attributes.field_ccr_key, n]));
      refs[type] = [];
      for (const attributes of records) {
        const result = await this.upsert(type, existing, attributes);
        counts[result.action]++;
        refs[type].push({ type: `node--${type}`, id: result.id });
      }
      const keep = new Set(records.map((r) => r.field_ccr_key));
      for (const node of nodes) {
        if (!keep.has(node.attributes.field_ccr_key)) {
          await this.request('DELETE', `/jsonapi/node/${type}/${node.id}`);
          counts.deleted++;
        }
      }
    }

    const written = (item) => item?.text || '';
    const attributes = {
      title: 'Radiant Digital home page',
      field_ccr_key: page.ccr_key,
      field_ccr_revision: page.ccr_revision,
      field_meta_title: written(page.meta_title),
      field_meta_description: written(page.meta_description),
      field_eyebrow: written(page.eyebrow),
      field_headline: written(page.headline),
      field_summary_line: written(page.summary_line),
      field_stat_value: page.stat?.value || '',
      field_stat_label: page.stat?.label || '',
      field_stat_qualifier: page.stat?.qualifier || '',
      field_stat_source: page.stat?.source_url || '',
      field_clients: (page.clients || []).map((c) => c.name),
      field_solutions_heading: written(page.solutions?.heading),
      field_solutions_text: written(page.solutions?.text),
      field_enablers_line: written(page.enablers?.line),
      field_markets_heading: written(page.markets?.heading),
      field_markets_text: written(page.markets?.text),
      field_use_cases_heading: written(page.use_cases?.heading),
      field_use_cases_text: written(page.use_cases?.text),
      field_leadership_heading: written(page.leadership?.heading),
      field_leadership_text: written(page.leadership?.text),
      field_careers_heading: written(page.careers?.heading),
      field_careers_text: written(page.careers?.text),
      field_closing: written(page.closing),
      field_address: written(page.address),
      field_omitted: (page.omitted || []).map((o) => `${o.section} | ${o.reason}`.slice(0, 1024)),
      field_published_note: page.notes || '',
      field_ccr_sources: sourceLines(page),
      field_section_order: (page.section_order && page.section_order.length ? page.section_order : SECTIONS),
      field_recipe: page.recipe ? [page.recipe.ccr_key, page.recipe.ccr_revision, stamp.recipe_version || ''].join(' | ') : '',
      field_checks: (stamp.checks || []).map((c) => [c.id, c.status, c.detail].join(' | ').slice(0, 1024)),
      field_published_by: (stamp.client || '').slice(0, 255),
      field_generated_by: (page.generated_by?.model || '').slice(0, 255),
    };

    const pages = await this.all('home_page');
    const result = await this.upsert('home_page', new Map(pages.map((n) => [n.attributes.field_ccr_key, n])), attributes, {
      field_solutions: { data: refs.solution },
      field_services: { data: refs.service },
      field_markets: { data: refs.market },
      field_use_cases: { data: refs.use_case },
      field_leaders: { data: refs.leader },
    });
    counts[result.action]++;
    return { id: result.id, action: result.action, counts };
  }

  /** What is published now, as the front end reads it (anonymous). */
  /**
   * Deletes the home page and every item it lists (solutions, services,
   * markets, use cases, leaders): the clean state a generation demo starts
   * from. Used only by reset-site.mjs, which refuses a site that is not a
   * local preview. Not exposed as an MCP tool.
   */
  async clearHomePage() {
    const deleted = {};
    for (const type of ['home_page', 'solution', 'service', 'market', 'use_case', 'leader']) {
      const nodes = await this.all(type);
      for (const node of nodes) {
        await this.request('DELETE', `/jsonapi/node/${type}/${node.id}`);
      }
      deleted[type] = nodes.length;
    }
    return deleted;
  }

  async readHomePage() {
    const include = 'field_solutions,field_services,field_markets,field_use_cases,field_leaders';
    const json = await this.request('GET', `/jsonapi/node/home_page?include=${include}&page[limit]=1`, undefined, false);
    const node = json.data[0];
    if (!node) {
      return null;
    }
    const byId = new Map((json.included || []).map((n) => [n.id, n]));
    const list = (field, pick) => (node.relationships[field]?.data || [])
      .map((ref) => byId.get(ref.id))
      .filter(Boolean)
      .map((n) => ({ ...pick(n.attributes), ccr_key: n.attributes.field_ccr_key, ccr_revision: n.attributes.field_ccr_revision }));
    const a = node.attributes;
    const split = (line) => String(line).split(' | ');
    return {
      id: node.id,
      changed: a.changed,
      ccr_key: a.field_ccr_key,
      ccr_revision: a.field_ccr_revision,
      recipe: a.field_recipe || '',
      section_order: a.field_section_order || [],
      published_by: a.field_published_by || '',
      generated_by: a.field_generated_by || '',
      meta_title: a.field_meta_title,
      meta_description: a.field_meta_description,
      eyebrow: a.field_eyebrow,
      headline: a.field_headline,
      summary_line: a.field_summary_line,
      stat: a.field_stat_value ? { value: a.field_stat_value, label: a.field_stat_label, qualifier: a.field_stat_qualifier, source_url: a.field_stat_source } : null,
      clients: a.field_clients || [],
      solutions: { heading: a.field_solutions_heading, text: a.field_solutions_text, items: list('field_solutions', (x) => ({ name: x.title, summary: x.field_summary, placeholder: Boolean(x.field_placeholder), link_label: x.field_link_label, link_target: x.field_link_target })) },
      enablers: { line: a.field_enablers_line, items: list('field_services', (x) => ({ name: x.title, summary: x.field_summary })) },
      markets: { heading: a.field_markets_heading, text: a.field_markets_text, items: list('field_markets', (x) => ({ name: x.title, segments: x.field_segments || [] })) },
      use_cases: { heading: a.field_use_cases_heading, text: a.field_use_cases_text, items: list('field_use_cases', (x) => ({ name: x.title, market: x.field_market_name, summary: x.field_summary })) },
      leadership: { heading: a.field_leadership_heading, text: a.field_leadership_text, leaders: list('field_leaders', (x) => ({ name: x.title, job_title: x.field_job_title, group: x.field_leader_group })) },
      careers: { heading: a.field_careers_heading, text: a.field_careers_text },
      closing: a.field_closing,
      address: a.field_address,
      omitted: a.field_omitted || [],
      notes: a.field_published_note,
      ccr_sources: (a.field_ccr_sources || []).map((line) => {
        const [field, ccr_key, ccr_revision] = split(line);
        return { field, ccr_key, ccr_revision: Number(ccr_revision) };
      }),
      checks: (a.field_checks || []).map((line) => {
        const [id, status, ...detail] = split(line);
        return { id, status, detail: detail.join(' | ') };
      }),
    };
  }
}
