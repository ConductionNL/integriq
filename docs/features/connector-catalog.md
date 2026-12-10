# Connector Catalog

The Catalog page (`/catalog` in the Integriq app) is a browsable card grid of every integration capability the app ships — connector adapters, seeded source templates, and importable configuration templates. It is the onboarding surface for operators: instead of reading code or calling the API, you can discover what exists, see whether it is active, and enable or instantiate it in one click.

## What the catalog lists

Every card corresponds to real, already-shipped code — no entry is invented:

| Kind | Examples | Where it comes from |
|---|---|---|
| Adapter | Azure Virtual Desktop, SharePoint Online, Microsoft 365, S3, PDOK, Digikoppeling, Berichtenbox, DSO | OpenRegister's `IntegrationRegistry` (registered category adapters) plus a static descriptor list for the built-in adapters not yet registered there |
| Source template | BRP HaalCentraal, KvK Handelsregister, xWiki, OpenCorporates, SMS/WhatsApp channels | The `lib/Settings/register.d/*-source.json` seed fragments |
| Configuration template | (importable configuration documents) | Exported configuration files (see below) |

Catalog entries are materialised as `catalog_item` OpenRegister objects by the `MaterializeCatalogItems` repair step, which runs on every `occ upgrade` / app enable and upserts by a stable `kind:slug` key — re-runs never duplicate. A newly registered `IntegrationRegistry` provider appears automatically on the next run, with no frontend change.

## Status badges and the two dormancy mechanisms

Each card carries a live status badge:

- **available** — the item is usable right now. Note that seeded sources in *mock mode* count as available: they are reachable and return realistic canned data until you configure real credentials.
- **dormant** — the item is present but inactive.

Two distinct mechanisms control dormancy, and the detail dialog dispatches accordingly:

- **flag-gated** (e.g. PDOK behind `pdok.feature_flag`, Berichtenbox behind `logius.berichtenbox.feature_flag`): the "Enable" action flips the app-config flag.
- **mock-seeded** (e.g. the xWiki source seeded with `isEnabled: false`): the "Instantiate" action creates or enables the Source object from its seed template.

The detail dialog re-checks the live status when it opens (`GET /api/catalog/items/{id}/status`), so a stale card never offers an action that has already been taken.

## Bookkeeping connectors

shillinq's integrations page lists integriq's catalogue filtered on six bookkeeping categories: `Bank`, `Payments`, `E-invoicing`, `Tax filing`, `Commerce` and `Payroll`. These names are a contract (`CatalogRegistryService::BOOKKEEPING_CATEGORIES`): a bookkeeping connector template gets one of them through `SLUG_CATEGORY_OVERRIDES`, and `CatalogRegistryServiceTest::testEveryBookkeepingTemplateHasABookkeepingCategory` fails, naming the slug, when one does not. Add a new bookkeeping slug to that test's list.

| Template | Slug | Category |
|---|---|---|
| Peppol access point | `peppol-access-point` | E-invoicing |
| PSD2 bank aggregator | `psd2-bank-aggregator` | Bank |
| Corporate card feed | `corporate-card-feed` | Bank |
| Mollie payments | `mollie-payments` | Payments |
| ECB euro reference rates | `ecb-eurofxref-daily` | Bank |
| WooCommerce, Shopify, Lightspeed shops | `woocommerce-shop`, `shopify-shop`, `lightspeed-shop` | Commerce |
| Digipoort SBR | `digipoort-sbr` | Tax filing |
| Loket, Nmbrs, payroll SFTP drop | `loket-payroll`, `nmbrs-payroll`, `payroll-sftp-drop` | Payroll |

### shillinq's connection families

shillinq declares fifteen connection families in its `lib/Settings/connections.json`. Each ends here with the template that serves it or a reason there is none (#3866). A template exists only where a published interface could be checked and an integriq source can reach it. A family names its template with `sourceTemplate` in that file (already part of `lib/Settings/connections.schema.json`), so **Add integration** on the connection row offers it first. `CatalogRegistryServiceTest::testEveryShillinqFamilyTemplateIsInTheCatalogue` fails, naming the family, when a template below leaves the catalogue.

| Family | Template (`sourceTemplate`) | Reason |
|---|---|---|
| `digipoort-sbr` | `digipoort-sbr` | |
| `salarisbureau` | `nmbrs-payroll`, `loket-payroll` or `payroll-sftp-drop` | One per bureau; `payroll-sftp-drop` for a bureau without an API. |
| `mollie` | `mollie-payments` | |
| `deposit-payment` | `mollie-payments` | A deposit or no-show fee is a Mollie payment; no second connector. |
| `bunq` | `psd2-bank-aggregator` | bunq's own API needs a registered device and a signed session, which a plain integriq source does not do. bunq accounts are read as PSD2 accounts through the aggregator. |
| `treasury-rates` | `ecb-eurofxref-daily` | A market data provider has no template: none was named. |
| `kvk` | `kvk` | Listed under Government registers, so it does not show among shillinq's bookkeeping categories. The connection row still links it. |
| `cbs-iv3` | `digipoort-sbr` | Iv3 is an SBR delivery through Digipoort. |
| `bzk-sisa` | `digipoort-sbr` | SiSa is an SBR delivery through Digipoort. |
| `cbs-bestanden` | `digipoort-sbr` | Only for the surveys CBS takes over SBR. The other surveys are web questionnaires without a published interface. |
| `ib47` | none | No published interface for the IB47 statement was found. Where the organisation files it through Digipoort, `digipoort-sbr` carries it. |
| `uwv` | none | No published UWV interface for the payroll tax return status was found. The status of a filing comes back over Digipoort. |
| `rvo` | none | No published interface for WBSO, SNO or investment deduction requests was found. Ask RVO. |
| `csrd-esrs-xbrl` | none | No outside system: the taxonomy mapping and the iXBRL build run inside shillinq. |
| `ccm-rule-engine` | none | Optional, and no product was named. |

Each ships dormant, with its live binding (`rest` or `mollie`) and its credential as a broker reference (`configuration.authentication.credentialRef`), never a key: instantiating the template is the step where an administrator creates that credential. The sandbox sources of the same connectors in `lib/Settings/integriq_seed_data.json` (`peppol-sandbox`, `bank-aggregator-sandbox`, `card-provider-sandbox`, `payment-sandbox`) are for demos only; they are not catalogue items.

## Authorization

Enable/Instantiate is gated twice, per ADR-023:

1. **Action layer** — the `catalog.instantiate` action in the admin-configurable action matrix (Settings → Integriq → Action authorization), seeded admin-only.
2. **Data layer** — the underlying Source write still passes through OpenRegister's admin-only lock on the `source` schema, independent of the action matrix.

## Configuration export and import

The Catalog page header hosts the configuration import/export actions:

- **Export configuration** — pick a configuration group and download it as a slug-referenced JSON (OAS) document. Credentials (`apikey`, `secret`, `username`, `password`, JWT and authorization headers) are always stripped from the export.
- **Import configuration** — upload an exported document. The import is previewed first: you see what will be **created**, what will be **updated** (matched by slug), any **slug collisions**, and any **unresolved references** (slugs that do not exist in this environment — these block confirmation until you explicitly acknowledge them, because the referencing entity would import broken). Nothing is written until you confirm.

After a confirmed import, the summary lists every imported source under **credentials need re-entry** — exports always strip credentials, so open each imported source and re-enter them before use.

Both actions are gated by the `configuration.export` / `configuration.import` actions in the same matrix, seeded admin-only.

## API

| Endpoint | Purpose |
|---|---|
| `GET /api/catalog/items/{id}/status` | Live status re-check for one catalog item |
| `POST /api/catalog/items/{id}/instantiate` | Enable (flag-gated) or instantiate (source-backed) an item |
| `POST /api/configurations/{id}/export` | Download the redacted configuration document |
| `POST /api/configurations/import/preview` | Non-mutating import preview |
| `POST /api/configurations/import` | Confirmed import (`confirmed: true` required, HTTP 400 otherwise) |

Catalog listing itself uses OpenRegister's generic object API (`GET /apps/openregister/api/objects/integriq/catalog_item`) — there is no bespoke list endpoint.
