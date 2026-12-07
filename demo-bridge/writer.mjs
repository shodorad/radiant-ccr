// The model calls the generator makes: one writer and one fact judge.
//
// Both run Claude Code headless (`claude -p`) with every tool and MCP server
// turned off and no session saved. The model sees only what the generator
// sends: the spec, the page model and the CCR context bundle. It cannot
// browse, read files or reach the design preview, so whatever it writes can
// only come from those inputs or from its own head, and the checks catch the
// second. No API key is needed; the run uses the signed-in Claude Code
// account. GENERATE_MODEL picks the writer's model and JUDGE_MODEL the
// judge's (both default to claude-opus-5-5, pinned so a run says which model
// wrote it).

const DEFAULT_MODEL = 'claude-opus-5-5';

import { spawn } from 'node:child_process';
import { tmpdir } from 'node:os';

export async function claude(system, prompt, { timeoutMs = 600000, model = process.env.GENERATE_MODEL || DEFAULT_MODEL } = {}) {
  const args = ['-p', '--output-format', 'json', '--tools', '', '--strict-mcp-config', '--no-session-persistence', '--system-prompt', system, '--model', model];
  const started = Date.now();
  const out = await new Promise((resolve, reject) => {
    // Run outside the repo so no project instructions are loaded.
    const child = spawn(process.env.CLAUDE_BIN || 'claude', args, { cwd: tmpdir(), stdio: ['pipe', 'pipe', 'pipe'] });
    let stdout = '';
    let stderr = '';
    const timer = setTimeout(() => {
      child.kill('SIGTERM');
      reject(new Error(`The model did not answer within ${timeoutMs / 1000} s.`));
    }, timeoutMs);
    child.stdout.on('data', (d) => { stdout += d; });
    child.stderr.on('data', (d) => { stderr += d; });
    child.on('error', (e) => { clearTimeout(timer); reject(new Error(`Could not start claude: ${e.message}`)); });
    child.on('close', (code) => {
      clearTimeout(timer);
      if (code !== 0 && !stdout) {
        reject(new Error(`claude exited with ${code}: ${stderr.slice(0, 500)}`));
      }
      resolve(stdout);
    });
    child.stdin.end(prompt);
  });
  const envelope = JSON.parse(out);
  if (envelope.is_error) {
    throw new Error(`The model call failed: ${String(envelope.result).slice(0, 500)}`);
  }
  // The model that wrote the answer is the one with the most output tokens;
  // the CLI may use a small model for housekeeping in the same call.
  const usage = Object.entries(envelope.modelUsage || {}).map(([name, u]) => ({ model: name, output_tokens: u.outputTokens, input_tokens: (u.inputTokens || 0) + (u.cacheReadInputTokens || 0) + (u.cacheCreationInputTokens || 0) }));
  usage.sort((a, b) => b.output_tokens - a.output_tokens);
  return {
    text: envelope.result,
    model: usage[0]?.model || model,
    usage,
    cost_usd: envelope.total_cost_usd,
    ms: Date.now() - started,
  };
}

/** The first JSON object in a model's answer. */
export function json(text) {
  const fenced = text.match(/```(?:json)?\s*([\s\S]*?)```/);
  const body = fenced ? fenced[1] : text.slice(text.indexOf('{'), text.lastIndexOf('}') + 1);
  return JSON.parse(body);
}

const WRITER_SYSTEM = `You write website copy for Radiant Digital from facts in its Content Component Repository (CCR), and nothing else.

You are given a page specification, the website CMS's page model, and a CCR context bundle (the facts). Rules that override anything you know:
- State a fact only if a record in the context bundle states it. You know nothing about Radiant Digital except what the bundle says. Do not use memory, the web or earlier versions of the page.
- Every sentence you write is traced: you list the CCR record keys and field names it states. A sentence that states no fact (an invitation, a call to action) is marked non_factual, and then it may not name anything, count anything or say what Radiant is or does.
- Follow the spec's sections, modes, limits, messaging rules and banned phrases, the render recipe in the bundle, and the brand voice in the bundle.
- Return one JSON object and nothing else.`;

export function writerPrompt({ spec, pageModel, bundle, allowed, gaps, feedback, previous }) {
  const slim = {
    assembly: bundle.assembly,
    records: bundle.records,
    excluded: bundle.excluded,
    persona: bundle.persona,
    generation: bundle.generation,
  };
  const allowedList = Object.fromEntries(Object.entries(allowed).map(([slot, keys]) => [slot, [...keys]]));
  return `# Page specification (${spec.name}, version ${spec.version})

${spec.markdown}

# Records each slot may draw on (resolved from the spec's "Draws on" column)

${JSON.stringify(allowedList)}

# Sections the CCR cannot fill today (leave them out and list them under page.omitted with this reason)

${gaps.length ? gaps.map((g) => `- ${g.section}: ${g.reason}`).join('\n') : '- none'}

# The website CMS page model (from the site MCP, site_get_home_page_model)

${JSON.stringify(pageModel)}

# The CCR context bundle (from the CCR MCP, ccr_get_context_bundle)

${JSON.stringify(slim)}

# What to return

One JSON object: { "page": <the page, in the structure the page model gives>, "trace": <trace> }.

page: set ccr_key to the assembly key, ccr_revision to its revision_id, recipe to { ccr_key, ccr_revision } of the render recipe in the bundle, and section_order as the recipe says. Every generated field is { "text", "sources": [{ "ccr_key", "ccr_revision" }] }, where sources lists exactly the records its sentences cite. Revisions are the revision_id values in the bundle.

trace: an object keyed by the path of every generated field: meta_title, meta_description, eyebrow, headline, summary_line, solutions.heading, solutions.text, enablers.line, markets.heading, markets.text, use_cases.heading, use_cases.text, leadership.heading, leadership.text, careers.heading, careers.text, closing, and each written item summary as solutions.items[i].summary, enablers.items[i].summary, use_cases.items[i].summary (i from 0). The value is a list with one entry per sentence, in order:
  { "sentence": "<the sentence exactly as on the page>", "facts": [{ "ccr_key": "<record key>", "field": "<field name as in the record's fields or references, or title>" }], "non_factual": false }
A sentence that states no fact: "facts": [], "non_factual": true.
Cite the field that actually holds what the sentence says. For an item summary, cite the item's own record and field (for example definition or problem_statement).
${feedback?.length ? `
# Your previous attempt was refused. Fix every problem below and return the whole object again.

${feedback.map((f) => `- ${f}`).join('\n')}

Previous attempt:
${JSON.stringify(previous)}` : ''}`;
}

export async function write(input) {
  const answer = await claude(WRITER_SYSTEM, writerPrompt(input));
  let parsed;
  try {
    parsed = json(answer.text);
  }
  catch (e) {
    return { ...answer, error: `The writer did not return JSON: ${e.message}` };
  }
  return { ...answer, page: parsed.page, trace: parsed.trace };
}

const JUDGE_SYSTEM = `You check web copy against the facts it cites. You know nothing else. For each sentence you get the exact CCR values it cites. A sentence is supported when everything it asserts about Radiant Digital, its offerings, markets, people or results is stated in, or follows directly from, those values. Rewording, summarising and shortening are fine. Framing that restates an approved message the sentence cites is fine. Adding a capability, result, quality, audience, number or name that the values do not give is not supported. Return JSON only.`;

/** Asks a second model whether each factual sentence is supported by the values it cites. */
export async function judge(claims) {
  const factual = claims.filter((c) => c.kind === 'factual');
  if (!factual.length) {
    return { verdicts: [], model: null };
  }
  const items = factual.map((c, i) => ({ id: i, path: c.path, sentence: c.sentence, cites: c.sources.map((s) => ({ record: s.ccr_key, field: s.field, value: s.value })) }));
  const prompt = `Check each sentence. Return {"verdicts": [{"id": <id>, "supported": true|false, "unsupported": "<the words not supported, if any>"}]} with one verdict per id.\n\n${JSON.stringify(items)}`;
  const answer = await claude(JUDGE_SYSTEM, prompt, { model: process.env.JUDGE_MODEL || process.env.GENERATE_MODEL || DEFAULT_MODEL });
  const parsed = json(answer.text);
  const verdicts = (parsed.verdicts || []).map((v) => ({ ...v, path: items[v.id]?.path, sentence: items[v.id]?.sentence }));
  const missing = items.filter((i) => !verdicts.some((v) => v.id === i.id));
  return { verdicts, missing, model: answer.model, cost_usd: answer.cost_usd, ms: answer.ms };
}
