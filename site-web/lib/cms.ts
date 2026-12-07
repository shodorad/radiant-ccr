// Reads the published home page from the website CMS (JSON:API).
// The front end knows nothing about the CCR: every word on the page comes
// from this one request, and each item carries the CCR key and revision it
// was generated from.

export type Sourced = { ccrKey: string; ccrRevision: number };
export type Solution = Sourced & { name: string; summary: string; placeholder: boolean; linkLabel: string; linkTarget: string };
export type Service = Sourced & { name: string; summary: string };
export type Market = Sourced & { name: string; segments: string[] };
export type UseCase = Sourced & { name: string; market: string; summary: string };
export type LeaderGroup = "executive" | "senior" | "practice";
export type Leader = Sourced & { name: string; jobTitle: string; group: LeaderGroup };

export type HomePage = Sourced & {
  changed: string;
  metaTitle: string;
  metaDescription: string;
  eyebrow: string;
  headline: string;
  summaryLine: string;
  stat: { value: string; label: string; qualifier: string; sourceUrl: string } | null;
  clients: string[];
  solutions: { heading: string; text: string; items: Solution[] };
  enablers: { line: string; items: Service[] };
  markets: { heading: string; text: string; items: Market[] };
  useCases: { heading: string; text: string; items: UseCase[] };
  leadership: { heading: string; text: string; leaders: Leader[] };
  careers: { heading: string; text: string };
  closing: string;
  address: string;
  omitted: { section: string; reason: string }[];
  notes: string;
  sources: { field: string; ccrKey: string; ccrRevision: string }[];
  /** The body sections in the order the render recipe gave. */
  sectionOrder: SectionId[];
  /** The render recipe the page was written to. */
  recipe: { ccrKey: string; ccrRevision: string; version: string } | null;
  /** What the publish server checked before it wrote the page. */
  checks: { id: string; status: string; detail: string }[];
  /** The MCP client that asked for the publish, as the publish server saw it. */
  publishedBy: string;
  /** The model, as the model reported it. */
  generatedBy: string;
};

export const SECTION_IDS = ["solutions", "markets", "use_cases", "leadership", "careers"] as const;
export type SectionId = (typeof SECTION_IDS)[number];

type Attributes = Record<string, unknown>;
type Resource = { id: string; attributes: Attributes; relationships?: Record<string, { data: { id: string }[] | null }> };

const INCLUDE = "field_solutions,field_services,field_markets,field_use_cases,field_leaders";

const text = (a: Attributes, field: string) => (typeof a[field] === "string" ? (a[field] as string) : "");
const list = (a: Attributes, field: string) => (Array.isArray(a[field]) ? (a[field] as string[]) : []);
const sourced = (a: Attributes): Sourced => ({ ccrKey: text(a, "field_ccr_key"), ccrRevision: Number(a.field_ccr_revision ?? 0) });

/** The published home page, or null when nothing has been published yet. */
export async function getHomePage(): Promise<HomePage | null> {
  const base = (process.env.CMS_URL ?? "http://radiant-site.ddev.site").replace(/\/$/, "");
  // No cache: a publish shows on the next refresh.
  const response = await fetch(`${base}/jsonapi/node/home_page?include=${INCLUDE}&page[limit]=1`, {
    headers: { Accept: "application/vnd.api+json" },
    cache: "no-store",
  });
  if (!response.ok) {
    throw new Error(`The website CMS answered HTTP ${response.status}.`);
  }
  const json = (await response.json()) as { data: Resource[]; included?: Resource[] };
  const node = json.data[0];
  if (!node) {
    return null;
  }
  const byId = new Map((json.included ?? []).map((n) => [n.id, n]));
  const related = <T,>(field: string, pick: (a: Attributes) => T): (T & Sourced)[] =>
    (node.relationships?.[field]?.data ?? [])
      .map((ref) => byId.get(ref.id))
      .filter((n): n is Resource => Boolean(n))
      .map((n) => ({ ...pick(n.attributes), ...sourced(n.attributes) }));

  const a = node.attributes;
  const split = (line: string) => line.split(" | ");
  return {
    ...sourced(a),
    changed: text(a, "changed"),
    metaTitle: text(a, "field_meta_title"),
    metaDescription: text(a, "field_meta_description"),
    eyebrow: text(a, "field_eyebrow"),
    headline: text(a, "field_headline"),
    summaryLine: text(a, "field_summary_line"),
    stat: text(a, "field_stat_value")
      ? { value: text(a, "field_stat_value"), label: text(a, "field_stat_label"), qualifier: text(a, "field_stat_qualifier"), sourceUrl: text(a, "field_stat_source") }
      : null,
    clients: list(a, "field_clients"),
    solutions: {
      heading: text(a, "field_solutions_heading"),
      text: text(a, "field_solutions_text"),
      items: related("field_solutions", (x) => ({
        name: text(x, "title"), summary: text(x, "field_summary"), placeholder: Boolean(x.field_placeholder),
        linkLabel: text(x, "field_link_label"), linkTarget: text(x, "field_link_target"),
      })),
    },
    enablers: { line: text(a, "field_enablers_line"), items: related("field_services", (x) => ({ name: text(x, "title"), summary: text(x, "field_summary") })) },
    markets: {
      heading: text(a, "field_markets_heading"),
      text: text(a, "field_markets_text"),
      items: related("field_markets", (x) => ({ name: text(x, "title"), segments: list(x, "field_segments") })),
    },
    useCases: {
      heading: text(a, "field_use_cases_heading"),
      text: text(a, "field_use_cases_text"),
      items: related("field_use_cases", (x) => ({ name: text(x, "title"), market: text(x, "field_market_name"), summary: text(x, "field_summary") })),
    },
    leadership: {
      heading: text(a, "field_leadership_heading"),
      text: text(a, "field_leadership_text"),
      leaders: related("field_leaders", (x) => ({ name: text(x, "title"), jobTitle: text(x, "field_job_title"), group: text(x, "field_leader_group") as LeaderGroup })),
    },
    careers: { heading: text(a, "field_careers_heading"), text: text(a, "field_careers_text") },
    closing: text(a, "field_closing"),
    address: text(a, "field_address"),
    omitted: list(a, "field_omitted").map((line) => {
      const [section, ...reason] = split(line);
      return { section, reason: reason.join(" | ") };
    }),
    notes: text(a, "field_published_note"),
    sources: list(a, "field_ccr_sources").map((line) => {
      const [field, ccrKey, ccrRevision] = split(line);
      return { field, ccrKey, ccrRevision };
    }),
    sectionOrder: sectionOrder(list(a, "field_section_order")),
    recipe: recipe(text(a, "field_recipe")),
    checks: list(a, "field_checks").map((line) => {
      const [id, status, ...detail] = split(line);
      return { id, status, detail: detail.join(" | ") };
    }),
    publishedBy: text(a, "field_published_by"),
    generatedBy: text(a, "field_generated_by"),
  };
}

/** The order the CMS holds, then any section it does not name, in the default order. */
function sectionOrder(stored: string[]): SectionId[] {
  const known = stored.filter((id): id is SectionId => (SECTION_IDS as readonly string[]).includes(id));
  return [...known, ...SECTION_IDS.filter((id) => !known.includes(id))];
}

function recipe(line: string): HomePage["recipe"] {
  if (!line) {
    return null;
  }
  const [ccrKey, ccrRevision, version] = line.split(" | ");
  return { ccrKey, ccrRevision, version: version ?? "" };
}
