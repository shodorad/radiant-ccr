# Fact coverage for the radiant.digital home page

Generated Wed 2 Dec 2026, 18:25 from the records in `homepage/` as they stand in the CCR. A fact field is any field of the record type that is not a governance field.

**101 domain, proof and assembly records hold 362 filled fact fields of 898 the model defines (40%).** An empty field is a fact nobody has supplied, not an error.

| Record type | Records | Fact fields per record | Filled | Possible | Filled % | State |
|---|---|---|---|---|---|---|
| `a_home_page` | 1 | 17 | 14 | 17 | 82% | 1 approved |
| `d_client` | 7 | 8 | 28 | 56 | 50% | 7 draft |
| `d_credential` | 4 | 7 | 10 | 28 | 36% | 4 draft |
| `d_location` | 5 | 6 | 27 | 30 | 90% | 5 approved |
| `d_market` | 4 | 8 | 8 | 32 | 25% | 4 approved |
| `d_organization` | 1 | 15 | 7 | 15 | 47% | 1 approved |
| `d_person` | 13 | 17 | 65 | 221 | 29% | 13 approved |
| `d_persona` | 1 | 7 | 6 | 7 | 86% | 1 approved |
| `d_product` | 1 | 16 | 7 | 16 | 44% | 1 approved |
| `d_product_line` | 2 | 10 | 11 | 20 | 55% | 2 approved |
| `d_service` | 6 | 8 | 12 | 48 | 25% | 6 approved |
| `d_solution` | 2 | 9 | 5 | 18 | 28% | 2 approved |
| `d_sub_market` | 16 | 7 | 33 | 112 | 29% | 16 approved |
| `d_use_case` | 32 | 7 | 101 | 224 | 45% | 32 approved |
| `f_claim` | 3 | 9 | 15 | 27 | 56% | 3 draft |
| `f_metric` | 3 | 9 | 13 | 27 | 48% | 3 draft |
| `g_brand_voice` | 1 | 9 | 5 | 9 | 56% | 1 approved |
| `g_channel_spec` | 1 | 9 | 7 | 9 | 78% | 1 approved |
| `g_guardrail` | 7 | 7 | 29 | 49 | 59% | 7 approved |
| `g_render_recipe` | 2 | 8 | 16 | 16 | 100% | 2 approved |
| `g_skill` | 2 | 10 | 18 | 20 | 90% | 2 approved |

## Left in draft, and why

These records are in the CCR and are withheld from every channel until someone approves them.

- `client.consumer-financial-protection-bureau`, `client.u-s-government-publishing-office`, `client.navy-federal-credit-union`, `client.the-university-of-chicago`, `client.baylor-college-of-medicine`, `client.noble-corporation`, `client.webcom`: The preview shows this client's logo under "Trusted by". No record of logo or naming permission has been supplied, so naming stays prohibited and there is no client reference. Client type, market and industry are inferred from the name.
- `credential.cmmi-dev-level-3`, `credential.iso-9001-2015`, `credential.iso-27001-2013`, `credential.iso-20000-1-2018`: Listed on radiant.digital's federal contract vehicles page (source link, read 2 Dec 2026). The page does not state the holder (Radiant Digital or BeaconGov), the certifying body, the certificate number or the validity dates, so the record stays in draft until an owner supplies them.
- `claim.telecom-service-capacity`, `metric.telecom-service-capacity`: The designer's preview shows "5×" service capacity for a Fortune 15 telecom. The published case study (source link, read 2 Dec 2026) carries "5x" in its title only: its body states a 50% increase in monthly ticket processing capacity and 10x faster processing speed, and gives no baseline, period or method for 5x. A metric needs a method before approval, so the statistic stays in draft and the page states no figure.
- `claim.telecom-monthly-ticket-capacity`, `metric.telecom-monthly-ticket-capacity`: Stated in the body of the published case study (source link, read 2 Dec 2026), with no baseline, period or method. A metric needs a method and an SME verification before approval. Approving this claim, with a method, and making it the home page's featured claim puts it on the page.
- `claim.industrial-iot-feature-launch-time`, `metric.industrial-iot-feature-launch-time`: Stated in the published case study (source link, read 2 Dec 2026), which gives the development cycle before and after. No SME has verified it and the method field is empty. The client described is an industrial IoT company supported by Radiant Digital; check brand separation before use.

## Empty fact fields, by record

Each line is a question for whoever owns the record.

### `a_home_page`

- `home_page.radiant-digital`: Client references; Messages; Positioning theme

### `d_client`

- 7 records (client.consumer-financial-protection-bureau, client.u-s-government-publishing-office, client.navy-federal-credit-union, ...): Anonymized label; CRM ID; Logo; Parent client

### `d_credential`

- `credential.cmmi-dev-level-3`: Identifier; Valid from; Valid until
- `credential.iso-9001-2015`, `credential.iso-27001-2013`, `credential.iso-20000-1-2018`: Identifier; Issuer (placeholder); Level; Valid from; Valid until

### `d_location`

- `location.hyderabad-office`, `location.bengaluru-office`, `location.singapore-office`: Region or state

### `d_market`

- `market.federal`, `market.state-and-local`, `market.education`, `market.commercial`: Buying process; Preferred proof; Compliance requirements; Contract vehicles; Parent market; Buyer personas

### `d_organization`

- `organization.radiant-digital`: CAGE code; Employee range; Founded; Legal name (placeholder); NAICS codes; Credentials; Parent organization; UEI

### `d_person`

- 13 records (person.shankar-rachakonda, person.sandeep-sawhney, person.balaram-dandu, ...): Attribution format; Consent to attribute; CRM ID; Education; Headshot; LinkedIn; Client; Credentials; Expertise; Location; Services delivered; Years of experience

### `d_persona`

- `persona.enterprise-and-agency-technology-leader`: Objections

### `d_product`

- `product.tracklynk-lite`: Demo status; Demo link; Deployment options; Product media; Pricing model; Compliance; Personas; Platform; Use cases

### `d_product_line`

- `product_line.tracklynk-ai`: Logo; Previous names; Personas; Platform; Website
- `product_line.cockpit-ai`: Domain; Logo; Personas; Website

### `d_service`

- `service.digital-strategy-and-experience`, `service.product-development-and-integration`, `service.cloud-transformation`, `service.analytics-data-science`, `service.organizational-transformation`, `service.skilled-workforce-solutions`: Engagement models; Capabilities; Markets; Personas; Products supported; Solutions

### `d_solution`

- `solution.ai-governance`: Demo status; Components; Graduated to product; Product line; Services; Use cases
- `solution.rain`: Factual definition (placeholder); Demo status; Components; Graduated to product; Product line; Services; Use cases

### `d_sub_market`

- `sub_market.federal-defense`: Buying process; Preferred proof; Contract vehicles; Buyer personas
- 15 records (sub_market.federal-health-and-human-services, sub_market.federal-homeland-security, sub_market.federal-treasury, ...): Buying process; Preferred proof; Compliance requirements; Contract vehicles; Buyer personas

### `d_use_case`

- 27 records (use_case.federal-defense-legacy-systems, use_case.federal-defense-fragmented-data, use_case.federal-health-and-human-services-data-interoperability, ...): Products; Services; Solutions; Use case group
- `use_case.federal-commerce-cloud-migration`, `use_case.state-and-local-children-and-families-outdated-it-systems`, `use_case.state-and-local-commerce-resistance-to-change`, `use_case.commercial-financial-legacy-systems`, `use_case.commercial-oil-and-gas-workforce-skills`: Products; Solutions; Use case group

### `f_claim`

- `claim.telecom-service-capacity`, `claim.telecom-monthly-ticket-capacity`, `claim.industrial-iot-feature-launch-time`: Supporting engagements; Subject product; Subject service; Superseded by

### `f_metric`

- `metric.telecom-service-capacity`, `metric.telecom-monthly-ticket-capacity`: Baseline; Method; Measurement period; Engagement; Product
- `metric.industrial-iot-feature-launch-time`: Method; Measurement period; Engagement; Product
