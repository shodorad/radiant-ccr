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
// Local demo only: everyone using this bridge is the same service account.
// Per-user sign-in for Claude Desktop waits on hosting and Entra SSO.
//
// Environment:
//   CCR_URL            default http://ccr-d11.ddev.site
//   CCR_CLIENT_ID      default rendering-service
//   CCR_CLIENT_SECRET  required (set with: drush ccr:oauth-clients)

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

const CCR_URL = (process.env.CCR_URL || 'http://ccr-d11.ddev.site').replace(/\/$/, '');
const CLIENT_ID = process.env.CCR_CLIENT_ID || 'rendering-service';
const CLIENT_SECRET = process.env.CCR_CLIENT_SECRET || '';

// stdout carries the protocol; anything for a person goes to stderr.
const log = (...parts) => console.error('[ccr-bridge]', ...parts);

let token = null;
let tokenExpires = 0;
let nextId = 1;

async function getToken(force = false) {
  if (!force && token && Date.now() < tokenExpires) {
    return token;
  }
  if (!CLIENT_SECRET) {
    throw new Error('CCR_CLIENT_SECRET is not set.');
  }
  const response = await fetch(`${CCR_URL}/oauth/token`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ grant_type: 'client_credentials', client_id: CLIENT_ID, client_secret: CLIENT_SECRET }),
  });
  if (!response.ok) {
    throw new Error(`The CCR refused the sign-in (HTTP ${response.status}). Check CCR_CLIENT_SECRET and that ccr-d11 is running.`);
  }
  const body = await response.json();
  token = body.access_token;
  // Renew a minute early.
  tokenExpires = Date.now() + (Number(body.expires_in || 3600) - 60) * 1000;
  return token;
}

// The CCR answers in JSON; accept an event stream too.
async function readBody(response) {
  const text = await response.text();
  if ((response.headers.get('content-type') || '').includes('text/event-stream')) {
    const data = text.split('\n').filter((line) => line.startsWith('data:')).map((line) => line.slice(5).trim());
    return JSON.parse(data[data.length - 1]);
  }
  return JSON.parse(text);
}

// Drops null properties: the CCR sends "text": null on listed resources,
// which a strict client rejects.
function withoutNulls(value) {
  if (Array.isArray(value)) {
    return value.map(withoutNulls);
  }
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).filter(([, v]) => v !== null).map(([k, v]) => [k, withoutNulls(v)]));
  }
  return value;
}

async function forward(method, params) {
  for (let attempt = 0; attempt < 2; attempt++) {
    const bearer = await getToken(attempt > 0);
    const response = await fetch(`${CCR_URL}/mcp/post`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${bearer}`,
        'Content-Type': 'application/json',
        Accept: 'application/json, text/event-stream',
      },
      body: JSON.stringify({ jsonrpc: '2.0', id: nextId++, method, params: params ?? {} }),
    });
    if (response.status === 401 && attempt === 0) {
      continue;
    }
    if (!response.ok) {
      throw new Error(`The CCR answered HTTP ${response.status} to ${method}.`);
    }
    const body = await readBody(response);
    if (body.error) {
      throw new Error(body.error.message || `The CCR returned an error to ${method}.`);
    }
    return withoutNulls(body.result);
  }
  throw new Error('The CCR refused the token twice.');
}

const upstream = await forward('initialize', {
  protocolVersion: '2025-03-26',
  capabilities: {},
  clientInfo: { name: 'ccr-demo-bridge', version: '0.1.0' },
}).catch((error) => {
  log(`Could not reach the CCR at ${CCR_URL}: ${error.message}`);
  return null;
});

const server = new Server(
  { name: 'ccr-d11', version: '0.1.0' },
  {
    capabilities: { tools: {}, prompts: {}, resources: {} },
    instructions: upstream?.instructions
      || 'Radiant CCR. Generate only from CCR records. Every content tool needs a channel and a use.',
  },
);

const passThrough = [
  [ListToolsRequestSchema, 'tools/list'],
  [CallToolRequestSchema, 'tools/call'],
  [ListPromptsRequestSchema, 'prompts/list'],
  [GetPromptRequestSchema, 'prompts/get'],
  [ListResourcesRequestSchema, 'resources/list'],
  [ListResourceTemplatesRequestSchema, 'resources/templates/list'],
  [ReadResourceRequestSchema, 'resources/read'],
];
for (const [schema, method] of passThrough) {
  server.setRequestHandler(schema, (request) => forward(method, request.params));
}

await server.connect(new StdioServerTransport());
log(`connected; passing calls to ${CCR_URL} as ${CLIENT_ID}`);
