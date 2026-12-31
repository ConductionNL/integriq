# Integriq Features

Integriq is an API gateway and integration hub for Nextcloud. It brings enterprise service bus (ESB) capabilities natively into Nextcloud — define external API connections, expose your own endpoints, transform data with flexible mappings, and keep systems synchronized through scheduled or event-driven flows.

## Feature Index

| Feature | Description | Status |
|---------|-------------|--------|
| [Sources](sources.md) | External API connections with multi-protocol authentication | Implemented |
| [Endpoints](endpoints.md) | Expose reverse-proxy API paths with rule-based logic | Implemented |
| [MCP tool servers](mcp-gateway.md) | Publish an outside MCP tool server behind the gateway, with per-tool limits and a call log by tool | Implemented |
| [Mappings](mappings.md) | Twig-powered data transformation between schemas | Implemented |
| [Synchronizations](synchronizations.md) | Scheduled and event-driven source-to-target sync | Implemented |
| [Reliability](reliability.md) | Retry policy, per-Source circuit breaker, sync dead letters | Implemented |
| [Rules](rules.md) | Authentication, file handling, locking, and audit trail rules | Implemented |
| [Consumer tokens](consumer-tokens.md) | OpenID Connect and JWKS key sources, client credentials tokens from integriq, protected-resource metadata and scopes | Implemented |
| [Approvals](approvals.md) | Pause an endpoint call or a synchronization until a person approves it | Implemented |
| [Data feeds](data-feeds.md) | Read-only feeds an app declares for reporting tools, bound per consumer | Implemented |
| [GitHub App connection](github-app-connection.md) | One GitHub App installation shared by every GitHub feature: token minting, a connection test and warnings for missing permissions | Partial |
| [Google (Gmail) OAuth app](google-oauth-app.md) | Set up your own Google OAuth client for Nextcloud Mail's Gmail integration: Internal consent screen, redirect URI, secret in the credential broker, rotation and switching clients | Docs |
| [Issue tracker sync](issue-tracker-sync.md) | GitHub issues and dossiq cases kept in step both ways, with per-field conflicts on the audit trail | Partial |
| [Developer portal](developer-portal.md) | Developers browse public API products, create applications and request access; subscribers are told about product changes | Implemented |
| [Jobs](jobs.md) | Cron-based scheduled task execution | Implemented |
| [Data gathering](data-gathering.md) | Scheduled feeds filled into a register: the connector contract, the ten shipped connectors, and gathering versus leaf providers | Implemented |
| [Flow nodes](flow-nodes.md) | Contributed step types for OpenRegister's flow engine | Implemented |
| [Service desk connectors](service-desk-connectors.md) | TOPdesk, ServiceNow and GLPI sources with two-way presets that say who owns each field | Implemented |
| [Job board connectors](job-board-connectors.md) | LinkedIn and Indeed for humaniq's multiposting: per-item board references, dormant templates and the Indeed vacancy feed | Partial |
| [Events & Webhooks](events.md) | CloudEvents emission, subscription, and consumer processing | Implemented |
| [Peppol e-invoicing](peppol.md) | Send and receive UBL documents over Peppol for sibling apps, through a configured Access Point | Implemented |
| [Nextcloud event triggers](nextcloud-event-triggers.md) | Files, Calendar, Tables and Forms events start a webhook, synchronization, job or flow, with retries and per-family self-service | Implemented |
| [Data residency](data-residency.md) | Where each source sits, every outbound destination with its location, and an EU-only mode | Implemented |
| [Logging & Monitoring](logging.md) | Call logs, sync logs, and Prometheus metrics | Implemented |
| [Payments for other apps](payments.md) | Another app asks for a payment, online or on a terminal, and hears its status and the payout that settled it | Implemented |
| [Outlook add-in](outlook-add-in.md) | Send the mail open in Outlook to intake from a task pane | Implemented |
| [Word and Excel add-in](office-add-in.md) | Send the document open in Word or Excel to intake from a task pane | Implemented |
| [Outbound call log: the investigation window](outbound-call-log.md) | Store a source's call bodies for a bounded time, with a reason, and see why a call has none | Implemented |
| [Configuration Management](configuration-management.md) | Import/export, configuration groups, slug-based references | Implemented |
| [Configuration packages](configuration-packages.md) | Jira, Tempo and GitHub syncs as imported sources, mappings and flows | Implemented |
| [StUF Adapter](stuf-adapter.md) | REST/ZGW to StUF-BG/ZKN SOAP translation | Partial |
| [Prometheus Metrics](prometheus-metrics.md) | Prometheus exposition format metrics + health endpoint | Implemented |
| [OpenTelemetry and error sink](opentelemetry.md) | Traces to an OpenTelemetry collector, errors to a Sentry compatible or OTLP logs service, and the span command for other apps | Implemented |
| [DSO / Omgevingsloket Adapter](dso-omgevingsloket.md) | DSO-LV STAM koppelvlak integration | Implemented |
| [iBabs & NotuBiz Connector](ibabs-notubiz-connector.md) | RIS integration for bestuurlijke besluitvorming | Implemented |
| [AI agent tools](ai-agent-tools.md) | A Hermiq agent runs, tests and replays on a person's approval, and never reconfigures | Implemented |
| [Integration leaves](integration-leaves.md) | Files, Deck, Talk and Calendar linked to sources and synchronizations | Implemented |
| [Timetables into planninq](rostering-to-planninq.md) | Zermelo, Untis, Xedule and TimeEdit lessons delivered into planninq's school timetable | Dormant |
| [Objecten API](objecten-api.md) | The VNG Objecten and Objecttypen APIs over your registers, one token per caller | Implemented |
| [ZGW consumer sets](zgw-sets.md) | Read a ZGW store (Zaken, Documenten, Catalogi, Besluiten, Objecten) into a schema you choose, in the store's own shape, and write changes back | Partial |
| [Case system for meeting apps](case-system.md) | A `case-system` source answers a meeting app's five case operations through the ZGW Zaken and Documenten APIs, or from test data | Implemented |
| [Digipoort SBR filing](digipoort-sbr-filing.md) | File XBRL instances with the Belastingdienst and the KvK through Digipoort, and report every status back | Implemented |
| [ECB exchange rates](exchange-rates.md) | The daily euro reference rates of the European Central Bank, stored as objects and answered to a sibling app for a currency pair on a date | Implemented |
| [Connection calls and route distance](connection-calls.md) | Other apps call a connection they declared, and ask the road distance between two postcodes, without holding a credential | Implemented |
| [Web shop orders](webshop-orders.md) | WooCommerce and Shopify orders arrive in shillinq as web shop orders, refunds included | Partial |
| [HR data exchange](hr-data-exchange.md) | Studytube learns who works where and finished courses return to humaniq as training records | Partial |
| [Documents to the case system](case-system-document-delivery.md) | Two seeded synchronizations send a filinq document, or its anonymised copy, to the case system as a new document, and write the outcome back | Partial |
| [Registering form submissions](submission-registration.md) | A sibling app registers a form submission at an outside system (JSON endpoint, Objects API) with one typed command, once per submission | Partial |
| [SFTP and FTPS file servers](sftp-ftps-file-pickup.md) | A partner's SFTP or FTPS server as a source with a pinned host key, and a synchronization that picks its new files up into Nextcloud Files, archiving them only after a safe write | Partial |
| [Telephony (CTI) sources](telephony-cti.md) | A phone system posts its call events; integriq verifies them, finds the caller in KISS and hands the call to the app that shows it | Implemented |
| [Watched folders](watched-folder.md) | A file dropped in a Nextcloud folder becomes a draft object through a mapping, or is handed to an app that takes it in | Partial |

## Architecture Overview

```
External Systems                  Integriq                        Targets
─────────────────    ───────────────────────────────────    ──────────────────
REST APIs         →  Sources → CallService → Mappings   →  OpenRegister
SOAP Services     →  Endpoints (reverse proxy)           →  External REST APIs
Webhooks          →  Consumers → EventService            →  Other Sources
Cron              →  Jobs → SynchronizationService       →  Register/Schema
```

## Core Concepts

### Sources
A **Source** is a configured connection to an external system. It stores the base URL, authentication method, headers, certificates, and request defaults. Sources are reused across endpoints, synchronizations, and jobs.

### Endpoints
An **Endpoint** is a path exposed by Integriq that acts as a reverse proxy, OpenRegister gateway, or rule-execution surface. Endpoints have HTTP methods, target configuration, and an ordered list of Rules.

### Mappings
A **Mapping** defines a field-level transformation between source and target schemas. It uses direct assignments, Twig template expressions, dot-notation paths, and JSON Logic conditions to reshape data structures.

### Synchronizations
A **Synchronization** defines a full data flow: which Source to read from, which Mapping to apply, and which target (OpenRegister schema or another Source) to write to. The sync engine handles pagination, hash-based change detection, and per-object contract tracking.

### Rules
A **Rule** adds logic to an endpoint. Rules enforce authentication, trigger synchronizations, handle file uploads/downloads, control resource locking, expose audit trails, and can be conditionally applied via JSON Logic.

### Jobs
A **Job** schedules a synchronization or other task on a cron expression. Execution history is stored in job logs.

### Events and Consumers
Integriq emits and consumes **CloudEvents**. **Consumers** are configured handlers that process incoming webhook payloads. **EventSubscriptions** subscribe to specific event types and route them to handlers.

## Standards Compliance

| Standard | Role |
|----------|------|
| REST-API Design Rules (Logius) | API design for exposed endpoints |
| OpenAPI 3.0 | Configuration import/export format |
| NL GOV CloudEvents | Event emission and consumption |
| Digikoppeling | PKIoverheid mTLS for government connections |
| StUF-BG 3.10 / StUF-ZKN 3.10 | Legacy SOAP adapter (partial) |
| GEMMA Gemeentelijke servicebuscomponent | Primary architectural role |
| GEMMA Notificatierouteringcomponent | CloudEvents routing role |

## Data Model

| Entity | Purpose |
|--------|---------|
| Source | External API connection configuration |
| Endpoint | Exposed reverse-proxy route |
| Mapping | Field-level transformation definition |
| Synchronization | Source-to-target sync flow definition |
| SynchronizationContract | Per-object sync state (origin ID, target ID, hash) |
| Rule | Endpoint logic (auth, file, lock, audit) |
| Job | Scheduled task with cron expression |
| Consumer | Incoming webhook/event handler |
| Event | CloudEvent definition |
| EventSubscription | Event listener with handler config |
| CallLog | HTTP request/response audit log |
| SynchronizationLog | Per-sync run result log |
