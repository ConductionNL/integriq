# Tasks — native data-gathering provider (Specter ingestion migration)

> Proposal only. No Integriq engine code changes: the fetch → map → upsert
> → cron path already exists on `development` and is live-verified for ten
> connectors. This change lands configuration (`register.d` fragments) plus the
> positioning / boundary / parity contract. Each capability GAP is a separate
> follow-up change (the oc#97 / oc#94 / oc#107 pattern).

## Contract and boundary (spec)

- [x] Confirm the gather contract shape against the shipped `tenderned.json`
  bundle (Source + Mapping×2 + Synchronization + Job; `targetType:
  "register/schema"`, `targetId: "spectr/tender"`) and against
  `SynchronizationService` / `JobService` / `Cron/JobTask` at HEAD — confirmed
  and enforced by `tests/Unit/Settings/GatherContractTest.php` for all ten
  Wave-0 fragments (register/schema target, own Source and Mappings, Job via
  `SynchronizationAction`); the cron class lives at
  `lib/BackgroundJob/JobTask.php` (a `TimedJob`), not `lib/Cron/`
- [x] Confirm the Integriq-vs-leaf split against OpenRegister
  `integration-leaf-foundation` and `object-source-providers` (transport-only
  source = no Synchronization + no Job; leaf = per-object live read) —
  OpenRegister main carries `Service/Integration/IntegrationProvider` and
  `Service/ObjectSource/ObjectSourceProvider`; `GatherContractTest` asserts the
  BRP/KvK/xWiki seeds ship no Synchronization or Job and no shipped
  Synchronization gathers from them
- [x] Confirm the flow-reaction seam: OpenRegister emits object-created/updated
  events on write; or#2068 trigger set consumes them; no gather-side flow-engine
  dependency — gathered rows are written through OpenRegister's
  `ObjectService::saveObject` (which raises `ObjectCreatedEvent` /
  `ObjectUpdatedEvent`); `GatherContractTest` asserts JobTask, JobService,
  SynchronizationAction and SynchronizationService import no flow-engine class

## Wave 0 — formalize the ten live-verified connectors as register.d fragments

- [x] Land `tenderned` connector fragment (`isEnabled: true`); verify
  self-provision on `occ app:enable` — landed at
  `lib/Settings/register.d/tenderned-connector.json`; already present as live
  Integriq objects on the shared dev instance (localhost:8080) prior to
  this change (created during authoring/live-verification), confirmed intact
  (Source+Mapping×2+Synchronization+Job, Job `isEnabled:true`,
  `interval:604800`) and re-verified live 2026-07-25: `tender` register/schema
  (spectr id 2444/4369, v1.2.0, matches this repo's schema exactly — no
  drift) went from 0 → 110 real objects on a fresh `/run`
  (`tenderned-to-spectr-tender`), field-mapping spot-checked
  (sourceRef/displayName/title/organisation/procedure/typeOpdracht/isEuropean/
  tenderUrl all correctly populated on a real notice)
- [x] Land `nextcloud_marketplace` connector fragment (`isEnabled: true`) —
  landed at `lib/Settings/register.d/nextcloud-marketplace-connector.json`;
  already present + intact (same as above); `marketplaceApp` schema (id 4386,
  v1.0.0, matches repo exactly) re-verified live: contributed real NC App
  Store rows into the 0 → 136 combined `marketplaceApp` delta on a fresh
  `/run` (`nextcloud-appstore-to-spectr-marketplaceapp`)
- [x] Land `dpg_registry` connector fragment (`isEnabled: true`) — landed at
  `lib/Settings/register.d/dpg-registry-connector.json`; imported fresh this
  change (was not yet present on the shared instance); re-verified live: `/run`
  (`dpg-registry-to-spectr-marketplaceapp`) contributed real DPG rows into the
  same 0 → 136 `marketplaceApp` delta, confirmed via a direct fetch of the
  `aam-digital` record (matches IMPORT.md's own historical spot-check exactly)
- [x] Land `latvia_iub` connector fragment (daily `interval`, `isEnabled:
  true`) — landed at `lib/Settings/register.d/latvia-iub-connector.json`;
  already present + intact on the shared instance (Job `interval:86400`,
  `isEnabled:true`); not re-run live this change (scope: 3+ live-verified,
  chose tenderned/nc_marketplace/dpg_registry) — object+job configuration
  confirmed idempotent (no duplicates) via a repeat `configurations/import`
- [x] Land `germany_bund` connector fragment (`isEnabled: true`) — landed at
  `lib/Settings/register.d/germany-bund-connector.json`; already present +
  intact, not re-run live this change (same scope note as latvia_iub)
- [x] Land `boamp_france` connector fragment (`isEnabled: true`) — landed at
  `lib/Settings/register.d/boamp-france-connector.json`; already present +
  intact, not re-run live this change (same scope note as latvia_iub)
- [x] Land `australia_austender` connector fragment (`isEnabled: true`) —
  landed at `lib/Settings/register.d/australia-austender-connector.json`;
  imported fresh this change (was not yet present), confirmed one Source +
  Mapping + Synchronization + Job created (no duplicates on repeat import),
  not run live this change
- [x] Land `greece_diavgeia` connector fragment (`isEnabled: true`) — landed
  at `lib/Settings/register.d/greece-diavgeia-connector.json`; imported fresh
  this change, confirmed one set created (no duplicates), not run live this
  change
- [x] Land `sweden_avropa` connector fragment (RSS; `isEnabled: true`) —
  landed at `lib/Settings/register.d/sweden-avropa-connector.json`; imported
  fresh this change, confirmed one set created (no duplicates), not run live
  this change
- [x] Land `austria_datagvat` connector fragment (gzip/JSONL; `isEnabled:
  true`) — landed at `lib/Settings/register.d/austria-datagvat-connector.json`;
  imported fresh this change, confirmed one set created (no duplicates), not
  run live this change
- [x] For each: re-verify a real `/run` after import (found/created then
  updated/created:0), confirming the target schema is current (re-import the
  target register version-gated if drift is found) — done for the 3 chosen
  (tenderned/nextcloud_marketplace/dpg_registry) above; both target schemas
  (`tender` v1.2.0, `marketplaceApp` v1.0.0) confirmed current against this
  repo's `spectr/register/spectr_register.json`, no drift found, no re-import
  needed. The remaining 7 are imported+scheduled (Job enabled with a real
  interval) but not individually re-run live in this change — flagged as a
  follow-up live-verify for whoever next touches this instance

## Wave 1 — enable drafts unblocked by now-landed capabilities

- [x] `ted_eu`: enable multi-page fetch via the landed POST-body pagination
  (oc#94); live-verify past page 1
  - Landed at `lib/Settings/register.d/ted-eu-connector.json`, ported from
    `spectr/connectors/ted_eu.json`: Source enabled (`listMethod: POST`, static
    JSON body), Synchronization `paginationIn: "body"` / `paginationQuery:
    "page"` / `maxPages: 5`, Job disabled at version 1.0.1 like the Wave-0
    jobs. Pinned by `GatherContractTest` (now listing it) and
    `TedEuConnectorFragmentTest` (the body, page 2 written into it through
    `CallService::applyBodyPagination()`, the Job, the Mapping over a notice
    in TED's shape).
  - Live-verified 30 Nov 2026 on a sandbox (Nextcloud 34.0.6, PostgreSQL 16,
    OpenRegister main, Integriq development, spectr register imported):
    self-provisioned on `occ app:enable`, `maxPages` set to 2 on the live copy,
    `POST /api/synchronizations/ted-eu-to-spectr-tender/run`: found 100, and
    all 50 notices of page 1 and all 50 of page 2 (no overlap) are in
    `spectr/tender`; a second run skipped 100 (hash dedup).
  - Three defects of the spectr draft found by that run and fixed here:
    (1) TED's `publication-date` is `2026-11-30+01:00`, which the tender
    schema's `date` format refused for every row (the run still reported
    `created: 100`, see below); the date part is kept, and the lot deadline
    becomes a `date-time` at the start of that day with its offset. (2) The
    search was unsorted, so TED answered oldest first (2016 notices); sorting
    by `publication-date` pages unstably (32 of page 2's 50 repeated page 1),
    so the body sorts `SORT BY publication-number DESC` (unique, year first).
    (3) The country was the first two letters of TED's three-letter code
    (POL became PO, AUT became AU); a table of the EU, EEA and candidate
    countries now maps it. `description-proc` is a language dictionary and
    takes its first language, like the title.
  - Found, not fixed here: the run result counted `created: 100` while the
    bulk write had rejected all 100 rows (logged as "Bulk target write
    rejected rows", `invalid: 100`); and OpenRegister leaves the tender's
    `organisation` property empty although the mapping renders it (checked
    with `POST /api/mappings/test`), which hits the tenderned connector too.
- [x] `slovenia_ocds`, `romania_seap`, croatia OCP-mirror: enable via the landed
  gzip/JSONL path (oc#97); live-verify against a small year-slice file first
  - Landed `slovenia-ocds-connector.json` and `romania-seap-connector.json`
    ported from `spectr/connectors`: Source enabled, Synchronization
    `format: "jsonl"` on `full.jsonl.gz`, Job disabled at 1.0.1. The mappings
    now unset empty optional fields (organisation, description, dates,
    procedure, category, estimated value) instead of writing an empty string
    the tender schema's date formats refuse. Pinned by `GatherContractTest`
    and `OcdsBulkConnectorFragmentTest` (a full and a sparse release).
  - Live-verified 30 Nov 2026 on the same sandbox, the live copies pointed at
    a single-year export: Slovenia `2006.jsonl.gz` found 965, created 965, a
    re-run skipped 965; Romania `2007.jsonl.gz` (12,603 records) read its
    first batch, found 5,000, created 5,000, and resumed at batch 2
    (`batch_limit_reached`). No row was rejected or carries a template
    path.
  - Croatia through the OCP mirror (publication 80), `croatia-eojn-connector.json`:
    the spectr draft pointed at the NIAS-walled native source and lacked
    `format: "jsonl"`; it now reads the mirror like the other two, and its
    closing date keeps its time (`date-time`). Live: `2018.jsonl.gz` read its
    first batch, found 5,000, created 5,000, resumed at batch 2.
- [x] `awesome_selfhosted` (markdown), `openalternative` / `don_oss_register` /
  `wikipedia_comparisons` (HTML/CSS-selector): enable via the landed markdown/HTML
  fetchers (oc#107); live-verify
  - Target settled 30 Nov 2026 (FINISH-ORDER decision, option a): the rows
    go into a new spectr schema `ossProduct` (sourceRef, displayName, name,
    url, description, tags, license, source), added additively in
    ConductionNL/spectr#29 (register 1.0.0 -> 1.1.0). Nothing goes into the
    curated `competitor` schema; competitor analysis promotes rows by hand.
  - Landed as `awesome-selfhosted-connector.json`,
    `openalternative-connector.json`, `don-oss-register-connector.json` and
    `wikipedia-comparisons-connector.json`: Source on, weekly Job off until
    the spectr register 1.1.0 is installed, pinned by
    `OssCatalogueConnectorFragmentTest` (the engine's own parsers and the real
    Mappings over page-shaped bodies) and listed in `GatherContractTest`.
  - Changed from the spectr drafts after reading the live pages on 30 Nov
    2026: openalternative's home page now renders its tool cards server-side
    (42 per page, `?page=1..21`), so it reads the listing instead of the
    parked sitemap + N+1; sponsor cards are skipped by a condition. DON's
    card list class is a build hash, so the selector is `li[aria-posinset]`,
    and `/repositories?page=N` pages the whole register instead of its first
    20 rows. Wikipedia's REST endpoint answered 429, the article page 200,
    so the source reads `/wiki/<article>`.
  - Offline run of the same parse -> condition -> mapping chain over the live
    bodies fetched 30 Nov 2026: awesome-selfhosted 1,270 rows, openalternative
    42 per page, DON 20 per page, Wikipedia CRM systems 31 rows (30 distinct
    articles); every row carries every required field and an absolute URL.
  - Live-verified 30 Nov 2026 on a sandbox (Nextcloud 34.0.6, PostgreSQL 16,
    OpenRegister main, Integriq this branch, the spectr register 1.1.0 from
    spectr#29 imported through `/api/configurations/import`): awesome-selfhosted
    found 1,270, created 1,270; openalternative found 1,007 cards, skipped 126
    sponsor cards, created 881; DON found 74, created 74 (the register's
    default publiccode.yml listing, the site's own count); Wikipedia CRM
    systems found 31, created 31. Invalid 0 everywhere; `ossProduct` held
    1,270 / 881 / 74 / 30 rows by `source` (two Wikipedia rows link the same
    article and share one row) and `competitor` 0. Re-runs created nothing
    (DON skipped 74, Wikipedia skipped 30 and updated the shared row).
  - The live run caught one defect the unit test now pins: the openalternative
    condition was a JsonLogic object, and the synchronization schema types
    `conditions` as an array, so the import skipped that synchronization; it
    is now a list of one condition.
  - `CatalogRegistrySeedGoldenTest` re-pinned: the catalog gained exactly the
    four new sources, the 94 existing entries and payloads are unchanged.
- [x] `estonia_rhr` (35.9 MB/mo XML): keep `isEnabled: false`; run one watched
  large-file `/run` before enabling; note the memory risk in its `$comment`
  - Landed as a draft, `estonia-rhr-connector.json`: Source and Job off,
    listed with the drafts in `GatherContractTest`, `$comment` naming the
    large-file streaming GAP with the watched run's numbers.
  - Watched run 30 Nov 2026 (same sandbox, source enabled on the live copy
    only, October 2026: 36.6 MB, 1,087 notices). The first run found 1,087
    and every one was invalid: `SynchronizationService::xmlToArray()` dropped
    every namespaced child, and all eForms fields are `cbc:`/`cac:`. It now
    keeps namespaced children under their local name (the "namespace-stripped"
    shape design.md lists as HAVE, and the shape sweden-avropa's `dc:creator`
    mapping expects), pinned in `SynchronizationServiceXmlAndTriggerHelpersTest`
    and `EstoniaRhrConnectorFragmentTest`. Then a create run took 14 s and a
    forced update of all 1,087 took 532 s: 1,027 rows (the distinct notice
    IDs), 1,005 with a closing date, 1,001 with a tender URL. The largest PHP
    worker grew from 375 MB to 632 MB (create) and from 404 MB to 837 MB
    (update), above Nextcloud's recommended 512 MB `memory_limit`: the
    connector stays disabled until streaming parse lands.
  - The draft's closing date was a bare date with offset, which the tender
    schema's `date-time` refused (23 of 27 rows of one batch); it is now the
    first lot's deadline with its EndTime, and the lot fields read the first
    lot of a multi-lot notice.

## Wave 2 — one follow-up change per capability GAP, then the connector

- [x] Open follow-up: offset/cursor pagination beyond page 1 (`start`/`rows`,
  `limit`/`offset`) + a `sourceConfig.pageOffset` knob → unblocks
  germany/france multi-page and many EU portals — landed on development as
  `sourceConfig.paginationMode: "offset"` with a page size
  (`SynchronizationService::paginationValueFor()`, CKAN `start`/`rows`
  recognised); enabling germany/france multi-page still needs a watched run
- [x] Open follow-up: CSV / delimited parse → unblocks `ireland_etenders`,
  `canada_canadabuys` — landed through `mapping-formats-and-lookups`
  (REQ-MFL-001: a synchronization with `sourceConfig.format: "csv"`, with
  `csvDelimiter` / `csvEnclosure` / `csvHeader`); both drafts ship disabled
  until their synchronization is switched to it and run live once
- [x] Open follow-up: `.zip` multi-member archive iterate → unblocks
  `spain_placsp` — landed in this change: a page that is a zip archive
  (`Source.configuration.decompress: "zip"`, a `.zip` endpoint, or the zip
  signature) has every file member read with the synchronization's own parser
  and the objects joined (`SynchronizationService::readZipPage()` over
  `ZipArchiveMembers`); `Source.configuration.zipMembers` narrows the members by
  shell pattern; an unreadable member or an archive over 1000 members / 256 MiB
  unpacked fails the page instead of emptying it. Pinned by
  `ZipArchiveMembersTest` and `SynchronizationZipPageTest`. The
  `spain-placsp` draft now carries `zipMembers: "*.atom"` and stays disabled
  until one watched live run confirms a month fits the memory cap
- [x] Open follow-up: N+1 two-hop (id-list then per-id detail fetch) → unblocks
  `italy_anac`, `saashub`, `sourceforge` — already on development: a
  synchronization's `sourceConfig.extraDataConfigs` fetches a per-object
  detail endpoint (`staticEndpoint` filled with the listed object's id, or
  `dynamicEndpointLocation`) and merges it (`keyToSetExtraData` /
  `mergeExtraData`) through `fetchExtraDataForObject()`
  (synchronization-engine REQ-002). The `italy-anac` draft stays disabled
  until its synchronization is switched to it and run live once
- [x] Open follow-up: wildcard / recursive `resultsPosition` → unblocks
  `dutch_laws_bwb` lawArticle — landed in this change: a `resultsPosition`
  with a `*` segment (each element of the list there; a single object counts
  as one) or a `**` segment (any depth, each match once) is resolved by
  `WildcardResultsPath` from `SynchronizationService::getAllObjectsFromArray()`;
  a fixed dot path reads exactly as before. Pinned by `WildcardResultsPathTest`
  and `SynchronizationWildcardPositionTest`. The `dutch_laws_bwb` draft itself
  is still left (see the Wave-2 draft list below)
- [x] Open follow-up: incremental / since-watermark fetch cursor → high-volume
  daily feeds — already on development: `syncMode: "incremental"` exposes the
  stored `cursorWatermark` as `{{ cursor }}` to `sourceConfig.endpoint` and
  `sourceConfig.query`, advances it only after a complete fetch and never runs
  the deletion sweep (synchronization-engine REQ-016 to REQ-019); a feed opts
  in per synchronization
- [x] Open follow-up (deferred, likely ETL): large-file streaming
  decompress/parse; JS-rendered SPA headless render (`fedramp`)
  - Moved out, not built here (5 Dec 2026, lane integriq-1): both are new
    engine capabilities (a streaming parser, a headless browser), not
    connector configuration. `fedramp` has no draft in `spectr/connectors`
    to port either. A follow-up change takes them when a feed needs them
- [x] Ship each Wave-2 connector draft `isEnabled: false` with a `$comment`
  naming its gap and follow-up change until that change lands
  - Shipped (Source and Job `isEnabled: false`, `$comment` opens with
    `INTEGRIQ DRAFT ... GAP:`): `ireland-etenders-connector.json`,
    `canada-canadabuys-connector.json`, `spain-placsp-connector.json`,
    `italy-anac-connector.json`, ported from `spectr/connectors`; pinned by
    `GatherContractTest::testADraftShipsDisabledWithItsGapNamed` and the
    wiring test. Left: `dutch_laws_bwb` (its fragment also seeds `spectr`
    `law` objects, which Integriq fragments do not carry yet), `saashub`,
    `sourceforge`, `fedramp` (no draft exists in `spectr/connectors`)
  - 2026-12-05 (lane integriq-1): `dutch-laws-bwb-connector.json` shipped as
    a draft (GAP: the two-hop article fetch and the `lawRef` lookup); the five
    spectr `law` seed objects are not carried, spectr seeds its own data.
    `saashub`, `sourceforge` and `fedramp` have no draft in `spectr/connectors`
    (checked on its main), so there is nothing to port; they are moved out to
    a follow-up change that writes them from scratch

## Wave 3 — credential/broker-gated connectors (parked)

- [x] Land `belgium` (OAuth2), `github_competitors` / `github_releases`
  (apikey), `norway_doffin` (broker `credentialRef`), `g2` / `builtwith` /
  `wappalyzer` / `saashub` (commercial keys) as fragments, `isEnabled: false`,
  secrets as `<PLACEHOLDER>` or broker reference; unpark each via its own change
  - Shipped: `belgium-connector.json` (credentials `<PLACEHOLDER>`),
    `norway-doffin-connector.json` (broker `credentialRef: doffin`), both with
    Source and Job disabled. Left: `github_competitors` (two synchronizations
    and `spectr` `competitor` seed objects in one fragment), `g2` /
    `builtwith` / `wappalyzer` / `saashub` (no draft exists in
    `spectr/connectors`)
  - 2026-12-05 (lane integriq-1): `github_competitors` shipped as two drafts
    of one synchronization each, `github-repos-connector.json` (source
    `github-competitors`, into `trackedRepo`) and
    `github-releases-connector.json` (source `github-competitors-releases`,
    into `competitorActivity`), PARKED on a GitHub token (`token
    <PLACEHOLDER>`); sources named apart from the `github-api` template; the
    three spectr `competitor` seed objects are not carried. `g2`,
    `builtwith`, `wappalyzer` and `saashub` have no draft to port (checked);
    moved out to a follow-up change. Catalogue golden digests moved with the
    three fragments. PHPUnit `tests/Unit/Settings`, `Repair`, `AppInfo`,
    `CatalogRegistry*`: 980 tests OK

## Out of scope (stay Python)

- [x] Document that the analytics/scoring scripts (`sync_adoption_metrics.py`,
  relevance/classification, `run_sync.py` orchestration) are NOT ingestion and
  remain scheduled Python jobs (earlier routing decision) — no Integriq
  connector for these
- [x] Document the dead tendrils (croatia native NIAS login-wall; dead legacy
  APIs) as not-addressable, per `spectr/connectors/IMPORT.md` — both in
  `docs/features/data-gathering.md`, "What stays outside Integriq"

## Validation

- [x] `openspec validate native-data-gathering-provider --strict` clean
  (re-confirmed on the Wave-0 landing branch)
- [x] Cross-check no overlap with or#2067 / or#2068 / or#2070 / or#2071:
  this change adds no flow node, trigger, or runtime — it adds connector
  fragments, a contract test and a feature page only
