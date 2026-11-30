#!/usr/bin/env node
// Local stdio MCP server that publishes the generated home page into the
// website CMS (site-cms, a plain headless Drupal). Three tools:
//
//   site_get_home_page_model   the fields and limits the CMS expects
//   site_publish_home_page     validates the page, then creates or updates it
//   site_get_home_page         what is published now
//
// It never reads the CCR. The model brings CCR content here, with the CCR
// key and revision of every item, and this server refuses anything that
// arrives without them.
//
// Environment:
//   SITE_CMS_URL         default http://radiant-site.ddev.site
//   SITE_PUBLISHER_USER  default publisher
//   SITE_PUBLISHER_PASS  required
//   SITE_WEB_URL         default http://localhost:3010 (the front end)

import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { z } from 'zod';
import { SiteCms, homePageModel, validatePage } from './site-cms.mjs';

const CMS_URL = process.env.SITE_CMS_URL || 'http://radiant-site.ddev.site';
const WEB_URL = (process.env.SITE_WEB_URL || 'http://localhost:3010').replace(/\/$/, '');
const cms = new SiteCms({
  url: CMS_URL,
  user: process.env.SITE_PUBLISHER_USER || 'publisher',
  pass: process.env.SITE_PUBLISHER_PASS || '',
});

const reply = (value, isError = false) => ({
  content: [{ type: 'text', text: JSON.stringify(value, null, 2) }],
  isError,
});

const server = new McpServer(
  { name: 'radiant-site', version: '0.1.0' },
  { instructions: 'Publishes the radiant.digital home page into the website CMS. Call site_get_home_page_model before writing, then site_publish_home_page. Content comes only from the Radiant CCR.' },
);

server.registerTool('site_get_home_page_model', {
  description: 'The structure, fields and character limits the website CMS expects for the home page. Call this before writing the page.',
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async () => reply(homePageModel()));

server.registerTool('site_publish_home_page', {
  description: 'Publishes the home page to the website CMS: creates or updates the page and its solutions, services, markets, use cases and leaders, in the order given. Every item must carry the ccr_key and ccr_revision of the CCR record it came from. Returns the page URL to pass to ccr_log_rendition as the output location.',
  inputSchema: {
    page: z.object({}).passthrough().describe('The page, in the structure site_get_home_page_model returns.'),
  },
  annotations: { readOnlyHint: false, idempotentHint: true, destructiveHint: false, openWorldHint: false },
}, async ({ page }) => {
  const errors = validatePage(page);
  if (errors.length) {
    return reply({ status: 'refused', message: 'Nothing was published. Fix these and call again.', errors }, true);
  }
  try {
    const result = await cms.publishHomePage(page);
    return reply({
      status: 'published',
      page_url: `${WEB_URL}/`,
      cms_url: `${CMS_URL}/jsonapi/node/home_page/${result.id}`,
      action: result.action,
      nodes: result.counts,
      next: 'Call ccr_log_rendition with page_url as the output location.',
    });
  }
  catch (error) {
    return reply({ status: 'error', message: error.message }, true);
  }
});

server.registerTool('site_get_home_page', {
  description: 'The home page as it is published in the website CMS now, with the CCR key and revision of every item.',
  inputSchema: {},
  annotations: { readOnlyHint: true, idempotentHint: true, openWorldHint: false },
}, async () => {
  try {
    const page = await cms.readHomePage();
    return reply(page ? { status: 'ok', page_url: `${WEB_URL}/`, page } : { status: 'empty', message: 'No home page is published yet.' });
  }
  catch (error) {
    return reply({ status: 'error', message: error.message }, true);
  }
});

await server.connect(new StdioServerTransport());
console.error(`[site-bridge] connected; publishing to ${CMS_URL}`);
