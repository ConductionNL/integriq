# Design: integrations-as-flow-configuration

Status: plan for Ruben's approval. No builder starts before he approves it.

Baseline read on 21 Dec 2026: integriq `main` at 6a0387fc4 and OpenRegister `main` at 60fdcebf163.
- `SS` = `lib/Service/SynchronizationService.php`
- `REG` = `lib/Settings/integriq_register.json`
- `OR:` = a path in openregister

## D1. Execution model: flows, with the synchronisation object as configuration

Every sync kind is one or more OpenRegister flows (`OR:lib/Db/Flow.php`). Each has a trigger (timer, webhook or manual), a nodes/edges graph, and every run is a `FlowRun` with `FlowRunStep` rows. The legacy runner (`SynchronizationService::synchronize`) and every background job are no longer the execution path.

The **Synchronization object stays, as configuration rather than as a runner.** integriq's decomposed nodes are all keyed on a synchronization (`lib/Flow/SourcePaginateNode.php:16-40`): `source-paginate`, `apply-mapping`, `contract`, `contract-commit` and `contract-sweep`. The synchronization holds:
- the source and endpoint;
- the paging style, the cursor and the mapping;
- the target register and schema;
- the contract policy.

The flow holds the order, the branching and the triggers. That keeps a config export complete and gives every source object a contract: origin id → target uuid, last sync, hash and `lastError` (G-I7).

`integriq:synchronization-to-flow` already emits the right skeleton (`lib/Service/SynchronizationFlowGenerator.php:595-684`):

```
trigger → source-paginate → explode → apply-mapping → contract → object-write → contract-commit → contract-sweep
```

The packages start from it and add steps.

**Shared upsert sub-flows.** For every kind, the polled flow and the webhook flow call the same sub-flow (`openregister.sub-flow`). A webhook re-reads the one object and hands it to that sub-flow, so there is no separate code path (lane brief, "Webhooks feed the same synchronisations").

### Flow catalogue: `configurations/atlassian-jira-tempo/`

| Flow | Trigger | Steps (node ids) |
|---|---|---|
| `jira-issues-poll` | timer 15 min, plus a guard step. The guard skips the poll when the webhook is registered and the last poll is less than 24 h old (`flow-state`). | source-probe `/myself` (bodyHas accountId) → source-paginate sync `jira-issues` (JQL with `{{ cursor }}` and `{{ retryOriginIds }}`) → explode → sub-flow `jira-issue-upsert` → flow-state set polledAt |
| `jira-issue-upsert` (sub-flow) | called | filter not restricted → apply-mapping `jira-issue-to-result` → route done? → object-write result (keep, semantic unchanged) → apply-mapping `jira-issue-to-case` (decision tables for case type, status and properties) → object-write case (`keep: identifier, publicatieStatus, publishTarget, tags publicatie:*`) → contract-commit → sub-flow `jira-issue-children` |
| `jira-issue-children` (sub-flow) | called | source-call comments (when total > embedded) → explode → apply-mapping `jira-comment-to-note` (`textChunks`) → explode → object-note (dedupe by `externalId`); source-call watchers → explode → object-follow |
| `jira-issue-relations` | after the poll (edge) or within the webhook flow | object-read cases by uuid set → set-fields parentCase, blockingCases, associatedCases (only existing uuids) → object-write patch |
| `jira-webhook` | trigger-webhook. Profile: hmac-sha256, header `X-Hub-Signature`, prefix `sha256=`, delivery id `X-Atlassian-Webhook-Identifier`. | route on `webhookEvent` → (issue/comment/link) source-call `search/jql id = N` with changelog → sub-flow `jira-issue-upsert`; (issue_deleted) → object-write patch `trackerStatus=removed-in-jira` |
| `tempo-worklogs-poll` | timer 15 min, same guard | source-paginate sync `tempo-worklogs` (offset, `updatedFrom={{ cursor }}`) → explode → sub-flow `tempo-worklog-upsert` → sub-flow `tempo-leave` |
| `tempo-worklog-upsert` (sub-flow) | called | filter not leave → set-fields `parts = splitQuantity(...)` → explode → apply-mapping `tempo-worklog-to-time-entry` → object-write humaniq timeEntry (or the humaniq command, Q1) → contract-commit |
| `tempo-leave` (sub-flow) | called | filter leave → source-call `/worklogs/user/{acct}` per author-year → aggregate (group by acct+type, ranges with a 3-day gap) → apply-mapping `tempo-leave-to-leave-request` → object-write |
| `tempo-webhook` | trigger-webhook, methods GET+POST. Profile: hmac-sha256 over `body + header(Tempo-Timestamp)`, header `Tempo-Signature`, secret selector "any JSON value", GET challenge echoes `randomString`. Delivery id `eventId`. | route on eventType → (created/updated) source-call `/worklogs/{id}` → sub-flow `tempo-worklog-upsert`; (deleted) → end "reconcile" |
| `jira-reconcile` | timer weekly | repeat over a paged object-read of the cases (100 a pass) → per page one Jira bulk fetch of the page's keys → object-write patch `trackerStatus=removed-in-jira` on a case whose issue id is not in the answer (one page in memory; replaced the full-set anti-join, which needed 5.7 GB on ~20,000 cases) |
| `tempo-reconcile` | timer weekly | source-paginate `tempo-worklogs-all` → anti-join against object-read entries `origin=migration` → object-write patch `sourceStatus` (removed-in-tempo / active) |
| `crm-poll` | timer 15 min | object-read pipelines Sales/Service (filter on stages) → source-paginate sync `crm-issues` → explode → content-scrub (summary, description, comments) → route by project+type → apply-mapping `crm-issue-to-lead` / `crm-issue-to-ticket` → object-write (keep `agreement`) ; object-write SLA policy (create-only via `skipWhen`) |
| `strippenkaart-sync` | after `tempo-reconcile` | source-call `/accounts` + JQL budget issues + worklogs → aggregate per card (sum, min, max, collect) → apply-mapping pool/drawdown → object-write |
| `webhooks-ensure` | timer daily, plus manual | source-webhook-ensure `jira-cloud`; source-webhook-ensure `tempo-cloud` |

### Flow catalogue: `configurations/github-issues/`

| Flow | Trigger | Steps |
|---|---|---|
| `github-issues-poll` | timer 15 min | source-paginate sync `github-issues` per repository (Link-header paging, `since={{ cursor }}`, filter out `pull_request`) → explode → sub-flow `github-issue-inbound` |
| `github-issue-inbound` (sub-flow) | called | apply-mapping `github-issue-to-case` → contract-merge (three-way over title, body and labels, later timestamp wins, conflict audited) → object-write case → contract-commit (field hashes) |
| `github-webhook` | trigger-webhook. Profile: hmac-sha256, header `X-Hub-Signature-256`, prefix `sha256=`, secret selector JSON member `webhookSecret`; delivery id `X-GitHub-Delivery`; `runAs` the consumer user. | route on header `X-GitHub-Event` → issues/label → sub-flow `github-issue-inbound`; issue_comment → filter `sender != app bot` → object-note |
| `github-case-outbound` | trigger-object `object.updated` on dossiq case, changedFields title/description/status/properties.labels, `ignoreWritesFrom: [github-issue-inbound]` | filter has externalReference in scope → contract-merge (outbound side: skip when the hash equals the last sync) → apply-mapping `case-to-github-issue-patch` (statusMap) → source-call PATCH → contract-commit |
| `github-note-outbound` | trigger-object `object.noteAdded`, visibility public | source-call POST comment → contract-commit |
| `github-case-publish` | manual (admin) and trigger-object on `publicatieStatus=klaar` | apply-mapping `case-to-github-issue` (folded public notes) → content-scrub mode `block` → route blocked → object-write `publicatieStatus=review-nodig` and proposal; else → contract-match (reuse the linked issue) → source-call POST issue → object-write externalReference, `publicatieStatus=gepubliceerd` and tags |
| `github-app-register` | manual, the setup wizard | see D5 |

## D2. Replacement table

Legend:
- **CFG** = configuration in the package (source, synchronization, mapping, flow, decision table)
- **OVL** = Conduction overlay configuration
- **G-I** = a generic integriq capability (gap list D3)
- **G-OR** = a generic OpenRegister capability (D3)
- **EX** = an existing generic capability

### Jira/Tempo (`lib/Service/JiraTempoSync/**`, jobs, controllers)

| Class | Replaced by |
|---|---|
| JiraTempoSyncJob, JiraTempoSyncRun | flows `jira-issues-poll`, `tempo-worklogs-poll`, `crm-poll`, `webhooks-ensure` (EX trigger-schedule); the poll guard uses EX `flow-state` |
| JiraReconcileJob, JiraReconcile, TempoReconcile | flows `jira-reconcile`, `tempo-reconcile`: G-OR anti-join + EX object-write patch |
| RemovedInJiraMark, JiraCaseRemoval | the set-fields step in the reconcile and webhook flows (CFG) |
| SyncSettings, KeptState | migrated to the synchronization, flow and source objects by a repair step (D7); webhook state on the source (G-I webhook registration) |
| SyncCursor | EX synchronization `syncMode: incremental` + `cursorField` + `{{ cursor }}`, plus G-I cursor overlap and `{{ retryOriginIds }}`; the JQL is a CFG template |
| JiraIssuePager, PagedRead | EX source-paginate + G-I body-token paging (`nextPageToken`/`isLast`) |
| TempoWorklogPager | EX offset paging + `metadata.next` stop (G-I stop path); `fetchUserYear` = source-call (EX) |
| CallServiceSourceReader, SourceReader, SourceWriter | EX source-call / source-paginate through CallService |
| JiraIds, WorklogIds | G-I `uuidFor(name, namespace)` in mappings (URL namespace, `jira:{kind}:{id}`) |
| JiraIssueCaseMapper | CFG mapping `jira-issue-to-case`; value tables as EX decision tables (OVL values) |
| JiraCaseStatus, JiraStatusCategories, JiraCaseTypes, JiraCaseSplit | CFG decision tables (status by name, then category; profile by issue type), OVL uuids; status history = CFG Twig over the changelog (sort, dedupe consecutive) using G-I `sortBy`/`dedupeConsecutive` functions; categories = source-call `/status` cached in flow-state |
| JiraCaseTags | CFG mapping (Twig; option fields with defaults are OVL) |
| JiraCaseRelations, CaseIndex, OpenRegisterCaseIndex | flow `jira-issue-relations`: EX object-read + set-fields, with G-OR JSONLogic `in` over the read uuid list |
| JiraCaseResult | CFG mapping `jira-issue-to-result` + router on category done |
| JiraRestriction | EX filter node (JSONLogic over `fields.issuerestriction`) |
| JiraIssueCases | the sub-flow `jira-issue-upsert` itself (order: result, then case; parents first via EX sort in the page) |
| CaseFollowUps, CaseFollowUpPass, CaseNotes, NoteSink, OpenRegisterNoteSink | sub-flow `jira-issue-children`: EX source-call + explode + G-OR object-note node (dedupe by external id or message) |
| CommentParts | G-I Twig `textChunks(text, size, labelFormat)` + EX explode |
| CaseWatchers, FollowSink, OpenRegisterFollowSink | EX source-call + explode + G-OR object-follow node |
| AdfMarkdown, AdfText, AdfScalar | G-I format converter `convertFormat(value, 'adf', 'markdown'\|'text')` (Twig function) |
| ObjectUpserter, OpenRegisterObjectUpserter, TargetWrite | EX object-write upsert by uuid + G-OR `keep`, semantic unchanged and outcome counts, plus G-OR `lifecycle: import` (status set without a transition, audited) in place of the lifecycle retry |
| PayloadDiff | G-OR object-write `compare: semantic` (null/''/[] equal, datetimes as instants, numbers 1e-6, scalar lists unordered) |
| KeptFields | G-OR object-write `keep: {fields, propertiesByName, tagPrefixes}` (also covers the frozen `identifier`, fix 4) |
| HumaniqTimeEntryUpserter, TimeEntryIndex | EX object-write to humaniq/timeEntry, or the humaniq command through G-OR command node (Q1) |
| TempoWorklogMapper | CFG mapping `tempo-worklog-to-time-entry` + G-I `splitQuantity(total, cap, decimals)` + explode |
| TempoLeaveMapper, LeaveSync | sub-flow `tempo-leave`: G-OR aggregate (group, sum, `ranges` with a gap) + CFG mapping |
| WorklogEntries | CFG: JQL `id in (...)` lookup = source-call with EX batch node (100 per call) + the uuidFor template |
| CrmRead, CrmSync, CrmObjects, CrmPipelines, PipelineIndex | flow `crm-poll`: EX object-read + filter, route, source-paginate |
| CrmPayloads, CrmLeadPayload, CrmTicketPayload, CrmValues, CrmText | CFG mappings + decision tables (status → stage, category); OVL custom field ids; unknown status = a mapping error → contract lastError (G-I7) |
| CrmAssignees | G-OR mapping function `resolveUser(email \| displayName)` over OR principal resolvers |
| Scrub/PrivateScrub, SecretDetector, PiiDetector, KeyMaterialDetector | G-I content-scrub node over EX `OutboundContentGuard` detectors; rules of the Jira copies missing from the guard are ported into the guard's detectors (parity: 41 findings) |
| StrippenkaartSync, StrippenkaartCards, StrippenkaartMapper | flow `strippenkaart-sync`: G-OR aggregate + CFG mappings |
| JiraWebhookReceiver, JiraWebhookEvent, JiraWebhookController | flow `jira-webhook` on G-OR trigger-webhook with a verification profile |
| JiraWebhookDeliveries | G-OR trigger-webhook configurable delivery id (header or body path), using the existing dedupe (`FlowWebhookController:242-369`) |
| JiraWebhookRegistration, JiraWebhookSecret, BrokerJiraWebhookSecret | G-I source webhook registration lifecycle (source config `webhook.registration`) + node `source-webhook-ensure` |
| TempoWebhookReceiver, TempoWebhookEvent, TempoWebhookController | flow `tempo-webhook` (G-OR GET challenge + profile) |
| TempoWebhookRegistration, TempoSecretWriter, BrokerTempoSecretWriter | G-I webhook registration with `secretFrom` (per-event secret from the response, written to the credential via EX broker `rewriteInjectable`) |
| SessionlessCredentials | removed. Flows run with `credentialIdentity`/`runAs` (`OR:Db/Flow.php`), and broker calls use that identity through EX `resolveInjectable(actingUserId)` / `requestForBackgroundUser` |

### GitHub issue sync (`lib/Service/IssueTrackerSync/**`)

| Class | Replaced by |
|---|---|
| IssueSyncConfig, IssueSyncSettings | the synchronization objects (one per repository, or one with the repositories as a list variable) + decision tables `labelCaseTypes`, `statusMap`, user map as EX `lookup` table; repair step migrates `issue_tracker_sync` |
| IssueTrackerAdapter, GitHubIssueAdapter, GitHubAdapterFactory | source `github-api` (CFG) + EX source-call/source-paginate |
| GitHubApiPager | G-I Link-header paging (same-origin check kept) |
| RequestBudget | EX source `pace` + G-I pause on a rate-limit header (`pace.remainingHeader`, `pace.resetHeader`, `pace.minRemaining`) |
| GitHubIssueMapper, IssueCaseMapper | CFG mapping `github-issue-to-case` (`externalReference` template, properties) |
| InboundIssueSync, OpenRegisterIssueCaseStore | sub-flow `github-issue-inbound` |
| FieldReconciler, IssueSyncState, IssueSyncJournal | G-I contract `fieldHashes` + node `contract-merge` (three-way, later timestamp wins, conflict audited on EX audit trail) |
| ProcessedDeliveries | G-OR trigger-webhook delivery dedupe |
| PollCursors, IssuePoller, RepositoryPoll, IssueTrackerPollJob | flow `github-issues-poll` + EX incremental cursor (per synchronization) |
| IssueCaseWriteBackListener, IssueNoteWriteBackListener, IssueWriteBackJob, IssueWriteBackRunner, IssueWriteBackEntries, CaseChangeDetector | flows `github-case-outbound`, `github-note-outbound` on EX trigger-object (+ G-OR `object.noteAdded`) |
| InboundWriteGuard | G-OR trigger-object `ignoreWritesFrom` (own-write suppression by flow attribution) |
| OutboundIssueSync, IssueNoteComment | CFG mapping + EX source-call PATCH/POST |
| CasePublishRunner, CasePublisher, PublishCaseMapper, PublishedLinks | flow `github-case-publish` (G-I content-scrub block mode, EX contract-match for idempotence) |
| IssueTracker*Controller (settings, publish, webhook) | removed: the generic source, synchronization and flow screens + the flow manual-run endpoint + the flow webhook URL |

### Webhooks and GitHub App

| Class | Replaced by |
|---|---|
| IssueTrackerWebhookController, WebhookGate, WebhookConnection (GitHub profile), WebhookProfiles::githubIssues | flow `github-webhook` on G-OR trigger-webhook |
| WebhookConnectionsSettingsController | stays for the intake connections (out of scope); its GitHub branch goes |
| SignedWebhookReceipt | stays (intake connections); out of scope |
| GitHubAppManifest, GitHubAppConversion, GitHubAppCredentialStore, GitHubAppSyncWiring, GitHubAppPermissions, manifest controllers and template | G-I provider app registration (D5) + CFG template `github-app` |
| GitHubAppTokenProvider, GitHubAppCredentialReader | G-I source authentication `signedJwtExchange` |
| GitHubAppConnectionCheck | EX source probe extended with G-I `probeSteps` (list of probes, each with bodyHas) |
| GitHubAppManualApp | the generic source credential form (EX) with a CFG field list; the personal-token refusal becomes a credential `rejectPatterns` field (G-I) |

## D3. Gap list

Each gap: generic name, interface, home, tests. The home is OpenRegister when it is a flow, node, object or broker concern (ADR-022), and integriq when it is a source, mapping or contract concern.

### integriq (G-I)

| # | Capability | Interface | Tests |
|---|---|---|---|
| G-I1 | Body-token paging | `sourceConfig.paginationMode: bodyToken`, `pageTokenPath` (response), `pageTokenParam` (request), `lastPagePath` (bool), `maxPages`; plus `nextPath` for `metadata.next` | SS paging unit tests with synthetic pages (token, isLast, missing token, page cap gives incomplete) |
| G-I2 | Link-header paging | `paginationMode: linkHeader`, same-origin enforced | unit: rel=next parse, cross-origin refused |
| G-I3 | Cursor overlap and format | `sourceConfig.cursorOverlap` (ISO duration), cursor is a Twig value so `{{ cursor\|date('Y/m/d H:i', tz) }}` works; `backfillFrom` | unit: overlap subtracts, the first run uses backfillFrom, the cursor advances only when complete |
| G-I4 | Retry ids | contract `lastError` set → `{{ retryOriginIds }}` in query templates (capped, default 200) | unit: a failed write appears in the next query; success clears |
| G-I5 | `uuidFor(name, namespace = default)` | Twig function, optional namespace uuid or `url`/`dns` | unit against RFC 4122 vectors and the Python importer's ids |
| G-I6 | Format converters | Twig `convertFormat(value, from, to)`; first pair `adf→markdown`, `adf→text` (moved from AdfMarkdown/AdfText, the code stays, renamed to `Format/AdfToMarkdown`) | the existing AdfMarkdownTest fixtures move along |
| G-I7 | Contract `lastError` + `lastErrorAt` + `note` | REG schema fields, written by contract-commit on failure too; `note` records "identifier kept" | unit + UI column |
| G-I8 | Text and number helpers | Twig `textChunks(text, size, labelFormat)`, `splitQuantity(total, cap, decimals)`, `sortBy(list, path)`, `dedupeConsecutive(list, path)` | unit per function (CommentParts and the worklog split fixtures) |
| G-I9 | Content-scrub node | `integriq.content-scrub` {fields[], mode: redact\|block, detectors[]} → item gets the redacted fields + `_scrub.findings{type: n}`; over OutboundContentGuard | unit: the PrivateScrub fixtures give the same findings (port the missing rules into the guard detectors) |
| G-I10 | Webhook registration lifecycle | `source.configuration.webhook.registration` {create {method, path, body}, read, refresh {when, method, path}, delete, idPath, secretFrom {path, credentialField}, fingerprint [fields], perEvent [events]} + node `integriq.source-webhook-ensure` + state `source.configuration.webhook.state` | unit with a fake call engine: create, keep on the same fingerprint, recreate on change, refresh inactive, delete on disable, secret written through the broker |
| G-I11 | Contract field merge | contract `fieldHashes{field: sha256}` + node `integriq.contract-merge` {fields[], sourceTimePath, targetTimePath, direction} | unit: one side changed, both changed (later wins, audit), echo skipped |
| G-I12 | Signed-JWT token exchange auth | `authentication.type: signedJwtExchange` {keyField, claims (Twig), alg RS256, tokenEndpoint, tokenPath, expiresPath, marginSeconds}; the key is read through the broker for the flow's identity | unit with a generated key pair; cache honoured |
| G-I13 | Provider app registration | D5 | unit per step + one Newman against a fake provider |
| G-I14 | Probe steps and `source:test` fix | `configuration.probeSteps[]`, and `integriq:source:test` uses `probeEndpoint`/`probeExpect` when `--endpoint` is absent (lane fix 1) | unit for SourceTest |
| G-I15 | Rate-limit header pause | `pace.remainingHeader`, `pace.resetHeader`, `pace.minRemaining` | unit on SourcePacer |
| G-I16 | Config export carries flows | `ConfigurationDirectoryCodec` adds `flows/` (OR flow entities by uuid, through `FlowExecutionInterface` siblings) | round-trip export → import test |
| G-I17 | `jira-cloud` template credential link + username field in the Edit source form | template + Vue field (lane fix 2) | fragment test + Vitest |

### OpenRegister flow engine (G-OR): companion change `flow-engine-sync-readiness`

| # | Capability | Interface | Tests |
|---|---|---|---|
| G-OR1 | Dry run that reads | nodes declare `IFlowReadOnly` (object-read, and integriq's source-call GET, source-paginate and source-probe). The dry run executes them, and writers implement `simulate(items): outcomes`. No object, note, follow or contract is written. The run is stored with `mode: dry-run` and counts | unit on PreviewStepDispatcher; integration: a flow with read → write gives would-create/update/unchanged |
| G-OR2 | object-write `keep` | `keep: {fields[], propertiesByName: {path, names[]}, tagPrefixes[]}`, applied on update only | unit, KeptFields fixtures |
| G-OR3 | Semantic unchanged + outcomes | `compare: semantic` (the PayloadDiff rules); step output `outcomes{created, updated, unchanged, kept, failed}` and per-item `_write{outcome, uuid, error}` | unit, PayloadDiff fixtures |
| G-OR4 | Import lifecycle | object-write `lifecycle: import` sets the status without transition validation, audited as an import (replaces the retry hack in OpenRegisterObjectUpserter) | unit |
| G-OR5 | object-note node | {objectUuid, message, author, externalId, dedupe: externalId\|message} | unit |
| G-OR6 | object-follow node | {objectUuid, userId, notify} | unit |
| G-OR7 | aggregate node | {groupBy[], reducers{name: sum\|min\|max\|count\|collect\|ranges{dateField, gapDays}}} | unit (leave coalescing, strippenkaart totals) |
| G-OR8 | anti-join node | two inputs keyed by path; emits left items without a right match (and optionally matches) | unit |
| G-OR9 | Trigger `object.noteAdded` | event in trigger-object | unit |
| G-OR10 | Own-write suppression | trigger-object `ignoreWritesFrom: [flowUuid]` using the run attribution already on the audit trail | unit: a flow write does not trigger the listed flow |
| G-OR11 | Webhook verification profile | trigger-webhook `verification: {credentialRef, algorithm, header, prefix, encoding hex\|base64, signedContent: [body, header:X], timestampHeader, toleranceSeconds, secretSelector: plain\|jsonMember:x\|anyJsonValue}`; the secret is read only inside OR (D6) | unit per profile (GitHub, Jira and Tempo vectors as data, not code) |
| G-OR12 | Webhook GET challenge + delivery id | trigger-webhook `methods`, `challenge {queryParam, pattern}`, `deliveryId {header \| bodyPath}` | unit |
| G-OR13 | Extensible JSONLogic operators | `RegisterFlowExpressionOperatorsEvent` (today a closed list, `FlowExpressionOperators.php:45-103`) | unit |
| G-OR14 | `resolveUser` mapping function | Twig function over principal resolvers (email, then displayName) | unit |
| G-OR15 | Tombstone uuid reuse | a soft-deleted object does not block re-creating its deterministic uuid (openregister#2459: restore or partial index) | integration |
| G-OR16 | Command node (only if Q1 says so) | dispatch an ADR-041 cross-app command event by registered command id (apps register commands; no class names in config) | unit |

## D4. Webhooks as one generic feature

**Receive: OpenRegister.** A provider calls `POST /api/flows/hooks/{token}` (`OR:Controller/FlowWebhookController.php`). The trigger node carries the verification profile (G-OR11), the delivery-id rule and dedupe (G-OR12, existing cache at :242-369), an optional GET challenge, and `runAs`. Signature schemes are data. The three provider profiles ship as presets in the packages, not as code. The same format later replaces `WebhookSignatureService`'s named schemes (out of scope here).

**Register: integriq, on the source.** `source.configuration.webhook` holds:
- `flow`: the flow uuid whose hook URL is registered;
- `registration`: G-I10, which also stores the provider-issued secret in the credential the profile names;
- `state`: id and fingerprint.

The node `source-webhook-ensure` runs from the daily `webhooks-ensure` flow and from a "Register webhook" button on the source. Jira (one webhook, JQL filter, fingerprint), Tempo (one subscription per event, secrets per event, refresh when inactive) and a GitHub repo hook all become instances of this recipe. A GitHub App needs no registration, because its hook comes from the manifest.

## D5. GitHub App setup: generic, with GitHub as configuration (no ADR exception)

The flow splits into steps that are each generic:
1. Build a manifest from a template.
2. Send it by auto-POST form to the provider, with a nonce.
3. On the callback, exchange the code at a conversion endpoint.
4. Mint a broker credential from mapped response fields.
5. Redirect to an install URL.
6. On the install callback, write a field (`installationId`) into the credential.
7. Mint tokens by signed-JWT exchange.
8. Prove the connection with probe steps.

Only the values are GitHub's: URLs, manifest JSON, permissions and events, field names.

The design: a source type `appRegistration` with `configuration.registration` holding:
- `manifestTemplate`, `createUrl`/`orgCreateUrl`, `conversion {method, path, expect}`;
- `credential {provider, fieldMap}`, `install {urlTemplate, callbackParam, credentialField}`.

Two generic controller routes (start, callback) drive it for any source, and the GitHub values ship as the `github-app` template. Steps 7 and 8 are needed anyway (Google service accounts, Salesforce JWT bearer use the same exchange).

Why not an exception: about 70% of the 20 classes already sit on generic custody (mint, `rewriteInjectable`, consumer wiring). The rest is HTTP steps with GitHub's values. An exception would leave the token minting provider-specific even though other sources need it. What stays provider-specific is the content of one template file.

Cost: this is the largest single generic piece (WP5). It has no parity pressure, so it can land after the Jira cut-over.

## D6. OpenRegister broker (#16509): what stays, what moves

**Findings** (`OR:lib/Service/Credential/`, merge `fad5222f11c`):
- `verifyWebhookSignature` hard-codes three schemes: `SystemOperationCredentials::SCHEMES` :37-41, `WebhookDelivery` :34-45 and `WebhookSignatures::signedPart` :67-79. It also has a Tempo-only multi-secret rule and a GitHub-App-only `webhookSecret` member (:111-121). This is provider code in OpenRegister and moves out.
- `resolveForSystemOperation` returns plaintext of inject-only credentials, as `resolveInjectable` already did. It fills the acting identity from the credential's own owner and organisation, so Guard 1 always passes. The only real check left is the self-asserted `appId` (`SystemCredentialAccess.php:159-185`). Background use was already possible before the PR: `resolveInjectable(actingUserId|actingOrganisationId)` (openregister#450) and `requestForBackgroundUser`. The PR weakens the identity guard for no new capability, so it goes.
- The one genuinely new capability is **verifying an inbound HMAC without the secret leaving OpenRegister**. It belongs in OpenRegister. With the receiver now in OpenRegister (the flow webhook trigger), it needs **no cross-app API at all**.

**Minimal OpenRegister API after the refactor:**
- Internal `CredentialBrokerService::verifyHmac(HmacCheck $check): bool`. HmacCheck holds credentialId, acting identity (the flow's `credentialIdentity`), algorithm, message, given signature, encoding and secretSelector. It returns a boolean and is audited. Its only caller is the trigger-webhook node.
- Remove from the public surface: `SystemOperationCredentials::verifyWebhookSignature`, `resolveForSystemOperation`, `WebhookDelivery` scheme constants, `WebhookSignatures`.
- The generic HMAC core and the audit line are kept, reused by `verifyHmac`.

**Migration and merge order:**
1. OR PR A (next beta, 2.2.0-beta.6) adds G-OR1..G-OR15 and `verifyHmac`. It keeps the #16509 facade, marked `@deprecated`, so integriq `main`, which calls it through `SessionlessCredentials` and fails closed without it, keeps working on the laptop.
2. integriq WP1-WP5 land on `main`, built against OR beta.6.
3. Parity gate (WP6) on the laptop.
4. Cut-over: enable the flows, disable the old jobs (repair step), re-register the webhooks to the flow hook URLs (`source-webhook-ensure`), then delete the provider code and `SessionlessCredentials` (WP7). integriq release.
5. OR PR B (beta.7) deletes the deprecated facade, `WebhookDelivery` and `WebhookSignatures`. Before merging, check with `grep -r SystemOperationCredentials` across the fleet apps that nothing else calls it.

Beta.5 never reaches cloud. Cloud starts on OR beta.6 or later with integriq after step 4.

## D7. Settings migration (repair step `MigrateProviderSyncSettingsToConfiguration`)

The repair step reads `jira_tempo_sync` and `issue_tracker_sync`. It writes:
- projects, site and time zone → the synchronization query templates and the source location;
- the user map → a `lookup` table object;
- target register/schema → the synchronizations;
- `webhookSecret`/`tempoWebhookSecret` → the trigger-webhook `credentialRef`;
- the cursors → the synchronization cursor.

It then disables the old jobs and deletes the old keys after a successful flow run. It runs once and is idempotent.

Org values in code move to the overlay package (Q2): JiraCaseTypes' case type and status uuids, custom field ids (cf10028, cf10036 and others), Tempo attribute `_Acount_`, the project keys AQ, BEHEER, BKISS and BUDGET, and pipeline titles.

## D8. Flow engine findings (to fix in the engine, not to work around)

1. **The dry run cannot dry-run a sync.** Only `IFlowSideEffectFree` nodes execute (`OR:PreviewStepDispatcher.php:112`), so a source read never happens and every count is empty. Fix: G-OR1.
2. **`source-paginate` hides its pages.** It delegates to `getAllObjectsFromApi()`, which fetches every page internally and returns one flat list (`lib/Flow/SourcePaginateNode.php:40-60`). The run trace shows one step without the per-page calls, and memory grows with the result set. Fix: a page-at-a-time mode on the iterate node (`OR:Nodes/IterateNode.php`) driven by integriq's page fetch, so every page is a traced iteration.
3. **object-write has no "keep" and reports no outcome per item.** `immutable`/`readOnly` refuse the whole write rather than preserve the stored value (`OR:Object/ValidateObject.php:214,244`), and only the bulk path categorises saved/updated/unchanged (`ObjectWriteBulk.php:289`). Fix: G-OR2, G-OR3.
4. **JSONLogic operators are a closed static list** (`FlowExpressionOperators.php:45-103`) registered globally through `JsonLogic::add_operation`. Twig mapping functions are extensible (`RegisterMappingFunctionsEvent`) but expressions are not. Fix: G-OR13.
5. **The flow webhook secret lives in node config in plain text**, and the signature header is fixed (`FlowWebhookController.php:76,95,593`). Fix: G-OR11 with a broker credentialRef.
6. **No way to tell "written by this flow" on an object trigger.** Two-way syncs need a static guard today (`InboundWriteGuard`). Fix: G-OR10.
7. **A soft-deleted object keeps its uuid**, so a deterministic re-create fails (openregister#2459, `DeleteObject.php:590`). Fix: G-OR15.
8. **No note or follow nodes and no note trigger**, although notes and follows are OpenRegister object features. Fix: G-OR5, G-OR6, G-OR9.
9. **No grouping or set difference.** Reconcile and aggregation need code-node JavaScript today. Fix: G-OR7, G-OR8.
10. **The run has no summary counts** that an admin can compare with a legacy synchronization log. Fix: the G-OR3 outcomes rolled up into `FlowRun.log.summary`.
11. **Flows are not carried by integriq's config export** (`ConfigurationDirectoryCodec.php:62`). Fix: G-I16.
12. **No HTTP node in OpenRegister itself** (HTTP comes from integriq's `source-call`). That is fine under ADR-022 (integriq owns sources); recorded so nobody adds one to OpenRegister.

Builders add to this list as they find more. Each entry becomes an openregister issue.

## D9. Parity gate (WP6; nothing is deleted before it passes)

1. **Fixtures.** Use synthetic, recorded Jira and Tempo responses (Newman collection plus a mock server), shaped like the 21 Dec laptop dry run but synthetic. Then run once against the real `jira-cloud`/`tempo-cloud` sources on the laptop, dry run only, read-only.
2. **Old job, dry run.** Same backfill cursor (2026-08-24) and same settings. Capture the counts per kind.
3. **New flows, dry run** (G-OR1). Capture the FlowRun summary counts per kind.
4. **Identical counts per kind.** Read, created, updated, unchanged and failed counts must be identical for:
   - issues, results, notes;
   - worklogs and leave;
   - CRM leads, tickets and SLA;
   - scrub findings;
   - strippenkaart.

   The laptop reference: issues 445 (89/356), results 255, notes 927; worklogs 3,210 (2,294/466/407); leave 7/4; CRM 79, leads 31/33, tickets 1/4/1, SLA 1 kept, scrub 41.
5. **Object-level diff.** For a sample of 50 ids per kind, the would-write payloads of old and new are equal under the semantic compare.
6. **Real run twice** on a scratch stack. The second run is all unchanged.
7. **Identifier case** (lane fix 4). Two cases, both tested:
   - A case created by the Python load (identifier `2026-4899`, same uuid) is `updated` with the identifier kept, and the contract note says so.
   - On an empty instance, the identifier is the Jira key.
8. **GitHub.** Newman with a fake GitHub covers inbound, outbound, conflict, echo suppression and publish blocked/approved. It must match the existing IssueTrackerSync PHPUnit expectations.

## D10. Open questions for Ruben (batched; builders carry on with what does not depend on them)

- **Q1.** humaniq time entries: are they written as plain objects (object-write to humaniq/timeEntry; humaniq validates by schema hooks per ADR-031), or through humaniq's command event (ADR-041, REQ-JTS-018), which needs G-OR16? Default if unanswered: object-write, with humaniq asked to move its checks into schema hooks.
- **Q2.** Where does the Conduction overlay live (case type and status uuids, custom field ids, project keys, user map)? Default: `ConductionNL/jira-migration` under `integriq-config/`, imported with `config:import`.
- **Q3.** May OR beta.6 ship with the #16509 facade marked deprecated (removed in beta.7), or must beta.6 already drop it? The latter breaks webhooks on the laptop until the integriq cut-over.
