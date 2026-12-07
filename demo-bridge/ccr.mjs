#!/usr/bin/env node
// Local stdio bridge from Claude Desktop to the ccr-d11 MCP server.
//
// The CCR's MCP is HTTP with OAuth on a local DDEV address, which Claude
// Desktop's own connectors cannot reach. This process signs in as the
// rendering-service client (client credentials), renews the token before it
// expires, and passes tools, prompts and resources calls through to
// POST <CCR_URL>/mcp/post unchanged. It adds no tools and reads no content
// itself, so the CCR's governance filter still decides every answer.
//
// Each tool call and prompt request is written to logs/calls.jsonl with the
// name of the client that made it.
//
// Local demo only: everyone using this bridge is the same service account.
// Per-user sign-in for Claude Desktop waits on hosting and Entra SSO.
//
// Environment (or demo-bridge/.env):
//   CCR_URL            default http://ccr-d11.ddev.site
//   CCR_CLIENT_ID      default rendering-service
//   CCR_CLIENT_SECRET  required (set with: drush ccr:oauth-clients)
//   CCR_WRITE_CLIENT_ID      default fact-editor
//   CCR_WRITE_CLIENT_SECRET  optional. Without it ccr_propose_fact_update and
//                            ccr_apply_fact_update are refused here. With it,
//                            those two tools (and only those) sign in as the
//                            fact-editor client, scope ccr:facts:write. Every
//                            other call stays on the read-only client.

import { Server } from '@modelcontextprotocol/sdk/server/index.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import {
  CallToolRequestSchema,
  GetPromptRequestSchema,
  ListPromptsRequestSchema,
  ListResourcesRequestSchema,
  ListResourceTemplatesRequestSchema,
  ListToolsRequestSchema,
  ReadResourceRequestSchema,
} from '@modelcontextprotocol/sdk/types.js';
import { CcrClient } from './ccr-client.mjs';
import { loadEnv, logCall } from './local.mjs';

loadEnv();
const ccr = new CcrClient();
const FACT_TOOLS = new Set(['ccr_propose_fact_update', 'ccr_apply_fact_update']);
const writer = process.env.CCR_WRITE_CLIENT_SECRET
  ? new CcrClient({ clientId: process.env.CCR_WRITE_CLIENT_ID || 'fact-editor', clientSecret: process.env.CCR_WRITE_CLIENT_SECRET })
  : null;

// stdout carries the protocol; anything for a person goes to stderr.
const log = (...parts) => console.error('[ccr-bridge]', ...parts);

const upstream = await ccr.rpc('initialize', {
  protocolVersion: '2025-03-26',
  capabilities: {},
  clientInfo: { name: 'ccr-demo-bridge', version: '0.2.0' },
}).catch((error) => {
  log(`Could not reach the CCR at ${ccr.url}: ${error.message}`);
  return null;
});

const server = new Server(
  { name: 'ccr-d11', version: '0.2.0' },
  {
    capabilities: { tools: {}, prompts: {}, resources: {} },
    instructions: upstream?.instructions
      || 'Radiant CCR. Generate only from CCR records. Every content tool needs a channel and a use.',
  },
);

const passThrough = [
  [ListToolsRequestSchema, 'tools/list', false],
  [CallToolRequestSchema, 'tools/call', true],
  [ListPromptsRequestSchema, 'prompts/list', false],
  [GetPromptRequestSchema, 'prompts/get', true],
  [ListResourcesRequestSchema, 'resources/list', false],
  [ListResourceTemplatesRequestSchema, 'resources/templates/list', false],
  [ReadResourceRequestSchema, 'resources/read', true],
];
for (const [schema, method, logged] of passThrough) {
  server.setRequestHandler(schema, async (request) => {
    const started = Date.now();
    try {
      const facts = method === 'tools/call' && FACT_TOOLS.has(request.params?.name);
      if (facts && !writer) {
        return { content: [{ type: 'text', text: JSON.stringify({ status: 'error', error: 'not_configured', message: 'This bridge has no fact-editor client (CCR_WRITE_CLIENT_SECRET), so it cannot change facts.' }) }], isError: true };
      }
      const result = await (facts ? writer : ccr).rpc(method, request.params);
      if (logged) {
        logCall({
          server: 'ccr-d11', client: server.getClientVersion() || null, method,
          name: request.params?.name || request.params?.uri || null,
          arguments: facts ? request.params?.arguments : summarise(request.params?.arguments),
          ok: !result?.isError, ms: Date.now() - started,
        });
      }
      return result;
    }
    catch (error) {
      if (logged) {
        logCall({ server: 'ccr-d11', client: server.getClientVersion() || null, method, name: request.params?.name || null, ok: false, error: error.message, ms: Date.now() - started });
      }
      throw error;
    }
  });
}

// Arguments are short keys and scopes, except records_used on a rendition.
function summarise(args) {
  if (!args || typeof args !== 'object') {
    return undefined;
  }
  return Object.fromEntries(Object.entries(args).map(([key, value]) => [
    key,
    Array.isArray(value) ? `${value.length} items` : (typeof value === 'string' && value.length > 120 ? `${value.slice(0, 117)}...` : value),
  ]));
}

await server.connect(new StdioServerTransport());
log(`connected; passing calls to ${ccr.url} as ${ccr.clientId}${writer ? `, fact changes as ${writer.clientId}` : ''}`);
