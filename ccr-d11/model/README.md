# CCR content model as data

These files are the machine-readable copy of the *Radiant CCR: Drupal
Configuration Spec v1.0*, sections 6 to 13. They are the single input to
`scripts/build-model.php`, which creates every bundle, field, vocabulary, form
display, workflow, role and JSON:API resource, after which
`scripts/export-recipe.sh` writes the result into `recipes/ccr_model/config`.

Change the model here, rebuild, re-export, and update the spec in the same
pull request (spec section 18).

| File | Spec section |
|---|---|
| `governance.yml` | 7 (shared governance and provenance fields) |
| `domain.yml` | 8 (18 domain bundles, plus `d_sub_market`, added 2 Dec 2026) |
| `fragment.yml` | 9 (11 fragment bundles) |
| `assembly.yml` | 10.1 (6 assembly bundles built in v1.0) |
| `generation.yml` | 11 (5 generation bundles) |
| `taxonomy.yml` | 12 (12 vocabularies, SKOS fields) |
| `workflow.yml` | 13 (states, transitions, roles, field permissions) |

## Field shorthand

| `type` | Drupal field | Notes |
|---|---|---|
| `string` | `string` | `max` defaults to 255 |
| `text` | `string_long` | "Text (plain, N)": `max: N` is enforced by `ccr_governance` |
| `long` | `string_long` | "Text (long)"; no formatted text anywhere (headless) |
| `markdown` | `string_long` | Markdown stored verbatim (skill bodies) |
| `list` | `list_string` | `values` is a list of labels (keys are derived) or a `key: label` map |
| `integer`, `decimal`, `date`, `boolean`, `link` | core types | `date` is date-only |
| `ref` | `entity_reference` → node | `target` lists bundles; never "any bundle" |
| `term` | `entity_reference` → taxonomy_term | `target` lists vocabularies |
| `user` | `entity_reference` → user | |
| `media` | `entity_reference` → media | `media: image` or `media: document` |

`card` is `1` (default) or `unlimited`. Where two bundles share a field
storage with different cardinality (for example `field_logo`), the storage is
unlimited and the single-value bundle is capped by a `ccr_governance`
constraint.

`req` is `true` (Drupal-required), `approval` (required before a record can
move to `approved`; used for approver-owned governance fields, which editors
cannot see) or omitted. Conditional requirements live in the bundle's
`rules`.

## Rule types (`rules:` on a bundle)

| `type` | Meaning |
|---|---|
| `one_of` | At least one of `fields` must have a value ("One required") |
| `required_if` | `fields` are required when `when_field` is (`operator: in`) or is not (`operator: not_in`) one of `values` |
| `min_count` | `fields` must hold at least `count` references before approval |

Field-level `ref_filter` restricts which referenced records are valid, for
example `field_ref_theme` must point at an `f_message` whose
`field_message_type` is `positioning_theme`.
