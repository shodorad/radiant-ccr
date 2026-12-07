#!/usr/bin/env node
// Calls one tool on one of the bridges, the way Claude Desktop does (stdio).
//
//   node call.mjs ccr ccr_get_context_bundle '{"assembly_key":"home_page.radiant-digital","channel":"corporate-website","use":"public"}'
//   node call.mjs site site_publish_home_page @page.json        # arguments from a file
//   node call.mjs site site_get_home_page
//   node call.mjs ccr --prompt radiant-digital-home             # the skill, as a prompt
//   node call.mjs ccr --tools                                   # list the tools
//
// The client name it gives the bridge is MCP_CLIENT_NAME (default
// "call-mjs"), so calls made by hand are told apart from Claude Desktop's in
// logs/calls.jsonl.

import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { HERE } from './local.mjs';

const [which, name, raw] = process.argv.slice(2);
const script = { ccr: 'ccr.mjs', site: 'site.mjs' }[which];
if (!script || !name) {
  console.error('Usage: node call.mjs <ccr|site> <tool | --tools | --prompt name> [json | @file]');
  process.exit(2);
}
const client = new Client({ name: process.env.MCP_CLIENT_NAME || 'call-mjs', version: '0.2.0' });
await client.connect(new StdioClientTransport({ command: process.execPath, args: [join(HERE, script)], env: { ...process.env }, stderr: 'ignore' }));
try {
  if (name === '--tools') {
    const tools = await client.listTools();
    tools.tools.forEach((t) => {
      const props = Object.keys(t.inputSchema?.properties || {});
      const required = t.inputSchema?.required || [];
      console.log(`${t.name}\n  ${t.description}\n  arguments: ${props.map((p) => (required.includes(p) ? `${p} (required)` : p)).join(', ') || 'none'}\n`);
    });
  }
  else if (name === '--prompt') {
    const prompt = await client.getPrompt({ name: raw });
    prompt.messages.forEach((m) => console.log(m.content.text ?? JSON.stringify(m.content)));
  }
  else {
    const args = raw ? JSON.parse(raw.startsWith('@') ? readFileSync(raw.slice(1), 'utf8') : raw) : {};
    const result = await client.callTool({ name, arguments: args });
    console.log(result.content.map((c) => c.text).join('\n'));
    process.exitCode = result.isError ? 1 : 0;
  }
}
finally {
  await client.close();
}
