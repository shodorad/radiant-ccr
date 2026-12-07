#!/usr/bin/env node
// Local stdio MCP server that publishes the generated home page into the
// website CMS (site-cms, a plain headless Drupal). Four tools:
//
//   site_get_home_page_model   the fields and limits the CMS expects
//   site_check_home_page       runs every check and publishes nothing
//   site_publish_home_page     runs every check, then creates or updates the page
//   site_get_home_page         what is published now
//
// The model writes the page from CCR records and brings it here with the CCR
// key and revision of every record it used. This server does not take that
// on trust: before it writes anything it reads the same context bundle from
// the CCR and checks the page against it (checks.mjs). It reads the CCR only
// to check. It never writes copy, and it sends the model nothing from the
// CCR except the list of problems.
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
import { checkPage, loadTruth } from './checks.mjs';
import { archiveRun, loadEnv, logCall } from './local.mjs';
import { SiteCms, homePageModel, validatePage } from './site-cms.mjs';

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
  { name: 'radiant-site', version: '0.2.0' },
  { instructions: 'Publishes the radiant.digital home page into the website CMS. Call site_get_home_page_model before writing, then site_publish_home_page. Content comes only from the Radiant CCR, and every line names the CCR records it was written from; this server checks them against the CCR before it publishes.' },
);
const client = () => server.server.getClientVersion() || null;
const clientLabel = () => {
  const c = client();
  return c ? `${c.name} ${c.version || ''}`.trim() : 'unknown client';
};
const pageHash = (page) => createHash('sha256').update(JSON.stringify(page)).digest('hex');

/** Shape first, then the CCR. Returns what to tell the model and what to stamp on the page. */
async function examine(page) {
  const shape = validatePage(page);
  if (shape.length) {
    return { ok: false, stage: 'shape', errors: shape, checks: [] };
  }
  let truth;
  try {
    truth = await loadTruth(ccr, page);
  }
  catch (error) {
    return { ok: false, stage: 'ccr', errors: [`The publish server could not read the CCR to check this page, so nothing can be published: ${error.message}`], checks: [] };
  }
  const result = checkPage(page, truth);
  return {
    ok: result.errors.length === 0,
    stage: 'checks',
    ...result,
    recipe_version: truth.bundle.generation?.render_recipe?.fields?.recipe_version || '',
  };
}

server.registerTool('site_get_home_page_model', {
  description: 'The structure, fields and character limits the website CMS expects for the home page, and what the publish server checks. Call this before writing the page.',
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async () => {
  logCall({ server: 'radiant-site', client: client(), tool: 'site_get_home_page_model', ok: true });
  return reply(homePageModel());
});

const pageInput = { page: z.object({}).passthrough().describe('The page, in the structure site_get_home_page_model returns.') };

server.registerTool('site_check_home_page', {
  description: 'Runs every check site_publish_home_page runs (shape, limits, the cited CCR records, the recipe, figures, brand voice) and publishes nothing. Use it to find problems before publishing.',
  inputSchema: pageInput,
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async ({ page }) => {
  const result = await examine(page);
  logCall({ server: 'radiant-site', client: client(), tool: 'site_check_home_page', ok: result.ok, page_hash: pageHash(page), errors: result.errors });
  return reply({
    status: result.ok ? 'would_publish' : 'would_refuse',
    errors: result.errors,
    warnings: result.warnings || [],
    needs_human_review: result.review || [],
    checks: result.checks,
  }, !result.ok);
});

server.registerTool('site_publish_home_page', {
  description: 'Publishes the home page to the website CMS: creates or updates the page and its solutions, services, markets, use cases and leaders, in the order given. Every generated text must list the CCR records it was written from. The server checks the page against the CCR first and publishes nothing if a check fails. Returns the page URL and the guardrail results to pass to ccr_log_rendition.',
  inputSchema: pageInput,
  annotations: { readOnlyHint: false, idempotentHint: true, destructiveHint: false, openWorldHint: false },
}, async ({ page }) => {
  const started = Date.now();
  const hash = pageHash(page);
  const result = await examine(page);
  if (!result.ok) {
    logCall({ server: 'radiant-site', client: client(), tool: 'site_publish_home_page', ok: false, refused_at: result.stage, page_hash: hash, errors: result.errors, ms: Date.now() - started });
    return reply({ status: 'refused', message: 'Nothing was published. Fix these and call again. Do not drop a citation to make a check pass: if a line cannot be written from its records, leave the section out and list it under omitted.', errors: result.errors, checks: result.checks }, true);
  }
  try {
    const published = await cms.publishHomePage(page, { checks: result.checks, recipe_version: result.recipe_version, client: clientLabel() });
    const run = archiveRun({
      published_at: new Date().toISOString(), client: client(), page_hash: hash, page,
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
