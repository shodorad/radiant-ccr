// The archive of published pages (runs/*.json), newest last.
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { paths } from './local.mjs';

export function listRuns() {
  if (!existsSync(paths.runs)) {
    return [];
  }
  return readdirSync(paths.runs).filter((f) => /^\d{4}-.*\.json$/.test(f)).sort().map((f) => join(paths.runs, f));
}

export function readRun(file) {
  return { file, ...JSON.parse(readFileSync(file, 'utf8')) };
}

/** The run named on the command line, or the nth newest (1 = newest). */
export function pickRun(arg, nth = 1) {
  if (arg) {
    return readRun(arg);
  }
  const runs = listRuns();
  if (runs.length < nth) {
    throw new Error(`There ${runs.length === 1 ? 'is 1 published run' : `are ${runs.length} published runs`} in ${paths.runs}; this needs ${nth}. A run is saved each time site_publish_home_page publishes.`);
  }
  return readRun(runs[runs.length - nth]);
}

export const who = (run) => (run.client ? `${run.client.name} ${run.client.version || ''}`.trim() : 'unknown client');
export const cell = (text) => String(text ?? '').replace(/\|/g, '\\|').replace(/\n/g, ' ');
