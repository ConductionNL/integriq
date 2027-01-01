# data-infra-connectors Specification

## Purpose

Data-infrastructure vendors (Postgres, MongoDB, S3, Kafka, etc.) register as
`IntegrationProvider`s under `lib/Service/Adapter/DataInfra/`, each extending
the shared `AbstractCategoryAdapterProvider`
(`lib/Service/Adapter/AbstractCategoryAdapterProvider.php`). `S3Adapter`
(`lib/Service/Adapter/DataInfra/S3Adapter.php`) is the reference
implementation, proving `object-read`/`object-write`/`object-list` against
an S3-compatible bucket via path-style HTTP requests. To add the next
vendor: create a new class extending `AbstractCategoryAdapterProvider`,
implement the `IntegrationProvider` metadata methods plus vendor-specific
read/write/list methods via `brokeredRequest()`, and register it in
`Application::registerIntegrationProviders()`.

KNOWN GAP: `S3Adapter` targets S3-COMPATIBLE endpoints using simple
bearer/API-key auth, NOT unmodified AWS S3 — OR's `CredentialBrokerService`
only supports templated-header secret injection, not AWS Signature Version 4
request signing, which native AWS S3 requires. True SigV4 support needs a
broker-side change (a new `authScheme: 'aws-sigv4'`) and is tracked as a
follow-up, not implemented here. The remaining named vendors stay explicit
backlog (see `openspec/changes/archive/2026-09-29-connector-category-adapter-scaffolding`).

## Requirements

### Requirement: Data-infrastructure connector adapters SHALL register through the integration registry per ADR-019, not as bespoke per-app HTTP clients (REQ-DIC-001)

Data-infrastructure connector adapters MUST register through the integration
registry per ADR-019. Every adapter for an infrastructure or domain data source —
relational databases (PostgreSQL, MySQL, MariaDB, Oracle, MSSQL),
NoSQL stores (MongoDB, Redis, Cassandra, Elasticsearch,
InfluxDB), data warehouses (Snowflake, BigQuery, Redshift,
Synapse), event streams (Kafka, RabbitMQ, NATS, Pulsar,
AWS SQS, Azure Service Bus), file/object systems (S3, GCS,
Azure Blob, SFTP, FTPS, WebDAV, MinIO) — MUST be implemented
as an `IntegrationProvider` registered through OR's integration
registry per ADR-019 and surfaced to consuming apps by a stable
slot slug. Adapter classes MUST live under
`lib/Service/Adapter/DataInfra/` and MUST NOT be embedded in any
sibling app (decidesk, opencatalogi, launchpad, etc.). Per ADR-022,
sibling apps consume these adapters by slot slug, not by
importing integriq PHP.

#### Scenario: Reviewer confirms no per-app data-infra HTTP client

- **GIVEN** any sibling app's `lib/Service/` tree
- **WHEN** scanned for direct imports of `MongoDB\Client`,
  `Predis\Client`, `Aws\S3\S3Client`, `Google\Cloud\BigQuery\BigQueryClient`,
  `Snowflake\\*`, `RdKafka\Producer`, `PhpAmqpLib\\*`, or
  any other infrastructure client library
- **THEN** no such imports SHALL exist in sibling apps; the
  capability MUST be consumed from integriq by integration
  slot slug.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

#### Scenario: Adapter registers via DI tag, not via runtime hack

- **GIVEN** a newly added adapter (e.g. `SnowflakeAdapter`)
- **WHEN** the container is built
- **THEN** the class MUST be tagged with `IntegrationProvider`
- @e2e exclude a static or manifest-shape assertion, not a DOM behaviour
  in `lib/AppInfo/Application.php` and its registry record MUST
  include `id`, `category: data-infra`, `subCategory`
  (`rdbms` / `nosql` / `warehouse` / `stream` / `objectstore`),
  `label`, `icon`, `authModes[]`, `capabilities[]`, and
  `rateLimits`.

### Requirement: Each registered adapter SHALL declare its connector manifest entry per ADR-024 with a fixed minimum field set (REQ-DIC-002)

Integriq MUST publish a `connectors[]` block in
`src/manifest.json` per ADR-024. Each entry MUST carry the
following manifest shape so consuming-app authors can discover
the adapter without reading PHP:

| Field | Type | Required | Purpose |
|---|---|---|---|
| `id` | string (kebab-case) | Yes | Stable slot slug — sibling apps reference this by literal value |
| `category` | enum | Yes | Fixed `data-infra` for this spec |
| `subCategory` | enum | Yes | One of `rdbms`, `nosql`, `warehouse`, `stream`, `objectstore` |
| `adapterClass` | string (FQCN) | Yes | PHP class implementing `IntegrationProvider` |
| `label` | string (i18n key) | Yes | Display name; per ADR-024 §6 a translation key, not a literal |
| `icon` | string | Yes | MDI glyph or asset path |
| `authModes` | string[] | Yes | One or more of `apiKey`, `basicAuth`, `bearerToken`, `serviceAccountJwt`, `oauth2`, `tls-client-cert`, `aws-sigv4`, `gcp-adc`, `azure-msi`, `none` (last only for read-only public sources) |
| `capabilities` | string[] | Yes | One or more of `read`, `write`, `schema-discover`, `subscribe-cdc`, `subscribe-events`, `bulk-export`, `bulk-import`, `query` |
| `rateLimits` | object | Yes | `{requestsPerSecond, burst, dailyQuota}` shape; integer or `null` for `unlimited` |
| `pollingMode` | enum | Yes | One of `pull`, `push`, `hybrid` |
| `schemaDiscovery` | enum | Yes | One of `introspection`, `manifest`, `none` |
| `documentationUrl` | string (URL) | Yes | Link to the upstream vendor docs the adapter targets |

Per ADR-031, the manifest entry IS the contract — there MUST
NOT be a duplicate PHP constant repeating the same shape. The
manifest validator MUST reject entries missing any required
field. The app manifest schema of `@conduction/nextcloud-vue`
MUST allow the `connectors[]` block, so the manifest check
validates it instead of refusing it.

#### Scenario: Reviewer confirms manifest entry is the single source of truth

- **GIVEN** an adapter `SnowflakeAdapter`
- **WHEN** `lib/Service/Adapter/DataInfra/SnowflakeAdapter.php` is
  inspected
- **THEN** no `const CAPABILITIES = [...]` / `const AUTH_MODES = [...]`
  / `const RATE_LIMITS = [...]` class constant SHALL exist;
  every such value MUST come from the manifest entry at runtime.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

#### Scenario: `npm run check:manifest` rejects an entry missing required fields

- **GIVEN** a `connectors[]` entry omitting `authModes`
- **WHEN** `npm run check:manifest` runs
- **THEN** it MUST exit non-zero, naming the offending entry's
  `id` and the missing field.
- @e2e exclude a static or manifest-shape assertion, not a DOM behaviour

### Requirement: Adapter credentials SHALL live in integriq `Source` records — never on consuming-app records (REQ-DIC-003)

Adapter credentials MUST live in integriq `Source` records.
Per ADR-019 §"External integrations route through Integriq",
all adapter credentials (API keys, OAuth tokens, service-account
JWTs, TLS client certs, AWS/GCP/Azure cloud identities) MUST be
stored in integriq's existing `Source` registry. Consuming
apps reference the source by slug only and MUST NOT mirror the
credential anywhere — not in `IAppConfig`, not in an OR object,
not in an environment variable owned by the sibling app.

The adapter MUST resolve credentials by calling
`SourceService::getCredentials(string $sourceSlug)` at runtime;
credentials MUST NOT be passed in via constructor injection,
PHP `__construct` parameters, or DI configuration. This keeps
credentials in one place (integriq) and lets operators
rotate them without redeploying any sibling app.

#### Scenario: Reviewer confirms no consuming-app credential mirror

- **GIVEN** any sibling app's `lib/` tree
- **WHEN** scanned for field/property names matching
  `*ApiKey*` / `*Secret*` / `*Token*` / `*ServiceAccountJson*`
  in contexts that reference a data-infra integration
- **THEN** no such fields SHALL exist; the sibling MUST hold only
  the integriq source slug.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

### Requirement: Each adapter SHALL declare its polling-vs-push posture and its schema-discovery contract (REQ-DIC-004)

Adapter `pollingMode` MUST be one of:

- `pull` — the adapter is invoked by a sibling app or by an OR
  `ScheduledWorkflow` and returns data on demand. The adapter
  MUST NOT open long-lived background sockets.
- `push` — the adapter exposes a webhook endpoint via
  integriq's existing webhook layer; the upstream system
  POSTs change events; the adapter normalises them into
  CloudEvents per ADR-022.
- `hybrid` — both modes supported; the manifest entry MUST
  document which capabilities ride each mode.

Adapter `schemaDiscovery` MUST be one of:

- `introspection` — the adapter MUST expose
  `discoverSchemas(): array` returning a list of `{name, fields[]}`
  records the consuming app can materialise as OR `Schema`
  objects via the existing `Mapping` abstraction (per ADR-022).
- `manifest` — schemas are pinned in the adapter's manifest
  entry (e.g. fixed Kafka topic schemas).
- `none` — no schema concept (e.g. an SFTP file-list adapter).

#### Scenario: A `pull` adapter does not open a background socket

- **GIVEN** a `pull`-mode adapter
- **WHEN** the integriq container starts
- **THEN** no persistent connection to the upstream system
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session
  SHALL be opened until a sibling app explicitly invokes
  the adapter; the adapter's idle resource footprint MUST be
  zero.

#### Scenario: A `subscribe-cdc` adapter exposes a webhook surface

- **GIVEN** a Kafka adapter declaring
  `pollingMode: hybrid`, `capabilities: [read, subscribe-cdc]`
- **WHEN** a sibling app subscribes via the registry
- **THEN** integriq MUST register a webhook receiver
  endpoint, normalise inbound payloads to CloudEvents per
  ADR-022, and dispatch to the sibling via the standard
  CloudEvent dispatcher — no per-app Kafka consumer.
- @e2e exclude driving this needs the external SaaS tenant the adapter talks to. The e2e instance has no such credentials and no such account, so the call cannot be made from a browser session

### Requirement: Scheduled pulls SHALL run as OpenRegister `ScheduledWorkflow` records, not as integriq `TimedJob` classes (REQ-DIC-005)

Scheduled pulls MUST run as OpenRegister `ScheduledWorkflow` records.
Per ADR-031 §"Background jobs" path 2, every periodic pull
configured by an operator MUST be a `ScheduledWorkflow` record
referencing the adapter slug. Integriq MUST NOT author a
`BackgroundJob` / `TimedJob` PHP class for any scheduled
data-infra pull. The workflow MUST call the adapter by slug
through the standard `IntegrationProvider::invoke()` contract
and persist results either into an OR object (when the consuming
app has declared a target schema) or into the existing
integriq `Synchronization` row (when the operator is using
the legacy sync UI).

#### Scenario: Reviewer confirms no `TimedJob` for scheduled adapter pulls

- **GIVEN** the integriq codebase
- **WHEN** scanned for classes extending `OCP\BackgroundJob\TimedJob`
  in `lib/BackgroundJob/` whose name matches
  `*Adapter*` / `*Connector*` / `*Pull*` / `*Sync*Schedul*`
- **THEN** no such classes SHALL exist; periodic adapter pulls
  MUST be driven by `ScheduledWorkflow` records.
- @e2e exclude a review checklist, not a behaviour. It asks a REVIEWER to confirm something about SIBLING APPS' source, which is neither a DOM behaviour nor even a fact about this repository

### Requirement: Adapter operational health SHALL surface through the existing prometheus-metrics endpoint (REQ-DIC-006)

Adapter operational health MUST surface through the existing
prometheus-metrics endpoint. Per the existing `prometheus-metrics` spec
(REQ-PROM-001 .. REQ-PROM-004), the metrics endpoint already exposes counters
on sources by type. This spec extends that contract: every
data-infra adapter invocation MUST increment
`integriq_adapter_invocations_total{category="data-infra",
sub_category=<sub>, adapter_id=<id>, outcome=<success|failure|throttled>}`
and observe latency as
`integriq_adapter_latency_seconds{category="data-infra",
adapter_id=<id>}`. No new endpoint, no separate metrics surface
— the existing `/api/metrics` is extended additively.

#### Scenario: A successful Snowflake query increments the right counter

- **GIVEN** a configured Snowflake adapter
- **WHEN** a sibling app invokes `read` and the call succeeds
- **THEN** `/api/metrics` MUST report
- @e2e exclude the adapter this names does not exist. Verified 2026-09-07: each connector family ships exactly ONE reference adapter (Saas: Microsoft365Adapter, DocumentCms: SharePointOnlineAdapter, EndpointWorkspace: AzureVirtualDesktopAdapter, DataInfra: S3Adapter), and no file under lib/ carries the adapter named here. The scenario is forward-looking rather than unmet
  `integriq_adapter_invocations_total{category="data-infra",
  sub_category="warehouse",adapter_id="snowflake",outcome="success"}`
  incremented by exactly 1.

### Requirement: Individual per-adapter implementations are explicitly out of scope for this spec — each adapter MUST ship in its own `add-openconnector-{slug}-adapter` change (REQ-DIC-007)

Individual per-adapter implementations MUST be out of scope for this
category spec. This spec defines the **category-level registration contract**.
Individual adapter implementations (e.g. Snowflake, BigQuery,
S3, Kafka) MUST land as separate openspec changes named
`add-openconnector-{slug}-adapter`, each consuming this spec
by REQ reference. Per-adapter changes MUST cite REQ-DIC-001
through REQ-DIC-006 in their proposal and MUST NOT re-derive the
category-level contract.

This mirrors the existing integriq convention
(`add-pdok-adapter`, `stuf-adapter`, `dso-omgevingsloket`,
`ibabs-notubiz-connector`) — each per-system change owns its
adapter slice; the category spec owns the shared contract.

#### Scenario: A new per-adapter change references this spec

- **GIVEN** a new change folder
  `openspec/changes/add-openconnector-snowflake-adapter/`
- **WHEN** its proposal.md is inspected
- **THEN** the `Depends on` line MUST include
  `data-infra-connectors (integriq)`; the proposal MUST
  cite REQ-DIC-001 (registration) and REQ-DIC-002 (manifest
  entry) by REQ id; the proposal MUST NOT redefine the
  category-level shape.

### Requirement: Data-infrastructure adapters MUST share a common registration base (REQ-DIC-002)

Every adapter under `lib/Service/Adapter/DataInfra/` MUST extend the shared
`AbstractCategoryAdapterProvider` base (`lib/Service/Adapter/AbstractCategoryAdapterProvider.php`)
rather than implementing the `IntegrationProvider` contract from scratch, so
capability-vocabulary declaration, health-check surfacing, and credential
resolution are consistent across every category adapter (endpoint/workspace,
document/CMS, SaaS, and data-infra).

#### Scenario: Reference S3 adapter proves the registration pattern

- **GIVEN** `lib/Service/Adapter/DataInfra/S3Adapter.php` extends
  `AbstractCategoryAdapterProvider` and is registered as an `IntegrationProvider`
  in `lib/AppInfo/Application.php`
- **WHEN** a sibling app resolves the `data-infra-s3` integration slot slug via
  OR's integration registry
- **THEN** it receives a working read/write/list adapter without importing any
  integriq PHP class directly, and without hardcoding S3 credentials —
  credentials resolve through the shared OR credential broker
- @e2e exclude covered by `tests/Unit/Service/Adapter/S3AdapterSlotTest.php::testTheSlotSlugResolvesToABrokeredAdapter` (phpunit), with the read and list paths in `tests/Unit/Service/Adapter/S3AdapterTest.php`; boot hands `S3Adapter` (an `AbstractCategoryAdapterProvider`) to the integration registry, the slug `data-infra-s3` resolves to an OpenRegister `IntegrationProvider`, and a write through that contract goes to the credential broker under the credential id from app config, with no key in the call; backend behaviour with no browser surface

#### Scenario: Adapter credential resolution never hardcodes secrets
@e2e exclude covered by tests/Unit/Service/Adapter/AbstractCategoryAdapterProviderTest.php::testBrokeredRequestDelegatesToBrokerWithResolvedCredential (phpunit), which asserts the adapter hands the broker only the configured credential id and the call, and testAuthRequirementsDescribeCredentialBroker; backend behaviour with no browser surface. Not asserted: that no adapter reads a secret from a config file, which holds only because the base class offers no such read

- **GIVEN** any adapter extending `AbstractCategoryAdapterProvider`
- **WHEN** the adapter needs a credential (API key, access key, OAuth token)
  to reach its external system
- **THEN** it MUST resolve that credential through the OR credential-broker
  contract, and MUST NOT read the credential from a hardcoded value, a
  plaintext config file, or an app-config key outside the broker's vault
- @e2e exclude covered by `tests/Unit/Service/Adapter/AdapterCredentialResolutionTest.php` (phpunit over every class that extends `AbstractCategoryAdapterProvider`, found by scanning `lib/Service/Adapter`: each takes OpenRegister's credential broker through its constructor, and none declares a constant or property named like a secret with a value); `AbstractCategoryAdapterProviderTest` covers the app-config key holding only the credential's id and the brokered request; a static check cannot prove that no future code path reads a secret from app config

### Requirement: A watched folder hands a file to a named intake through a typed event (REQ-SFTP-005)

For `target: intake` integriq SHALL dispatch
`OCA\Integriq\Event\WatchedFileArrivedEvent` (extends `OCP\EventDispatcher\Event`) with exactly
this public surface:

```
public function __construct(string $synchronizationId, string $sourceId, string $intakeApp,
    int $fileId, string $path, string $ownerUid)
public function getSynchronizationId(): string
public function getSourceId(): string
public function getIntakeApp(): string
public function getFileId(): int
public function getPath(): string
public function getOwnerUid(): string
public function accept(string $appId, string $reference): bool
public function getResult(): array
```

`getSourceId()` answers the id of the `nextcloud-folder` source the synchronization reads.
`getPath()` answers the file's path relative to the owner's user folder, as the job read it. Each
getter SHALL answer exactly the value the job passed to the constructor.

`getResult()` SHALL answer `accepted` (bool), `intakeApp` (string) and `reference` (string or null),
and SHALL start as `['accepted' => false, 'intakeApp' => <intakeApp>, 'reference' => null]`.
`accept()` SHALL record the acceptance and answer `true` only when `$appId` equals the event's
`intakeApp`, `$reference` is not empty after trimming, and the event was not accepted before. In
every other case it SHALL answer `false` and leave the result unchanged. Nextcloud's event
dispatcher carries no caller identity, so the app id is how a listener states which app accepts:
a listener of another app, or one that skipped its own `getIntakeApp()` check, cannot claim the
file by mistake. It is not a security boundary against code in the same process.

Only an acceptance SHALL mark or move the file. A hand-over nobody accepts SHALL leave the file in
place and unmarked, and SHALL be counted as `unclaimed` on the run.

#### Scenario: filinq's scan intake takes the batch
- GIVEN a synchronization with `target: intake` and `intakeApp: filinq`, and a listener that calls `accept('filinq', 'batch-77')`
- WHEN a scanned PDF lands in the folder
- THEN `accept()` answers `true`, `getResult()` answers `accepted: true` and `reference: batch-77`, and the file is marked as ingested
- @e2e exclude a backend command; covered by PHPUnit `WatchedFileIngestJobTest::testAnAcceptedHandOverMarksTheFile` with the real event class dispatched through a real `IEventDispatcher`

#### Scenario: nobody takes the file
- GIVEN `intakeApp: filinq` and filinq not installed
- WHEN a file lands in the folder
- THEN the file stays where it was, unmarked, and the run reports it `unclaimed`
- @e2e exclude covered by `tests/Unit/Service/WatchedFolder/WatchedFileIngestJobTest.php::testAnUnclaimedHandOverLeavesTheFile` (phpunit); result 'unclaimed'; nothing saved, made, moved or tagged

#### Scenario: another app cannot accept the file
- GIVEN an event with `intakeApp: filinq`
- WHEN a listener calls `accept('dossiq', 'case-12')`
- THEN `accept()` answers `false`, `getResult()` still answers `accepted: false` and `reference: null`, and the job counts the file `unclaimed` and leaves it in place
- @e2e exclude covered by `tests/Unit/Service/WatchedFolder/WatchedFileIngestJobTest.php::testAnAcceptanceByAnotherAppLeavesTheFile` (phpunit); backend behaviour with no browser surface

#### Scenario: the getters answer what the job passed
- GIVEN the job dispatching for synchronization `s-1` on source `src-9`, `intakeApp: filinq`, file id 4711, path `Scans/post/batch.pdf` and owner `scanner`
- WHEN a listener reads the event
- THEN `getSynchronizationId()` is `s-1`, `getSourceId()` is `src-9`, `getIntakeApp()` is `filinq`, `getFileId()` is 4711, `getPath()` is `Scans/post/batch.pdf` and `getOwnerUid()` is `scanner`
- @e2e exclude covered by `tests/Unit/Event/WatchedFileArrivedEventTest.php::testTheGettersAnswerTheConstructorArguments` (phpunit); backend behaviour with no browser surface

### Requirement: A partner's SFTP or FTPS server is a source (REQ-SFTP-001)

Integriq MUST ship SFTP and FTPS adapters in the data infrastructure category with list, fetch, deliver, move and delete. An SFTP source MUST pin the server's host key fingerprint and MUST refuse a connection when the key differs. Paths MUST stay inside the source's root path. Credentials MUST come from the credential broker.

#### Scenario: an administrator pins a partner's server
@e2e tests/e2e/sftp-source.spec.ts
- GIVEN an administrator creating an SFTP source for `sftp.example.nl`
- WHEN they test it for the first time
- THEN the server's SHA-256 fingerprint is shown, and after they confirm it the source is saved with the pin
- e2e: `tests/e2e/sftp-source.spec.ts`

#### Scenario: a changed host key stops the connection
- GIVEN a source pinned to one fingerprint
- WHEN the server presents a different key
- THEN the connection is refused and the message gives both fingerprints
- @e2e exclude covered by `tests/Unit/Service/Adapter/DataInfra/RemoteFiles/RemoteFileSessionFactoryTest.php::testAChangedKeyIsRefusedBeforeTheLogin` (phpunit); a server key that differs from the pin is refused before login, and the message names both the pinned and the presented fingerprint

### Requirement: New files are picked up and archived after a safe local write (REQ-SFTP-002)

Integriq MUST let a synchronization pick up new files matching a pattern from a folder, store each in a Nextcloud folder or pass its content to a mapping, and only then move it to an archive folder or delete it on the server. A file fetched once MUST NOT be fetched again.

#### Scenario: the morning batch arrives
- GIVEN three new files `besluiten-*.csv` in `/outgoing`
- WHEN the pickup runs
- THEN the three files are in the Nextcloud folder `Partner/besluiten`, they have moved to `/outgoing/processed` on the server, and the next run fetches nothing
- @e2e exclude scheduled pickup; covered by PHPUnit and a run against an SFTP container

#### Scenario: a file none of whose records was written is retried
- GIVEN a pickup with `target: mapping` and a new file every record of which fails in the run
- WHEN the pickup runs
- THEN that file is reported as failed, it stays where it was on the server and is not remembered, so the next run reads it again; a file of which at least one record was written is archived as before
- @e2e exclude scheduled pickup; covered by PHPUnit

### Requirement: A relational database is a source with declared statements (REQ-DBSF-001)

Integriq MUST ship a database adapter in the data infrastructure category that connects to PostgreSQL, MySQL, MariaDB and Microsoft SQL Server through Doctrine DBAL, with the password taken from the credential broker. It MUST run only statements declared on the source, MUST bind parameters by name, MUST apply a timeout and a row cap, and MUST list tables, views and columns for schema discovery. A driver whose PHP extension is missing MUST be reported as unavailable.

#### Scenario: an administrator connects a back-office database
@e2e tests/e2e/database-source.spec.ts
- GIVEN an administrator creating a source of type database for a PostgreSQL server with a read-only account
- WHEN they declare the read statement `zaken-sinds` and press test
- THEN the first page of rows and the duration are shown
- e2e: `tests/e2e/database-source.spec.ts`

#### Scenario: free SQL from a caller is refused
- GIVEN a database source with two declared statements
- WHEN a flow asks the adapter to run a statement name that is not declared
- THEN the call is refused before a connection opens
- @e2e exclude covered by `tests/Unit/Service/Adapter/DatabaseAdapterTest.php::testAnUndeclaredStatementIsRefusedBeforeAConnectionOpens` (phpunit); an undeclared statement is refused and no connection is opened

### Requirement: A synchronization reads from a database page by page (REQ-DBSF-002)

Integriq MUST let a synchronization with source type `database` name a read statement and MUST read it page by page on the statement's key until a page is shorter than the cap, handing each row to the existing mapping.

#### Scenario: a table of 1,200 rows arrives in three pages
- GIVEN a synchronization on `zaken-sinds` with a page size of 500
- WHEN it runs
- THEN it reads three pages, and 1,200 objects are mapped into the target schema
- @e2e exclude covered by `tests/Unit/Service/SynchronizationDatabaseBranchTest.php::testATableOf1200RowsArrivesInThreePages` (phpunit); backend behaviour with no browser surface

### Requirement: A folder in Nextcloud Files is a watched source (REQ-SFTP-003)

Integriq SHALL offer a source type `nextcloud-folder`, named by an owner and a
path, and a pickup synchronization on it. A file that lands in the folder and
matches the pattern SHALL be ingested exactly once, keyed by its Nextcloud
file id in the synchronization contract. Integriq SHALL notice a file through
a listener on `NodeCreatedEvent` and `NodeWrittenEvent`, which only queues a
`WatchedFileIngestJob`, and through a sweep run as an OpenRegister
`ScheduledWorkflow`.

#### Scenario: a file dropped in the folder becomes a draft publication
@e2e tests/e2e/watched-folder.spec.ts
- GIVEN a synchronization watching `Woo/inkomend` of user `woo-intake`, with `target: mapping` onto opencatalogi's `publication` schema and `after: move`
- WHEN the officer saves `besluit-2026-114.pdf` into `Woo/inkomend`
- THEN one publication object exists with the title mapped from the file name, no publication date and the PDF attached, and the file has moved to `Woo/inkomend/processed`
- e2e: `tests/e2e/watched-folder.spec.ts`

#### Scenario: the same file is never ingested twice
- GIVEN a file already ingested and still in the folder because `after: tag` was chosen
- WHEN the sweep runs, and when the file is written again
- THEN no second object is created
- @e2e exclude a background idempotency claim; covered by PHPUnit `WatchedFileIngestJobTest::testAFileInTheContractIsNotIngestedAgain`

#### Scenario: a file the upload event missed is found by the sweep
- GIVEN a file in the watched folder that no event announced
- WHEN the sweep runs
- THEN the file is queued and ingested once
- @e2e exclude a scheduled sweep; covered by PHPUnit `WatchedFolderSweepTest::testAnUnannouncedFileIsQueued`

#### Scenario: the upload request does no ingest work
- GIVEN a watched folder
- WHEN a file is created in it
- THEN the listener adds one `WatchedFileIngestJob`, reads no file and makes no `ObjectService` call: the request that created the file writes no object
- @e2e exclude a listener side effect; covered by PHPUnit `WatchedFolderListenerTest::testTheListenerOnlyQueues` with the real `NodeCreatedEvent`

#### Scenario: a file still being written waits for the next sweep
- GIVEN a matching file in the watched folder modified less than `stableSeconds` ago
- WHEN the sweep runs
- THEN the file is left where it is, not ingested, and is picked up by a later sweep once it is stable
- @e2e exclude a scheduled sweep; covered by PHPUnit on the sweep

### Requirement: A watched-folder run never publishes and only marks a file after a safe write (REQ-SFTP-004)

For `target: mapping` integriq SHALL remove the keys `published` and
`publicatiedatum` from the mapping output before the save and log each
removal on the run. Integriq SHALL move a file to `processedPath`, or tag it
`integriq-ingested`, only after the object and its attachment were saved. A
failed save SHALL move the file to `failedPath`, or tag it
`integriq-ingest-failed`, and record the reason on the synchronization log.

#### Scenario: a mapping that sets a publication date still makes a draft
- GIVEN a mapping that writes `published` from the file's modification time
- WHEN a file is ingested
- THEN the saved object has no `published` value, and the run log names the removed key
- @e2e exclude covered by `tests/Unit/Service/WatchedFolder/WatchedFileIngestJobTest.php::testThePublicationDateIsStripped` (phpunit); saved without published/publicatiedatum, one info line naming each removed key

#### Scenario: a failed save leaves the file unmarked
- GIVEN `ObjectService::saveObject()` throwing for a file
- WHEN the job runs with `after: move`
- THEN the file is in `failedPath`, not `processedPath`, and the log names the error
- @e2e exclude covered by `tests/Unit/Service/WatchedFolder/WatchedFileIngestJobTest.php::testAFailedSaveMovesTheFileToFailed` (phpunit); backend behaviour with no browser surface

#### Scenario: opencatalogi is not installed
- GIVEN a synchronization whose target schema does not resolve
- WHEN the sweep runs
- THEN the run stops with "target schema not found" before any file is read, and every file stays where it was
- @e2e exclude covered by `tests/Unit/Service/WatchedFolder/WatchedFolderSweepTest.php::testATargetSchemaThatDoesNotExistStopsBeforeAnyFile` and `tests/Unit/Service/Job/WatchedFolderSweepActionTest.php` (phpunit); a synchronization targeting `opencatalogi/publication` whose schema does not resolve is stopped before its folder is listed and queues no file, the next synchronization still runs, and the job log names it after "Stopped, target schema not found". `WatchedFolderTargetCheckTest` proves the lookup itself; backend behaviour with no browser surface
