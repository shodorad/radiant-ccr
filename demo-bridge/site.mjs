#!/usr/bin/env node
// Local stdio MCP server that publishes the generated home page into the
// website CMS (site-cms, a plain headless Drupal). Five tools:
//
//   site_get_page_spec         the page spec (specs/home.md) and the CCR records each slot may use
//   site_get_home_page_model   the fields and limits the CMS expects, and the trace format
//   site_check_home_page       runs every check and publishes nothing
//   site_publish_home_page     runs every check, then creates or updates the page
//   site_get_home_page         what is published now
//
// The model writes the page from CCR records and brings it here with the CCR
// key and revision of every record it used. This server does not take that
// on trust: before it writes anything it reads the same context bundle from
// the CCR and checks the page against it, then checks every sentence against
// the trace the model sends with it, then has a second model judge each
// factual sentence against the values it cites (publish-checks.mjs). The same
// gate serves Claude Desktop and generate-page. It reads the CCR only to
// check. It never writes copy, and it sends the model nothing from the CCR
// except the list of problems. It publishes to a preview site only
// (preview.mjs), and writes each published page's traceability map to
// generated/home/<time>/.
//
// The write is JSON:API, signed in as the CMS's `publisher` user.
//
// Environment (or demo-bridge/.env):
//   SITE_CMS_URL         default http://radiant-site.ddev.site
//   SITE_PUBLISHER_USER  default publisher
//   SITE_PUBLISHER_PASS  required
//   SITE_WEB_URL         default http://localhost:3010 (the front end)
//   CCR_URL, CCR_CLIENT_ID, CCR_CLIENT_SECRET   as for ccr.mjs, for the checks

import { createHash } from 'node:crypto';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { z } from 'zod';
import { CcrClient } from './ccr-client.mjs';
import { archiveRun, loadEnv, logCall } from './local.mjs';
import { isPreview } from './preview.mjs';
import { examinePage, loadSpec } from './publish-checks.mjs';
import { SiteCms, homePageModel } from './site-cms.mjs';
import { allowedKeys } from './spec.mjs';
import { TRACE_FORMAT } from './trace-check.mjs';
import { runFolder, writeTraceability } from './trace-report.mjs';

loadEnv();
const CMS_URL = process.env.SITE_CMS_URL || 'http://radiant-site.ddev.site';
const WEB_URL = (process.env.SITE_WEB_URL || 'http://localhost:3010').replace(/\/$/, '');
const cms = new SiteCms({
  url: CMS_URL,
  user: process.env.SITE_PUBLISHER_USER || 'publisher',
  pass: process.env.SITE_PUBLISHER_PASS || '',
});
const ccr = new CcrClient();

const reply = (value, isError = false) => ({
  content: [{ type: 'text', text: JSON.stringify(value, null, 2) }],
  isError,
});

const server = new McpServer(
  { name: 'radiant-site', version: '0.3.0' },
  { instructions: 'Publishes the radiant.digital home page into the website CMS. Call site_get_page_spec and site_get_home_page_model before writing, then site_check_home_page and site_publish_home_page with the page and its trace. Content comes only from the Radiant CCR: every sentence is traced to the CCR records and fields it states, and this server checks the page, the trace and each sentence against the CCR before it publishes.' },
);
const client = () => server.server.getClientVersion() || null;
const clientLabel = () => {
  const c = client();
  return c ? `${c.name} ${c.version || ''}`.trim() : 'unknown client';
};
const pageHash = (page) => createHash('sha256').update(JSON.stringify(page)).digest('hex');

/** Every check, in publish-checks.mjs. The spec is read on each call, so an edit applies at once. */
async function examine(page, trace) {
  let spec;
  try {
    spec = loadSpec();
  }
  catch (error) {
    return { ok: false, stage: 'spec', errors: [`The page spec could not be read (${error.message}), so nothing can be checked or published.`], checks: [] };
  }
  const result = await examinePage({ page, trace, ccr, spec });
  return { ...result, spec };
}

server.registerTool('site_get_page_spec', {
  description: 'The home page specification: purpose, audience, each section with its intent, mode (write, copy or list), character limit, tone and whether a gap is allowed, the messaging rules, the phrases not allowed on the page, and the CCR records each slot may draw on. The page is checked against it before publishing. Call this before writing the page.',
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async () => {
  try {
    const spec = loadSpec();
    const bundle = await ccr.tool('ccr_get_context_bundle', { assembly_key: spec.settings.assembly, recipe_key: spec.settings.recipe, channel: spec.settings.channel, use: spec.settings.use });
    const allowed = Object.fromEntries(Object.entries(allowedKeys(spec, bundle)).map(([slot, keys]) => [slot, [...keys]]));
    logCall({ server: 'radiant-site', client: client(), tool: 'site_get_page_spec', ok: true, spec_version: spec.version });
    return reply({ status: 'ok', file: 'specs/home.md', version: spec.version, settings: spec.settings, sections: spec.sections, messaging_rules: spec.rules, not_on_this_page: spec.banned, records_each_slot_may_cite: allowed, spec: spec.markdown });
  }
  catch (error) {
    return reply({ status: 'error', message: `The spec could not be read: ${error.message}` }, true);
  }
});

server.registerTool('site_get_home_page_model', {
  description: 'The structure, fields and character limits the website CMS expects for the home page, and what the publish server checks. Call this before writing the page.',
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async () => {
  logCall({ server: 'radiant-site', client: client(), tool: 'site_get_home_page_model', ok: true });
  return reply({ ...homePageModel(), trace: TRACE_FORMAT, spec: 'The page spec (site_get_page_spec) gives each section\'s intent, limit and the CCR records it may cite. Its limits are tighter than limits_in_characters and both apply.' });
});

const pageInput = {
  page: z.object({}).passthrough().describe('The page, in the structure site_get_home_page_model returns.'),
  trace: z.record(z.array(z.object({}).passthrough())).optional().describe('For every written field, each sentence with the CCR records and fields it states. Required: a page without it is refused. Format in site_get_home_page_model, "trace".'),
};

server.registerTool('site_check_home_page', {
  description: 'Runs every check site_publish_home_page runs (shape, limits, the cited CCR records, the recipe, figures, brand voice) and publishes nothing. Use it to find problems before publishing.',
  inputSchema: pageInput,
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async ({ page, trace }) => {
  const result = await examine(page, trace);
  logCall({ server: 'radiant-site', client: client(), tool: 'site_check_home_page', ok: result.ok, stage: result.stage, page_hash: pageHash(page), errors: result.errors });
  return reply({
    status: result.ok ? 'would_publish' : 'would_refuse',
    stage: result.stage,
    errors: result.errors,
    warnings: result.warnings || [],
    needs_human_review: result.review || [],
    checks: result.checks,
    traceability: result.traceability,
  }, !result.ok);
});

server.registerTool('site_publish_home_page', {
  description: 'Publishes the home page to the website CMS: creates or updates the page and its solutions, services, markets, use cases and leaders, in the order given. Every generated text must list the CCR records it was written from. The server checks the page against the CCR first and publishes nothing if a check fails. Returns the page URL and the guardrail results to pass to ccr_log_rendition.',
  inputSchema: pageInput,
  annotations: { readOnlyHint: false, idempotentHint: true, destructiveHint: false, openWorldHint: false },
}, async ({ page, trace }) => {
  const started = Date.now();
  const hash = pageHash(page);
  if (!isPreview(CMS_URL)) {
    return reply({ status: 'refused', message: `${CMS_URL} is not a preview site. This server publishes to a local preview only.` }, true);
  }
  const result = await examine(page, trace);
  if (!result.ok) {
    logCall({ server: 'radiant-site', client: client(), tool: 'site_publish_home_page', ok: false, refused_at: result.stage, page_hash: hash, errors: result.errors, ms: Date.now() - started });
    return reply({ status: 'refused', message: 'Nothing was published. Fix these and call again. Do not drop a citation to make a check pass: if a line cannot be written from its records, leave the section out and list it under omitted.', errors: result.errors, checks: result.checks }, true);
  }
  try {
    const published = await cms.publishHomePage(page, { checks: result.checks, recipe_version: result.recipe_version, client: clientLabel() });
    const bundle = result.truth.bundle;
    const recipe = bundle.generation?.render_recipe;
    const folder = runFolder('home');
    const traceabilityFile = writeTraceability(folder, {
      page: 'home',
      generated_at: new Date().toISOString(),
      model: page.generated_by?.model || null,
      client: clientLabel(),
      inputs: { assembly: { key: bundle.assembly.key, revision: bundle.assembly.revision_id }, recipe: { key: recipe?.key, revision: recipe?.revision_id, version: recipe?.fields?.recipe_version }, spec: `specs/home.md v${result.spec.version}` },
      coverage: result.traceability.coverage,
      claims: result.traceability.claims,
      gaps: result.traceability.gaps,
      judge: result.traceability.judge,
    }, page);
    const run = archiveRun({
      published_at: new Date().toISOString(), client: client(), page_hash: hash, page, trace, traceability_file: traceabilityFile,
      checks: result.checks, guardrail_results: result.guardrail_results, warnings: result.warnings, needs_human_review: result.review,
      cms: { url: `${CMS_URL}/jsonapi/node/home_page/${published.id}`, action: published.action, nodes: published.counts },
    });
    logCall({ server: 'radiant-site', client: client(), tool: 'site_publish_home_page', ok: true, page_hash: hash, action: published.action, nodes: published.counts, run, ms: Date.now() - started });
    return reply({
      status: 'published',
      page_url: `${WEB_URL}/`,
      review_url: `${WEB_URL}/?notes=1`,
      cms_url: `${CMS_URL}/jsonapi/node/home_page/${published.id}`,
      action: published.action,
      nodes: published.counts,
      page_hash: hash,
      warnings: result.warnings,
      needs_human_review: result.review,
      checks: result.checks,
      guardrail_results: result.guardrail_results,
      traceability: { file: traceabilityFile, coverage: result.traceability.coverage, gaps: result.traceability.gaps },
      next: 'Call ccr_log_rendition with page_url as the output location, page_hash as the prompt hash, and guardrail_results exactly as returned here. Tell the user about every result that is not "passed".',
    });
  }
  catch (error) {
    logCall({ server: 'radiant-site', client: client(), tool: 'site_publish_home_page', ok: false, page_hash: hash, error: error.message, ms: Date.now() - started });
    return reply({ status: 'error', message: error.message }, true);
  }
});

server.registerTool('site_get_home_page', {
  description: 'The home page as it is published in the website CMS now, with the CCR key and revision behind every line and the results of the checks it passed.',
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async () => {
  try {
    const page = await cms.readHomePage();
    logCall({ server: 'radiant-site', client: client(), tool: 'site_get_home_page', ok: true });
    return reply(page ? { status: 'ok', page_url: `${WEB_URL}/`, page } : { status: 'empty', message: 'No home page is published yet.' });
  }
  catch (error) {
    return reply({ status: 'error', message: error.message }, true);
  }
});

await server.connect(new StdioServerTransport());
console.error(`[site-bridge] connected; publishing to ${CMS_URL}, checking against ${ccr.url}`);
