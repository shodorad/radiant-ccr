# Website CMS (radiant.digital home page)

A plain headless Drupal 11 that holds the published home page. It is
separate from the CCR: its own DDEV project (`radiant-site`, MariaDB), its
own database, no shared code or config.

Content is generated from the CCR and written here by the `publisher` user
through JSON:API (see `../demo-bridge`). The front end (`../site-web`) reads
it anonymously. The CCR stays the generation layer and the raw data; this is
what the website serves.

## Build

```bash
./scripts/rebuild.sh     # destroys the local DB: install, content model, export
```

Admin: https://radiant-site.ddev.site/user/login (admin / admin locally).
The publisher's password comes from `SITE_PUBLISHER_PASS` (local default
`demo-publisher`).

## Content model

Built by `scripts/build-model.php`; exported to `config/sync`.

| Type | Fields |
|---|---|
| `home_page` | title tag, meta description, eyebrow, headline, summary line; statistic (value, label, qualifier, source link); clients; heading and paragraph for solutions, markets, use cases, leadership and careers; enablers line; closing call to action; address; ordered references to the types below; CCR sources; sections left out; publish notes |
| `leader` | name, job title, group (executive, senior, practice) |
| `solution` | name, summary, placeholder flag; link label and link target (set here, not by the CCR) |
| `service` | name, summary |
| `market` | name, segments |
| `use_case` | name, market, summary |

Every type carries `field_ccr_key` and `field_ccr_revision`: the CCR record
and revision the content came from. The home page also lists, per text
field, the message it came from (`field_ccr_sources`), and each section the
CCR left out with the reason (`field_omitted`).

## Interfaces

| Call | Who | Result |
|---|---|---|
| `GET /jsonapi/node/home_page?include=field_solutions,field_services,field_markets,field_use_cases,field_leaders` | Anyone | The published page |
| `POST`, `PATCH`, `DELETE /jsonapi/node/<type>` | `publisher` only (HTTP Basic) | 401 for anyone else |

Navigation, button labels and images are site chrome and live in the front
end, not here and not in the CCR.
