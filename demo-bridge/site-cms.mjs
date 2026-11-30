// The website CMS side of the publish server: validation and JSON:API calls.
// Kept apart from the MCP wiring in site.mjs so it can be tested directly.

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
};

export const GROUPS = { executive: 'Executive Leaders', senior: 'Senior & Business Leaders', practice: 'Practice Leaders' };

const KEY = /^[a-z0-9_]+\.[a-z0-9-]+$/;
const UNPUBLISHABLE = /^\s*(PLACEHOLDER|\[MOCK\]|\[ASSUMED\])/i;

/** What the CMS expects, as told to the model before it writes. */
export function homePageModel() {
  const sourced = '{ text, ccr_key, ccr_revision }';
  return {
    purpose: 'The radiant.digital home page as structured content. The front end owns layout, navigation, button labels and images.',
    rules: [
      'Every item carries ccr_key and ccr_revision: the stable key and revision of the CCR record it came from.',
      'Plain text only. No markup.',
      'A value that starts with PLACEHOLDER, [MOCK] or [ASSUMED] is refused. For a solution with such a definition, send placeholder: true and an empty summary.',
      'Leave out a section whose records are missing or excluded, and list it under omitted with the reason.',
      'Text over a limit is refused; shorten it within the brand voice or leave it out.',
    ],
    limits_in_characters: LIMITS,
    page: {
      ccr_key: 'home_page.radiant-digital (the assembly)',
      ccr_revision: 'integer',
      meta_title: `string, ${LIMITS.meta_title} max`,
      meta_description: `string, ${LIMITS.meta_description} max`,
      eyebrow: `${sourced}: the positioning theme, ${LIMITS.eyebrow} max`,
      headline: `${sourced}: the H1, ${LIMITS.headline} max`,
      summary_line: `${sourced}: the one-line summary, ${LIMITS.line} max`,
      stat: `optional { value, label, qualifier, source_url, ccr_key, ccr_revision }; source_url is required`,
      clients: `optional [{ name, ccr_key, ccr_revision }]`,
      solutions: `{ heading: ${sourced}, text: ${sourced}, items: [{ name, summary, placeholder, ccr_key, ccr_revision }] }`,
      enablers: `{ line: ${sourced}, items: [{ name, summary, ccr_key, ccr_revision }] }`,
      markets: `{ heading: ${sourced}, text: ${sourced}, items: [{ name, segments: [string], ccr_key, ccr_revision }] }`,
      use_cases: `{ heading: ${sourced}, text: ${sourced}, items: [{ name, market, summary, ccr_key, ccr_revision }] }; items may be empty`,
      leadership: `{ heading: ${sourced}, text: ${sourced}, groups: { executive: [leader], senior: [leader], practice: [leader] } }; leader is { name, job_title, ccr_key, ccr_revision }`,
      careers: `{ heading: ${sourced}, text: ${sourced} }`,
      closing: `${sourced}: the closing call to action, ${LIMITS.line} max`,
      address: `${sourced}: headquarters street address, city, region`,
      omitted: '[{ section, reason }]',
      notes: 'optional string: anything the reviewer should know, for example a count in approved wording that the bundle does not bear out',
    },
  };
}

/** Returns a list of problems; empty means the page may be published. */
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
  const sourced = (item, path, limit, required = true) => {
    if (!item && !required) {
      return;
    }
    if (source(item, path)) {
      text(item.text, `${path}.text`, limit);
    }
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

  if (!page || typeof page !== 'object') {
    return ['page is missing.'];
  }
  source(page, 'page');
  text(page.meta_title, 'meta_title', LIMITS.meta_title);
  text(page.meta_description, 'meta_description', LIMITS.meta_description);
  sourced(page.eyebrow, 'eyebrow', LIMITS.eyebrow);
  sourced(page.headline, 'headline', LIMITS.headline);
  sourced(page.summary_line, 'summary_line', LIMITS.line);

  if (page.stat) {
    source(page.stat, 'stat');
    text(page.stat.value, 'stat.value', 12);
    text(page.stat.label, 'stat.label', LIMITS.line);
    text(page.stat.qualifier, 'stat.qualifier', LIMITS.line, false);
    if (!/^https?:\/\/\S+$/.test(page.stat.source_url || '')) {
      errors.push('stat.source_url is missing: a statistic is published only with a link to its source.');
    }
  }
  if (page.clients) {
    items(page.clients, 'clients', (c, p) => text(c.name, `${p}.name`, LIMITS.name));
  }

  for (const [key, withText] of [['solutions', true], ['markets', true], ['use_cases', true], ['leadership', true], ['careers', true]]) {
    const section = page[key];
    if (!section) {
      // A section may be left out, as long as the page says so.
      if (!(page.omitted || []).some((o) => o.section === key)) {
        errors.push(`${key} is missing and is not listed under omitted.`);
      }
      continue;
    }
    sourced(section.heading, `${key}.heading`, LIMITS.heading);
    if (withText) {
      sourced(section.text, `${key}.text`, LIMITS.paragraph);
    }
  }
  if (page.solutions) {
    items(page.solutions.items, 'solutions.items', (s, p) => {
      text(s.name, `${p}.name`, LIMITS.name);
      text(s.summary, `${p}.summary`, LIMITS.summary, !s.placeholder);
    });
  }
  if (page.enablers) {
    sourced(page.enablers.line, 'enablers.line', LIMITS.line);
    items(page.enablers.items, 'enablers.items', (s, p) => {
      text(s.name, `${p}.name`, LIMITS.name);
      text(s.summary, `${p}.summary`, LIMITS.summary, false);
    });
  }
  else if (!(page.omitted || []).some((o) => o.section === 'enablers')) {
    errors.push('enablers is missing and is not listed under omitted.');
  }
  if (page.markets) {
    items(page.markets.items, 'markets.items', (m, p) => {
      text(m.name, `${p}.name`, LIMITS.name);
      (m.segments || []).forEach((s, i) => text(s, `${p}.segments[${i}]`, LIMITS.name));
    });
  }
  if (page.use_cases) {
    items(page.use_cases.items || [], 'use_cases.items', (u, p) => {
      text(u.name, `${p}.name`, LIMITS.name);
      text(u.market, `${p}.market`, LIMITS.name, false);
      text(u.summary, `${p}.summary`, LIMITS.summary, false);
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
  sourced(page.closing, 'closing', LIMITS.line);
  sourced(page.address, 'address', LIMITS.line, false);
  (page.omitted || []).forEach((o, i) => {
    text(o.section, `omitted[${i}].section`, 40);
    text(o.reason, `omitted[${i}].reason`, 900);
  });
  return errors;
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
   */
  async publishHomePage(page) {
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
        title: m.name, field_segments: m.segments || [], field_ccr_key: m.ccr_key, field_ccr_revision: m.ccr_revision,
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

    const sources = [];
    const from = (label, item) => {
      if (item?.ccr_key) {
        sources.push(`${label} | ${item.ccr_key} | ${item.ccr_revision}`);
      }
      return item?.text || '';
    };
    const attributes = {
      title: 'Radiant Digital home page',
      field_ccr_key: page.ccr_key,
      field_ccr_revision: page.ccr_revision,
      field_meta_title: page.meta_title,
      field_meta_description: page.meta_description,
      field_eyebrow: from('eyebrow', page.eyebrow),
      field_headline: from('headline', page.headline),
      field_summary_line: from('summary_line', page.summary_line),
      field_stat_value: page.stat?.value || '',
      field_stat_label: page.stat?.label || '',
      field_stat_qualifier: page.stat?.qualifier || '',
      field_stat_source: page.stat?.source_url || '',
      field_clients: (page.clients || []).map((c) => c.name),
      field_solutions_heading: from('solutions.heading', page.solutions?.heading),
      field_solutions_text: from('solutions.text', page.solutions?.text),
      field_enablers_line: from('enablers.line', page.enablers?.line),
      field_markets_heading: from('markets.heading', page.markets?.heading),
      field_markets_text: from('markets.text', page.markets?.text),
      field_use_cases_heading: from('use_cases.heading', page.use_cases?.heading),
      field_use_cases_text: from('use_cases.text', page.use_cases?.text),
      field_leadership_heading: from('leadership.heading', page.leadership?.heading),
      field_leadership_text: from('leadership.text', page.leadership?.text),
      field_careers_heading: from('careers.heading', page.careers?.heading),
      field_careers_text: from('careers.text', page.careers?.text),
      field_closing: from('closing', page.closing),
      field_address: from('address', page.address),
      field_omitted: (page.omitted || []).map((o) => `${o.section} | ${o.reason}`.slice(0, 1024)),
      field_published_note: page.notes || '',
    };
    if (page.stat) {
      sources.push(`stat | ${page.stat.ccr_key} | ${page.stat.ccr_revision}`);
    }
    (page.clients || []).forEach((c) => sources.push(`client | ${c.ccr_key} | ${c.ccr_revision}`));
    attributes.field_ccr_sources = sources;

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
    return {
      id: node.id,
      changed: a.changed,
      ccr_key: a.field_ccr_key,
      ccr_revision: a.field_ccr_revision,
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
      ccr_sources: a.field_ccr_sources || [],
    };
  }
}
