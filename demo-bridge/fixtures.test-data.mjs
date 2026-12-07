// A small context bundle and a page that passes every check, for the tests.
// The content is invented for testing and is not Radiant content.

const gov = (extra = {}) => ({ sensitivity: 'public', owning_org: 'organization.acme', ...extra });
const rec = (key, bundle, revision_id, title, fields = {}, references = {}, governance = gov()) => ({ key, bundle, revision_id, title, fields, references, governance });

export function truth() {
  const records = {
    'organization.acme': rec('organization.acme', 'd_organization', 11, 'Acme Digital', { definition: 'Digital services company. Serves government and commercial clients through two service areas.' }),
    'location.hq': rec('location.hq', 'd_location', 12, 'Springfield headquarters', { street_address: '1 Main St, Suite 9', city: 'Springfield', region: 'VA' }),
    'product_line.alpha': rec('product_line.alpha', 'd_product_line', 21, 'Alpha.ai', { definition: 'Conversational analytics product line for agency data.' }),
    'solution.beta': rec('solution.beta', 'd_solution', 22, 'Beta', { definition: 'PLACEHOLDER. One-line description to come.' }),
    'product.track-lite': rec('product.track-lite', 'd_product', 23, 'Track Lite', { definition: 'A vehicle tracking bundle with an OBD-II device.' }, {}, gov({ owning_org: 'organization.tracklynk' })),
    'service.cloud': rec('service.cloud', 'd_service', 31, 'Cloud Transformation', { definition: 'Covers cloud migration, hybrid cloud and infrastructure transformation.' }),
    'service.design': rec('service.design', 'd_service', 32, 'Design', { definition: 'Covers enterprise UX, service design and plain language.' }),
    'market.federal': rec('market.federal', 'd_market', 41, 'Federal', { definition: 'Federal departments and agencies.' }),
    'sub_market.federal-defense': rec('sub_market.federal-defense', 'd_sub_market', 42, 'Defense', { definition: 'The Department of Defense.' }, { ref_market: 'market.federal' }),
    'market.commercial': rec('market.commercial', 'd_market', 43, 'Commercial', { definition: 'Commercial enterprises.' }),
    'use_case.defense-legacy': rec('use_case.defense-legacy', 'd_use_case', 51, 'Legacy systems in defense', { problem_statement: 'Ageing systems cost more to sustain each year.' }, { ref_markets: ['sub_market.federal-defense'] }),
    'person.a': rec('person.a', 'd_person', 61, 'Ada Person', { job_title: 'Chief Executive Officer' }),
    'person.b': rec('person.b', 'd_person', 62, 'Ben Person', { job_title: 'Practice Lead, Cloud' }),
    'claim.capacity': rec('claim.capacity', 'f_claim', 71, 'Capacity', { claim_statement: '50% more tickets processed each month.', claim_qualifier: 'One telecom client' }, { ref_metrics: ['metric.capacity'] }, gov({ source: ['https://example.com/case-study'] })),
    'metric.capacity': rec('metric.capacity', 'f_metric', 72, 'Capacity', { value: 50, unit: 'percent' }, {}, gov({ source: ['https://example.com/case-study'] })),
  };
  const guardrail = (key, severity) => rec(key, 'g_guardrail', 90, key, { severity, rule_text: key });
  const bundle = {
    status: 'ok',
    assembly: rec('home_page.acme', 'a_home_page', 5, 'Acme home page', { intent: 'Test.' }, {
      ref_org: 'organization.acme',
      ref_featured_claim: 'claim.capacity',
      ref_solutions: ['product_line.alpha', 'product.track-lite', 'solution.beta'],
      ref_services: ['service.cloud', 'service.design'],
      ref_markets_featured: ['market.federal', 'market.commercial'],
      ref_sub_markets: ['sub_market.federal-defense'],
      ref_use_cases: ['use_case.defense-legacy'],
      ref_executives: ['person.a'],
      ref_practice_leaders: ['person.b'],
      ref_locations: ['location.hq'],
    }),
    records,
    generation: {
      render_recipe: rec('render_recipe.acme-home', 'g_render_recipe', 80, 'Acme home', {
        recipe_version: '0.2.0',
        sections: [
          'headline | One sentence: what the company does and for whom | d_organization, d_market',
          'summary_line | Counts of markets, services and solutions | a_home_page',
          'markets.heading | Names the markets | d_market',
          'markets.text | Who is served | d_market, d_organization',
          'solutions.heading | What the solutions are | d_product_line, d_product, d_solution',
          'solutions.items | Summary from the definition | d_product_line, d_product, d_solution',
          'enablers.items | Summary from the definition | d_service',
          'use_cases.items | The problem | d_use_case, d_sub_market',
          'leadership.heading | Introduces the leaders | d_person, d_organization',
          'careers.heading | Invitation | d_organization, d_service',
        ],
      }),
      brand_voice: rec('brand_voice.acme', 'g_brand_voice', 81, 'Acme voice', { vocab_prohibited: ['seamlessly', 'leverage', 'best-in-class'], style_rules: ['No em dashes.', 'No contrast statements ("not X, but Y").'] }),
      channel_spec: rec('channel_spec.acme-page', 'g_channel_spec', 82, 'Acme page', {}),
      guardrails: [
        guardrail('guardrail.approved-claims-only', 'block_output'),
        guardrail('guardrail.prohibited-vocabulary', 'warn'),
        guardrail('guardrail.client-naming', 'block_output'),
        guardrail('guardrail.brand-separation', 'block_output'),
        guardrail('guardrail.pricing-visibility', 'block_output'),
        guardrail('guardrail.federal-sensitivity', 'require_human_review'),
        guardrail('guardrail.web-statistics-link-to-source', 'block_output'),
        guardrail('guardrail.something-untestable', 'block_output'),
      ],
    },
    excluded: [{ key: 'client.big-telecom', bundle: 'd_client', test: 'state', referenced_by: 'home_page.acme' }],
    meta: { records_used: [] },
  };
  bundle.meta.records_used = [
    `a_home_page:${bundle.assembly.key}:${bundle.assembly.revision_id}`,
    ...Object.values(records).map((r) => `${r.bundle}:${r.key}:${r.revision_id}`),
    ...[bundle.generation.render_recipe, bundle.generation.brand_voice, bundle.generation.channel_spec].map((r) => `${r.bundle}:${r.key}:${r.revision_id}`),
    ...bundle.generation.guardrails.map((r) => `${r.bundle}:${r.key}:${r.revision_id}`),
  ];
  return { bundle, claims: [{ key: 'claim.capacity', statement: '50% more tickets processed each month.', qualifier: 'One telecom client' }] };
}

const s = (key, rev) => ({ ccr_key: key, ccr_revision: rev });
const g = (text, ...sources) => ({ text, sources });
const org = () => s('organization.acme', 11);

export function page() {
  return {
    ccr_key: 'home_page.acme',
    ccr_revision: 5,
    recipe: s('render_recipe.acme-home', 80),
    section_order: ['markets', 'solutions', 'use_cases', 'leadership', 'careers'],
    generated_by: { model: 'test' },
    meta_title: g('Acme Digital: digital services', org()),
    meta_description: g('Acme Digital serves government and commercial clients.', org()),
    eyebrow: g('Digital services company', org()),
    headline: g('Digital services for government and commercial clients.', org(), s('market.federal', 41)),
    summary_line: g('Two markets, two services and three solutions.', s('home_page.acme', 5)),
    solutions: {
      heading: g('Three solutions for agency data and fleets', s('product_line.alpha', 21), s('product.track-lite', 23)),
      text: g('Each solution is a product or a product line.', s('product_line.alpha', 21)),
      items: [
        { name: 'Alpha.ai', summary: 'A conversational analytics product line for agency data.', placeholder: false, ...s('product_line.alpha', 21) },
        { name: 'Track Lite', summary: 'A vehicle tracking bundle that uses an OBD-II device.', placeholder: false, ...s('product.track-lite', 23) },
        { name: 'Beta', summary: '', placeholder: true, ...s('solution.beta', 22) },
      ],
    },
    enablers: {
      line: g('Two service areas support each solution', s('service.cloud', 31), s('service.design', 32)),
      items: [
        { name: 'Cloud Transformation', summary: 'Cloud migration, hybrid cloud and infrastructure transformation.', ...s('service.cloud', 31) },
        { name: 'Design', summary: 'Enterprise UX, service design and plain language.', ...s('service.design', 32) },
      ],
    },
    markets: {
      heading: g('Federal and commercial', s('market.federal', 41), s('market.commercial', 43)),
      text: g('Acme Digital works with federal departments and commercial enterprises.', s('market.federal', 41), s('market.commercial', 43), org()),
      items: [
        { name: 'Federal', ...s('market.federal', 41), segments: [{ name: 'Defense', ...s('sub_market.federal-defense', 42) }] },
        { name: 'Commercial', ...s('market.commercial', 43), segments: [] },
      ],
    },
    use_cases: {
      heading: g('Problems by market', s('use_case.defense-legacy', 51)),
      text: g('One problem from the defense segment.', s('use_case.defense-legacy', 51)),
      items: [{ name: 'Legacy systems in defense', market: 'Federal', summary: 'Ageing systems cost more to sustain each year.', ...s('use_case.defense-legacy', 51) }],
    },
    leadership: {
      heading: g('The leaders of Acme Digital', org()),
      text: g('Two leaders in two groups.', s('person.a', 61), s('person.b', 62)),
      groups: {
        executive: [{ name: 'Ada Person', job_title: 'Chief Executive Officer', ...s('person.a', 61) }],
        practice: [{ name: 'Ben Person', job_title: 'Practice Lead, Cloud', ...s('person.b', 62) }],
      },
    },
    careers: { heading: g('Work on cloud and design projects', org(), s('service.cloud', 31)), text: g('Join the teams that deliver the two service areas.', org()) },
    closing: g('Tell us what you need to fix.', org()),
    address: g('1 Main St, Suite 9, Springfield, VA', s('location.hq', 12)),
    omitted: [{ section: 'clients', reason: 'The assembly has no client reference.' }],
  };
}

export const withStat = (p) => ({ ...p, stat: { value: '50%', label: 'more tickets processed each month.', qualifier: 'One telecom client', source_url: 'https://example.com/case-study', ...s('claim.capacity', 71) } });
