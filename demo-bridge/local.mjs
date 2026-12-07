// Shared by both bridges: local settings, the call log and the run archive.
//
// Settings come from the process environment first (Claude Desktop's config
// sets them), then from demo-bridge/.env. The .env file exists so the publish
// server can sign in to the CCR to check a page without anyone editing the
// Claude Desktop config. Local demo only; .env is not committed.

import { appendFileSync, existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const HERE = dirname(fileURLToPath(import.meta.url));

/** Reads demo-bridge/.env into process.env without replacing what is set. */
export function loadEnv() {
  const file = join(HERE, '.env');
  if (!existsSync(file)) {
    return;
  }
  for (const line of readFileSync(file, 'utf8').split('\n')) {
    const match = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/);
    if (match && !line.trim().startsWith('#') && process.env[match[1]] === undefined) {
      process.env[match[1]] = match[2].replace(/^(['"])(.*)\1$/, '$2');
    }
  }
}

const LOG_DIR = join(HERE, 'logs');
const RUN_DIR = join(HERE, 'runs');

/**
 * Appends one line to logs/calls.jsonl. This is the bridge's own record of
 * who called what: `client` is the name and version the MCP client gave when
 * it connected (Claude Desktop says "claude-ai"; the scripted check says
 * "rehearsal-*"), so a page can be traced to the program that asked for it.
 * Never throws: a full disk must not break a publish.
 */
export function logCall(entry) {
  try {
    mkdirSync(LOG_DIR, { recursive: true });
    appendFileSync(join(LOG_DIR, 'calls.jsonl'), JSON.stringify({ at: new Date().toISOString(), ...entry }) + '\n');
  }
  catch {
    // The log is evidence, not a dependency.
  }
}

/** Saves what was published, so two runs can be compared field by field. */
export function archiveRun(run) {
  try {
    mkdirSync(RUN_DIR, { recursive: true });
    const stamp = new Date().toISOString().replace(/[:.]/g, '-');
    const client = String(run.client?.name || 'unknown').replace(/[^a-z0-9-]+/gi, '-');
    const file = join(RUN_DIR, `${stamp}-${client}.json`);
    writeFileSync(file, JSON.stringify(run, null, 2));
    return file;
  }
  catch {
    return null;
  }
}

export const paths = { logs: LOG_DIR, runs: RUN_DIR, calls: join(LOG_DIR, 'calls.jsonl') };
