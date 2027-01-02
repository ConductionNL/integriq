# Tasks: integrations-as-flow-configuration

**Status:** plan for Ruben's approval. No builder starts before he approves.

**Rules for every package:**
- Each package runs in its own clone.
- Diff check while building; `check:strict` once before push.
- Small PRs on `main` (openregister: on `development`, released in the next beta).
- Kill processes by PID only.
- No token in any file.
- Synthetic fixtures only.
- Every new node or function carries its own PHPUnit.
- Add flow-engine gaps you hit to design D8.

**Dependencies:** WP1-WP5 are independent of each other and build against the interfaces fixed in design D3. WP6 can be written in parallel but is validated only after WP1-WP5 merge. WP7 needs all of them.

## WP1. OpenRegister: the flow engine can run a sync (openregister, companion change `flow-engine-sync-readiness`)

**Goal:** close G-OR1 to G-OR10 and G-OR13 to G-OR15.

**Files:**
- `OR:lib/Service/Flow/PreviewStepDispatcher.php`, plus a new `IFlowReadOnly`
- `Nodes/ObjectWrite*` (keep, compare, outcomes, lifecycle import)
- new nodes `ObjectNoteNode`, `ObjectFollowNode`, `AggregateNode`, `AntiJoinNode`
- `TriggerObject` (`object.noteAdded`, `ignoreWritesFrom`)
- `FlowExpressionOperators` + `RegisterFlowExpressionOperatorsEvent`
- `MappingService` `resolveUser`
- `Object/DeleteObject.php` (tombstone uuid)

**Depends on:** nothing.

- [x] 1.1 Dry run executes `IFlowReadOnly` nodes and simulates writers. Store `mode: dry-run` and the outcome counts. Verify: integration test, read → write flow gives would-create/update/unchanged. Built: OpenRegister `IFlowReadOnly`, `FlowRunOutcomeSummary`; tests `FlowDryRunServiceTest`, `DryRunStepTest`.
- [x] 1.2 object-write `keep`, `compare: semantic`, per-item `_write` outcome and step `outcomes`, `lifecycle: import`. Verify: PHPUnit with the KeptFields and PayloadDiff fixtures copied from integriq. Built: OpenRegister `ObjectWriteSync`; tests `ObjectWriteCompareTest`, `ObjectWriteNodeSyncTest`.
- [x] 1.3 Nodes object-note (dedupe by externalId or message) and object-follow. Verify: PHPUnit. Built: OpenRegister `ObjectNoteRecorder`, `ObjectFollowNode`; tests `ObjectNoteSyncConfigTest`, `ObjectFollowNodeTest`.
- [x] 1.4 Nodes aggregate (sum, min, max, count, collect, ranges with gapDays) and anti-join. Verify: PHPUnit with the leave and strippenkaart fixtures. Built: OpenRegister `AggregateRanges`, `AntiJoinNode`; tests `AggregateNodeTest`, `AggregateHelpersTest`, `AntiJoinNodeTest`.
- [x] 1.5 trigger-object `object.noteAdded` and `ignoreWritesFrom`. Verify: PHPUnit. Built: OpenRegister `FlowTriggerFilter`, `FlowFiringOrigin`; test `FlowTriggerFilterTest`.
- [x] 1.6 Extensible JSONLogic operators by event; `resolveUser` mapping function. Verify: PHPUnit. Built: OpenRegister `RegisterFlowExpressionOperatorsEvent`, `ConditionMatcher` resolveUser; tests `FlowExpressionOperatorsTest`, `MappingUserResolverTest`.
- [x] 1.7 Tombstone uuid reuse (openregister#2459). Verify: integration test. Built: OpenRegister `ObjectWriteNode` (openregister#2459); test `MagicTombstoneReuseTest`.
- [x] 1.8 `FlowRun.log.summary` rolls up the step outcomes. Verify: PHPUnit. Built: OpenRegister `FlowRunOutcomeSummary`; test `PreviewStepDispatcherSyncTest`.

## WP2. OpenRegister: generic webhook verification, broker refactor step 1 (openregister, companion change `credential-broker-webhook-verification`)

**Goal:** close G-OR11 and G-OR12, and design D6 step 1.

**Files:**
- `OR:lib/Controller/FlowWebhookController.php`
- `Nodes/WebhookAuthentication.php`
- trigger-webhook config form
- `Service/Credential/CredentialBrokerService.php` (`verifyHmac`, `HmacCheck`)
- `SystemOperationCredentials` and `WebhookSignatures` marked `@deprecated`

**Depends on:** nothing.

- [x] 2.1 Verification profile on trigger-webhook. It holds `credentialRef`, algorithm, header, prefix, encoding, signed content (body or header parts), timestamp header, tolerance and secret selector. Verify: PHPUnit with the GitHub, Jira and Tempo vectors expressed as profiles; the secret never appears in a log. Built: OpenRegister `WebhookProfileVerifier`; test `WebhookProfileVerifierTest`.
- [x] 2.2 `CredentialBrokerService::verifyHmac(HmacCheck)`, internal and audited, acting as the flow's `credentialIdentity`. Verify: PHPUnit (wrong credential, wrong app, wrong identity refused). Built: OpenRegister `CredentialBrokerService::verifyHmac`; test `CredentialBrokerVerifyHmacTest`.
- [x] 2.3 GET challenge answer and configurable delivery id (header or body path). Verify: PHPUnit. Built: OpenRegister `WebhookTriggerOptions`; tests `WebhookTriggerOptionsTest`, `FlowWebhookControllerTest`.
- [ ] 2.4 Deprecate the #16509 facade (kept until WP7). Write the openregister spec delta. Verify: the existing `SystemCredentialAccessTest` still passes.

## WP3. integriq: source and synchronization generics

**Goal:** close G-I1 to G-I4, G-I7, G-I14 to G-I17, and lane fixes 1 and 2.

**Files:**
- `SynchronizationService` paging and cursor seams (or the `Service/Synchronization/*` helpers they delegate to)
- `REG` contract schema (`lastError`, `lastErrorAt`, `note`, `fieldHashes`)
- `lib/Flow/ContractCommitNode.php`
- `Command/Integration/SourceTest.php`
- `Service/Call/SourcePacer.php`
- `Command/Integration/ConfigurationDirectoryCodec.php` (flows)
- `Settings/register.d/jira-tempo-sources.json`
- the Edit source form

**Depends on:** nothing.

- [x] 3.1 Paging modes `bodyToken` and `linkHeader`; page cap gives an incomplete read. Verify: PHPUnit with synthetic pages. Built: `SourceCallPager`, `PageNavigation`; tests `SourceCallNodePagingTest`, `PageNavigationTest`, `SourcePaginateNodeTest`.
- [x] 3.2 `cursorOverlap`, `backfillFrom`, cursor as a date in Twig, `{{ retryOriginIds }}`. Verify: PHPUnit. Built: `IncrementalCursor`, `ContractCommitNode`; tests `SynchronizationSourceGenericsTest`, `SynchronizationFetchSourcePageTest`.
- [x] 3.3 Contract `lastError`/`note`/`fieldHashes`; contract-commit writes them on failure too. Verify: PHPUnit and the contracts column in the UI. Built: `ContractRecordFields`, `ContractCommitNode`; tests `ContractCommitNodeTest`, `ContractRecordFieldsTest`.
- [x] 3.4 `source:test` uses `probeEndpoint`/`probeExpect`; `probeSteps`. Verify: PHPUnit. Built: `SourceTestService`, `ProbeExpectation`; tests `SourceTestServiceTest`, `SourceConfigurationTest`.
- [x] 3.5 Rate-limit header pause in SourcePacer. Verify: PHPUnit. Built: `FlowRateLimit`, `SourceCallRetry`; tests `SourceCallRetryTest`, `SynchronizationRunNodeTest`.
- [x] 3.6 Config export/import carries flows. Verify: a round-trip test. Built: OpenRegister `FlowPortability`; test `FlowPortabilityTest`.
- [ ] 3.7 `jira-cloud` template credential link; username in the Edit source form. Verify: fragment test + Vitest.

## WP4. integriq: mapping functions and sync nodes

**Goal:** close G-I5, G-I6, G-I8, G-I9 and G-I11.

**Files:**
- `lib/Twig/MappingRuntime.php` (`uuidFor` namespace)
- new `lib/Twig/Format/` (`convertFormat` registry, `AdfToMarkdown`, `AdfToText`, moved from `JiraTempoSync/Adf*`)
- `lib/Twig/MappingFunctionRegistrationListener.php` (textChunks, splitQuantity, sortBy, dedupeConsecutive)
- new `lib/Flow/ContentScrubNode.php` over `Service/OutboundContentGuard` (port the PrivateScrub-only rules into the guard's detectors)
- new `lib/Flow/ContractMergeNode.php`

**Depends on:** nothing. It uses the contract `fieldHashes` field from WP3, which is fixed in design G-I7, so stub it in tests.

- [x] 4.1 `uuidFor(name, namespace)`. Verify: RFC vectors + the JiraIds test vectors. Built: `MappingRuntime::uuidFor`; test `MappingRuntimeUuidForTest`.
- [x] 4.2 `convertFormat` + the ADF converters, moved with their tests. Built: `FormatConverterRegistry`; tests `AdfToMarkdownTest`, `AdfToTextTest`, `FormatConverterRegistryTest`.
- [x] 4.3 Text and number helpers. Verify: the CommentParts and worklog split fixtures. Built: `MappingTransformRuntime` (`textChunks`); test `MappingTransformRuntimeTest`.
- [x] 4.4 content-scrub node; the guard detectors reach PrivateScrub parity. Verify: every Scrub fixture gives the same findings. Built: `ContentScrubNode`, `ScrubProfile`; test `ContentScrubNodeTest`.
- [x] 4.5 contract-merge node. Verify: the FieldReconciler fixtures. Built: `ContractMergeNode`; test `ContractMergeNodeTest`.

## WP5. integriq: webhook registration, signed JWT exchange, provider app registration

**Goal:** close G-I10, G-I12 and G-I13 (design D4 and D5).

**Files:**
- new `lib/Service/SourceWebhook/` (registration runner, fingerprint, secretFrom through broker `rewriteInjectable`)
- new `lib/Flow/SourceWebhookEnsureNode.php`
- `lib/Service/Authentication*` (`signedJwtExchange`)
- new `lib/Service/AppRegistration/` + two routes + template, generalised from `Service/GitHubApp`
- `configurations/github-app/` template

**Depends on:** nothing. 5.3 can land after the cut-over.

- [x] 5.1 Webhook registration lifecycle + ensure node + "Register webhook" button on the source. Verify: PHPUnit with a fake call engine (create, keep, recreate, refresh, delete, per-event secrets). Built: `SourceWebhookEnsureNode`, `SourceWebhookController`; test `SourceWebhookEnsureNodeTest`.
- [x] 5.2 `signedJwtExchange` authentication. Verify: PHPUnit with a generated key pair. Built: `SignedJwtExchange`; test `SignedJwtExchangeTest`.
- [x] 5.3 Provider app registration (start, callback, install callback), GitHub as template. Verify: PHPUnit + Newman against a fake provider. Built: `Service/AppRegistration`; tests `AppRegistrationTest`, `GitHubAppManifestFlowTest`.

## WP6. Configuration packages, repair step, docs

**Goal:** design D1, D7 and lane fix 3.

**Files:**
- `configurations/atlassian-jira-tempo/**`
- `configurations/github-issues/**`
- the Conduction overlay (Q2; default `ConductionNL/jira-migration/integriq-config/`)
- `lib/Repair/MigrateProviderSyncSettingsToConfiguration.php`
- integriq docs page
- dossiq `docs/user-guide/admin/05-connect-jira.md` steps 4 to 7 (writing skill, screenshots)

**Depends on:** the interfaces of WP1-WP5 for authoring; their merges for validation.

- [x] 6.1 Jira/Tempo package: sources, synchronizations, mappings, decision tables, flows of D1 (the mappers are the specification). Verify: `config:import` on a clean stack; every flow validates. Built: `configurations/atlassian-jira-tempo/`; test `ConfigurationPackagesTest`.
- [x] 6.2 GitHub package (both directions, publish). Verify: the same. Built: `configurations/github-issues/`, `configurations/github-app/`; test `ConfigurationPackagesTest`.
- [ ] 6.3 Conduction overlay with the org values now in code (JiraCaseTypes uuids, custom field ids, project keys, `_Acount_`, pipeline titles, user map). Verify: import on top of 6.1.
- [x] 6.4 Repair step migrating `jira_tempo_sync*` and `issue_tracker_sync*`. Verify: PHPUnit (idempotent, old keys removed only after a successful flow run). Built: `MigrateSyncSettingsToConfiguration` reading each package's `app-config-migration.json` (atlassian-jira-tempo, github-issues); test `MigrateSyncSettingsToConfigurationTest`.
- [x] 6.5 Newman collections (synthetic fixtures + mock server): dry run, real run, idempotence, webhooks, GitHub conflict and echo. Built: `tests/postman/integriq-jira-tempo-flows.postman_collection.json`, `tests/postman/integriq-github-issues-flows.postman_collection.json`.
- [x] 6.6 Docs. Built: `docs/administrators/sources/jira-tempo.md`, `configurations/atlassian-jira-tempo/README.md`.
- [x] 6.7 Jira comments are synced notes: the note steps dedupe on the Jira comment id (`<id>#<n>` per part of a long comment) and adopt a note an earlier load wrote with the same text (`adopt: true`, text and author untouched; two equal notes are reported `ambiguous`); an author without an account is an external author, no text prefix (iafc item 21, OpenRegister synced notes). Verify: PHPUnit `PackageSyncFindingsTest`, `JiraTempoPackageParityTest::testCommentNotes`.
- [x] 6.8 Every package replace write keeps the fields its mapping does not write with `keep: {unmapped: true}`, and names only the fields it freezes: case `identifier` and its three relation fields, ticket `agreement`, time entry `sourceStatus` (iafc item 31, -269 lines of field lists). Verify: PHPUnit `PackageSyncFindingsTest::testAReplaceWriteKeepsTheFieldsTheAppOwns`.
- [x] 6.9 A Jira case's `statusHistory` is a list (`[]` without a changelog, cast `jsonToArray`) and `currentStatusEnteredAt` is whole seconds in UTC, as the store keeps them, so a re-read compares unchanged (iafc item 32). Verify: PHPUnit `PackageSyncFindingsTest::testACaseStatusHistoryHasTheStoredShape`, `JiraTempoPackageParityTest` case tests.
- [x] 6.10 A source-call step retries a transient provider error (429, 502, 503, 504) as the Source's `retryPolicy` and the step's own `retryPolicy` allow, pausing for the backoff or `Retry-After`, also on every page; the Jira and Tempo sources retry up to 4 times, and the optional watchers read continues on error (iafc item 33). Verify: PHPUnit `SourceCallRetryTest`, `SourceCallNodeTest::testATransientErrorIsRetriedUntilItSucceeds`.
- [x] 6.11 A watchers read that still fails after its retries is recorded as the issue contract's `lastError` (a filter on the read's error and a contract-commit in `jira-issue-children`), so the next run reads the issue again (iafc item 33, follow-up). Verify: PHPUnit `PackageSyncFindingsTest::testAFailedWatchersReadIsRecordedOnTheContract`, `ContractCommitNodeTest::testAFailedOptionalReadAfterTheCommitIsRecordedOnTheContract`.
- [x] 6.12 `jira-reconcile` runs in bounded memory: a repeat step reads the stored cases a page of 100 at a time (OpenRegister `object-read` `paged`, change `flow-object-read-pages`), asks Jira once per page with a bulk fetch of that page's keys, and marks a case whose issue id is not in the answer, so a moved issue (new key, same id) stays held. A run holds one page whatever the number of cases; the full-set `jira-issue-keys` read and the anti-join are gone from the flow (lane iafc-reconcile-chunked). Verify: PHPUnit `JiraReconcilePagedTest`, `ConfigurationPackagesTest` (nested repeat steps), OpenRegister `ObjectReadNodeTest::testFiftyThousandObjectsAreReadOnePageAtATime`.
- [x] 6.13 `tempo-reconcile` in bounded memory. The page-and-ask design of 6.12 did not fit as it was: a stored time entry kept only its uuid, derived from the Tempo worklog id by `uuidFor` (and split parts), so a page of entries could not name the worklogs to ask for. Chosen: store the worklog id on the entry (`sourceRef`, humaniq `TimeEntry` 0.6.0, REQ-TEC-013), written by `tempo-worklog-to-time-entry` on every part. Existing entries get it from the regular sync (humaniq lets a write that only fills an empty `sourceRef` through an approved timesheet). `tempo-reconcile` is now a repeat step over a paged read of migrated entries (100 per pass) -> per page one `POST /worklogs/tempo-to-jira` with that page's `sourceRef` ids -> `sourceStatus` set to `removed-in-tempo` for an id Tempo did not answer and back to `active` for one it did; only entries whose status changes are written, and an entry without `sourceRef` is left alone. Per-month scoping was rejected: memory would be one month, not one page. Verify: `TempoReconcilePagedTest` (50,000 synthetic entries in 500 passes of 100).
- [x] 6.14 Tempo leave (iafc items 34, 35): `tempo-leave` writes approved requests under `lifecycle: import` with `keep: {unmapped: true}`; the user comes from `resolveUser` (user map, then the Jira e-mail, then the display name, one `GET /rest/api/3/user` per group that continues on error) and is left out when none resolves, so a stored user stays and no id is invented; the reason names the Tempo account keys; the settings are re-read after both aggregates. Verify: PHPUnit `TempoLeavePackageTest::testALeaveRequestResolvesItsUser`, `JiraTempoPackageParityTest::testLeaveRequests`.
- [x] 6.15 A leave period keeps one identity across a year boundary: each author-year is read from December before to January after (`readFrom`/`readTo`), and only the periods that touch the run's year are written (`tempo-leave-period-window`), so a period from 2026-12-21 to 2027-01-01 has the uuid of its first day whichever year a run reads. The batched backfill of old drafts waits on iafc-import-keeps-states. Verify: PHPUnit `TempoLeavePackageTest::testARunWritesThePeriodsThatTouchItsYear`, `testAPeriodCrossingAYearKeepsOneIdentity`.
- [x] 6.16 A leave account can be limited to Jira issues (iafc item 37): `settings.tempo.leaveAccountIssues` (default `{}`) lists per account key the issue ids on which it counts as leave; the leave row and `tempo-worklog-facts` share the gate (`tempo-worklog-entry-ids` left with the paged reconcile, 6.13), so a worklog on such an account off those issues is a time entry. Verify: PHPUnit `TempoLeavePackageTest::testALeaveAccountCanBeLimitedToIssues`.
- [x] 6.17 A time entry writes `sourceStatus` `active`, so a new entry no longer takes humaniq's schema default; the flow freezes a stored value. A stored null still freezes as null (OpenRegister `ObjectWriteKeep::keepFields`); not freezing a null is an engine finding. Verify: PHPUnit `TempoLeavePackageTest::testATimeEntryCarriesItsSourceStatus`.
- [x] 6.18 `OpenRegisterScope` asks the container for OpenRegister's `SystemOperationContext` class when the contract alias is not registered in the process (as during `occ upgrade`), so the stored job class repair step runs without the removed facade (iafc item 36). Verify: PHPUnit `OpenRegisterScopeTest::testWithoutTheContractAliasTheConcreteClassIsTheRunner`.
- [x] 6.19 Every shipped step's `onError` sits on the step beside `type`, not in `config`, where nothing reads it and OpenRegister refuses to publish the flow (found on cloud, 24 Dec: `strippenkaart-sync`, `jira-issue-children`, `crm-poll`, the two reconciles' `page-held` and seven `eboekhouden-pull` steps). Verify: PHPUnit `ShippedFlowErrorPolicyTest`.
- [x] 6.20 The Jira and Tempo README says to install dossiq's `conduction-issues` package first (Issue case type `0be24be1-2157-58fb-9e70-3757dbe32f61`), where `caseType` is set, and to publish the manual-trigger sub-flows before the poll's dry run, since a dry run only goes into a published sub-flow. Publishing them on import was not chosen: an import lands every flow as a draft by design (portable-flows). Verify: README, steps 1, 3 and 6.
- [x] 6.21 The sync flows read their settings once per run (iafc-slim-flow-items, 24 Dec): every top-level step that applies `jira-tempo-settings` or `github-issues-settings` declares its output as a run constant (`runConstants`, OpenRegister change `flow-run-constants`), as do the Jira status table (`jiraStatuses`) and the CRM context (`crmContext`); `jira-issues-poll` drops the raw status list and the probe before it reads the issues. OpenRegister keeps a run constant once in the run's token and lays it under every later step's items, also in the sub-flows, so the items the polls fan out carry only their own record. On cloud the dry run of 446 issues, each item carrying the settings and the status list (about 119 KB), ran out of 512 MB. An OpenRegister without run constants ignores the key and runs the flows as before. Verify: PHPUnit `PackageRunConstantsTest`; OpenRegister `FlowRunConstantsMemoryTest`.
- [x] 6.22 A package folder imports above PHP's `max_file_uploads` (hydra#870, cloud 24 Dec: the 57-file Jira/Tempo folder was dropped before Nextcloud loaded): `src/configurationFolder.js` joins the folder in the browser exactly as `ConfigurationDirectoryCodec::join()` does, and the import screen sends one JSON document instead of one `file[]` part per file; a zip still uploads as one file. Verify: Vitest `configurationFolder.spec.js` and `importPreviewDialogPackage.spec.js`.
- [x] 6.23 `configurations/github-app/` is a package (hydra#870, cloud 24 Dec: it held only `sources/github-app.json`, so neither the import screen nor `config:import` accepted it, and `github-issues`' `preferSource: github-app` stayed unresolved): it ships an `integriq-configuration.json`, and both READMEs say to import the package. Verify: PHPUnit `GitHubAppPackageTest`.
- [x] 6.24 `jira-issues-poll` scales to any number of issues (24 Dec, after the slimmed cloud dry run died at 367 of 446 issues; Ruben: memory per run bounded and independent of N, no single request finishes the backfill). Two repeat steps that page by cursor, collect nothing and run in slices of 10 pages or 600 seconds (OpenRegister change `flow-iteration-slices`): `pages` hands each issue of a page to `jira-issue-upsert`; `links` then reads the same `jira-issues` read again with `fields` `parent,issuelinks,updated` (`updated` is the synchronization's cursor field, which every record it reads must carry) and hands each page to `jira-issue-relations`, so a parent or link on a later page is set. `jira-issue-relations` names its own case (`rel.caseUuid`; it used to match `facts.caseUuid`, which the poll's items do not carry), skips an issue whose own case is not stored and counts `relationsUnresolved` and `relationsOfUnstoredCases`. The `jira-issues` synchronization takes its `fields` from `variables.fields` (default `*all`). The incremental cursor still moves only when the run completes. Verify: PHPUnit `JiraIssuesPollItemsTest`; the DB-backed scratch runs in the PR (2,000 / 10,000 / 20,000 synthetic issues under memory_limit 512M).
- [x] 6.25 `jira-issue-children` hands each comment, note part and follower on with only `facts` (and after the mapping `note`), not the whole issue (25 Dec, after the cloud dry run of 446 issues died at issue 367 with 512 MB on beta.8 and again on beta.9). Its five splits copied the issue, changelog and comments included, onto every comment and every part. A real issue of 700 KB with 25 comments split into 57 parts took one request from 30 MB to 450 MB, because each copy is written into the run and read back as a copy of its own. With `keep` the same issue peaks at 40 MB. The settings reach the mapping as a run constant. Verify: PHPUnit `JiraIssueChildrenKeepTest`; the DB-backed dry run of the 446 most recently updated real issues in the PR.
- [x] 6.26 `tempo-worklogs-poll` and `github-issues-poll` scale to any backfill the way `jira-issues-poll` does (integriq#5241, 25 Dec). Each is one repeat step that pages by cursor, collects nothing and runs in slices (Tempo 20 pages of 50 worklogs, GitHub 10 pages of 100 issues, at most 600 seconds). A worklog carries only itself and an issue only itself and its repository, where both used to carry the whole record. `tempo-leave` runs once per page. In a cursor loop `source-paginate` reads its input items one after the other, so the GitHub poll reads every repository in one loop, each under its own cursor key (REQ-SPP-002). Verify: PHPUnit `TempoAndGitHubPollSlicesTest` and `SourcePaginateNodeTest`; the DB-backed scratch runs in the PR (2,000 and 20,000 synthetic worklogs and issues under memory_limit 512M).

## WP7. Parity gate, cut-over, deletion, broker refactor step 2

**Goal:** design D9 and D6 steps 3 to 5.

**Depends on:** WP1-WP6 merged and OR beta.6 installed on the laptop.

- [ ] 7.1 Parity on the synthetic fixtures: old job dry run vs flow dry run, identical counts per kind; 50-id payload diff per kind.
- [ ] 7.2 Parity on the laptop against the real sources, dry run, read-only. The reference counts are in design D9.
- [ ] 7.3 Real run twice on a scratch stack: the second run is all unchanged. Test the identifier case both ways.
- [ ] 7.4 Cut-over: enable the flows, re-register the webhooks to the flow hook URLs, disable the old jobs.
  - [x] GitHub: the old jobs are disabled (REQ-ITS-021). `IssueTrackerPollJob` is no longer registered, the write-back listeners no longer queue `IssueWriteBackJob`, the repair step `RemoveSupersededSyncJobs` removes scheduled instances, the App connection no longer writes `issue_tracker_sync` or the `github-issues-webhook` consumer, and the admin screen is a pointer to the flows (hydra#869). Verify: PHPUnit `RemoveSupersededSyncJobsTest`, `GitHubAppManifestFlowTest`; Vitest `adminSettingsTabs.spec.js`.
- [ ] 7.5 Delete:
  - `JiraTempoSyncJob`, `JiraReconcileJob`, `IssueTrackerPollJob`, `IssueWriteBackJob`
  - `Service/JiraTempoSync/**`, `Service/IssueTrackerSync/**`, `Service/GitHubApp/**`
  - the Jira, Tempo and IssueTracker controllers and routes
  - [x] `SessionlessCredentials` and its tests (integriq#5634): `WebhookConnection` asks OpenRegister's `CredentialBrokerHmacInterface` itself, and `BrokeredCallService` and `GitHubAppCredentialReader` resolve through `CredentialBrokerInjectionInterface` as the credential's owner. Verify: PHPUnit `GitHubAppSessionlessTest`, `BrokeredCallServiceTest`.
  - the `ServiceBindings` entries

  - [x] GitHub issue sync: `Service/IssueTrackerSync/**`, `IssueTrackerPollJob`, `IssueWriteBackJob`, the three IssueTracker controllers, their routes, the `IssueCaseStore` binding, the unused `issueSyncForm.js`/`issueSyncSections.js` and the `integriq-issue-tracker-sync` Newman collection are deleted. Both parity tests compare against frozen outputs (`tests/fixtures/parity/`). Replacement: the `configurations/github-issues` package and its flows.

  The PR lists, per deleted class, its replacement (design D2). Then check that `grep -rliE 'jira|tempo|github' lib/` finds only generic code and examples.
- [ ] 7.6 OpenRegister PR B (beta.7): remove the deprecated #16509 facade, `WebhookDelivery` and `WebhookSignatures`, after a fleet-wide grep shows no callers.
