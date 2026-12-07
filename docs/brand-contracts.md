# Radiant brand system as AI contracts

**Status:** PARKED (18 Nov 2026). Nothing built yet.
**Asked for by:** Lam, Solutions POC Review, 17 Nov 2026.

## The ask

Turn Radiant's brand guide into an AI-readable brand system, served through an MCP so any LLM can use it (not Claude artifacts, which only work inside Claude). Apply the same method the XDS team used for its design-system contracts.

- First order of business: the structure, then the overall company style guide (colors, fonts, logo).
- Then voice and tone contracts.
- Find a good published brand guideline, use it as the template, fill in Radiant's values.
- Existing team skills are the source material: Josh's presentation-layout skills and the marketing voice/tone skills.
- Not "install a skill": the MCP returns the contract, the agent follows it.
- Document how the contracts are created, so the process can be reused for other organisations.

## Proposed structure

Three layers. Each layer points to the one above it, never copies its values.

1. **Foundations:** logo, colors, fonts, icons and imagery (like XDS design tokens).
2. **Voice and tone:** personality, word choices, banned phrases, tone by audience and channel, approved boilerplate.
3. **Artifacts:** deck slides, one-pager, email, social post (like XDS components and page layouts).

Every contract has the same three parts:

| Part | Holds |
|---|---|
| Usage | When to use, when not to use, how to pick a variant, accessibility and contrast rules |
| Technical | Exact values: hex codes, font names and sizes, minimum sizes, clear space, character limits |
| Metadata | id, layer, version, owner, source, approval status |

Example:

```yaml
id: color.teal-blue
layer: foundations
usage:
  when_to_use: [headings, key highlights, icons]
  when_not_to_use: [long body text]
  choosing_a_variant: "Primary accent. Coral only for a single call to action."
  accessibility: "On white, 14pt or larger only."
technical:
  hex: "#0596ae"
meta: { source: radiant-brand-colors skill, owner: Marketing, status: draft }
```

## What already exists in this repo

- **Artifact layer, technical side:** the `contract` block in `renderer/template/*.card.json` (slots, character limits, min/max items, refusal reasons).
- **Foundations, partly:** fonts in `renderer/template/fonts/`; hex values in the `radiant-brand-colors` skill.
- **Serving pattern:** `mcp/` (would need `list_contracts` / `get_contract`).
- **Missing:** every usage side.

## Creation process (Lam asked for this to be documented)

1. Collect sources: brand guide, Radiant brand skills, Josh's deck skills, shipped decks and pages.
2. An agent drafts contracts from the sources, given the structure above.
3. A person reviews every contract.
4. Build check, stop on failure: every color a layout names has a contract; every color pair passes WCAG contrast; character limits match the template cards.
5. The MCP serves the built contracts.

If no documentation exists, reverse-engineer usage patterns from shipped material instead.

## Open questions for Lam

- Format: YAML/JSON, Markdown, or both?
- Which published brand guideline to copy the structure from?
- Same MCP server as the CCR, or a separate one?
- The "70 to 90% accurate" figure quoted for read-and-follow was an estimate, not a measurement. Measure it: same deck with and without contracts.
