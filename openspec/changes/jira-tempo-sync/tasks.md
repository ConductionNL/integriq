# Tasks: jira-tempo-sync

## 1. Sources

- [x] 1.1 Seed the `jira-cloud` and `tempo-cloud` source templates, disabled, credentials by `credentialRef` placeholder (REQ-JTS-001). Verify: `tests/Unit/Settings/JiraTempoSourceTemplatesFragmentTest.php`.
- [x] 1.2 Probe body check: `configuration.probeExpect.bodyHas` in `ConnectionProbeService`, set to `accountId` on `jira-cloud` (REQ-JTS-002). Verify: PHPUnit with a 404, a 200 without `accountId` and a 200 with one (`ConnectionProbeServiceTest::testProbeExpectsTheNamedBodyField`).

## 2. Ids and mappings

- [x] 2.1 `JiraIds::uuid()`, the PHP port of `deterministic_uuid` (REQ-JTS-003). Verify: `tests/Unit/Service/JiraTempoSync/JiraIdsTest.php` against ids computed by the Python function.
- [x] 2.2 Mapping Jira issue and comments → dossiq Issue case (package `conduction-issues`, `externeSleutel` = Jira key), per `transform.py` and `pipelines/issues.py`, `pipelines/comments.py`. Verify: PHPUnit on a synthetic issue shaped like the dump.
  - Note (20 Dec 2026): the importer's `issue_to_task()` writes a planniq `task` under `jira:issue:<id>`. The case gets the same id, so a historical load into dossiq (or a later importer pipeline for it) converges with the sync; so the case cannot share it: one uuid on two objects lets an upsert overwrite the wrong one. The case takes `jira:dossiq-case:<id>` (design D3).
  - Issue half: `JiraIssueCaseMapper` and `AdfText` (REQ-JTS-007), `tests/Unit/Service/JiraTempoSync/JiraIssueCaseMapperTest.php`. Comments: `JiraIssueCaseMapper::noteFor()`, cut to 1,000 characters as the importer's `build_comment_job` does; 3.1 writes them through `ICommentsManager`. The status uuid per tracker status is configuration of the synchronisation.
- [x] 2.3 Mapping Tempo worklog → humaniq TimeEntry, linked to the case by key, provenance (Tempo account, customer, WBSO attribute) as `worklog_provenance`, split over the cap as `humaniq_entry_ids` (REQ-JTS-005). Verify: PHPUnit.
  - `TempoWorklogMapper` (pure, no I/O), `tests/Unit/Service/JiraTempoSync/TempoWorklogMapperTest.php` against the importer's output on the same synthetic worklogs. The importer rounds hours to the cent per person-month; a sync sees a few worklogs, so it rounds per worklog (parts still add up). Wiring it into a synchronisation is 3.1.
- [ ] 2.4 Mapping CRM, BEHEER and ISO projects → pipelinq, per `10b-crm-mapping.md` and `pipelines/crm.py`. Verify: PHPUnit.
  - Note (20 Dec 2026): `pipelines/crm.py` refuses to write without the private-mode scrub stage (secrets, key material, BSN, IBAN redacted from title, description and folded comments; lane hub-jira-scrub-github-writer-1219). The PHP port needs that scrub as well, before any write, so it is one task with the mapping, not after it. ISO is archive only (10b decision 3): no live sync.
  - Scrub stage ported (20 Dec 2026, branch feature/jira-tempo-sync-crm): `Scrub\PrivateScrub` (redact, merge, counts) over `KeyMaterialDetector`, `SecretDetector` (gitleaks pass not ported) and `PiiDetector` (BSN, IBAN, personal dates), each tested against the Python's own output on synthetic strings. Next: the lead, ticket and SLA policy payload builders from `crm.py`, the pipeline lookup by title, and wiring as a third read of the run.
- [x] 2.5 Mapping leave → humaniq, per `pipelines/leave.py` (REQ-JTS-006). Verify: PHPUnit.
  - `TempoLeaveMapper`, `tests/Unit/Service/JiraTempoSync/TempoLeaveMapperTest.php` against the importer's output. The Employee payload (`employee_payload`, with the Nextcloud uid lookup by e-mail) stays with 3.1, where the user lookup lives.
- [ ] 2.6 Strippenkaarten → shillinq: waits on jira-migration `10c` (lane jira-strippenkaart-shillinq-1220). Not a stub until then.

## 3. Synchronisations

- [ ] 3.1 Synchronisations and 15-minute jobs, `dryRun` first, `search/jql` with `nextPageToken`, `updatedFrom` for Tempo, cursor overlap one minute (REQ-JTS-004). Verify: Newman dry run and real run against recorded fixtures; the second run changes nothing.
  - Service and job (20 Dec 2026): `JiraTempoSyncJob` (every 15 minutes, no parallel runs) runs `JiraTempoSyncRun`: Jira issues through `JiraIssuePager` (`search/jql`, `nextPageToken`, JQL from `SyncCursor` in the account's time zone, one minute overlap, backfill from 2026-08-24 without a cursor), then Tempo worklogs through `TempoWorklogPager` (`updatedFrom`, offset while `metadata.next`). Issue keys of worklogs on issues the run did not read come from an `id in (...)` lookup; the case uuid is derived from the issue id, so no case lookup is needed. Writes go through `ObjectUpserter`, which skips an object whose written fields are unchanged (`PayloadDiff`). A cursor advances only after a complete read and never in a dry run. Settings and cursors in app config (`SyncSettings`: `enabled` false and `dryRun` true by default, project keys, time zone, case type, user map, targets); no token there. Calls withhold bodies from the call log; the run log holds counts. Verified by PHPUnit with recorded synthetic pages (`JiraTempoSyncRunTest`, `PagersTest`, `SyncCursorTest`): dry run writes nothing, a second run changes nothing, an incomplete read keeps the cursor.
  - Probe (D2): each run reads `/rest/api/3/myself` first and stops, Tempo included, when it names no account. Comments: `CaseNotes` posts the comments of a changed issue created after the stored cursor (so the read overlap posts nothing twice) through `NoteSink` (OpenRegister's note writer), from the search's embedded page or, for more, `/rest/api/3/issue/{id}/comment`. Worklog issue keys and case ids: `WorklogEntries`. Verified: `CaseNotesTest`, `JiraTempoSyncRunTest`.
  - Still open in 3.1: the Newman dry run and real run against recorded fixtures, and the humaniq TimeEntry schema slug check on a live stack (default `humaniq`/`timeEntry`, configurable).
- [x] 3.1b Leave in the sync: coalesce over the person's whole year (REQ-JTS-006), so for each person with a changed leave booking read `/worklogs/user/{accountId}` for that year and upsert `TempoLeaveMapper::requests()`. Verify: PHPUnit.
  - `LeaveSync` after the worklog read; the worklog cursor waits until every year read is complete. Target `humaniq`/`leaveRequest` (configurable as `leaveRequests`). A range that a removed booking shortened at its start gets a new id; the old range is left for the reconcile (3.2). A range across New Year is coalesced per year. Verified: `LeaveSyncTest`, `JiraTempoSyncRunTest::testAFailedLeaveReadKeepsTheWorklogCursor`.
- [x] 3.2 Weekly reconcile: `removed-in-jira` status, never a hard delete. Verify: PHPUnit.
  - `JiraReconcileJob` (weekly) runs `JiraReconcile`: probes Jira, lists every issue id of the configured projects (`project in (...)`, no unbounded JQL), and sets the case field `trackerStatus` to `removed-in-jira` on a synced case of those projects whose issue is not listed; nothing else on the case changes. It marks nothing when the probe fails, the listing is incomplete, no projects are configured, or Jira lists nothing while cases exist; a dry run counts only. Cases come from `CaseIndex` (OpenRegister, by case type). Verified: `JiraReconcileTest`.
  - Not yet: worklogs Tempo no longer returns (D5's TimeEntry half), and leave ranges a removed booking left behind.
- [ ] 3.3 Backfill from 24 Aug 2026 (the dump's end) on first enable. Verify: Newman with a cursor of 2026-08-24.

## 4. Close out

- [ ] 4.1 Docs: `docs/` "Keep Nextcloud in sync with Jira and Tempo" (tokens, broker registration through the UI and `POST /apps/openregister/api/credentials` with `allowedApps` integriq, enabling, dry run, switching off). Verify: docs build.
  - First version at `docs/administrators/sources/jira-tempo.md` (sources, credentials, probe, switching off). Finish the dry-run and job steps once 3.1 names the synchronisations.
- [ ] 4.2 A local run against fixtures converges with ids from the Python importer. Verify: compare ids with `python3 -m importer` output on the same fixtures.
- [ ] 4.3 Archive. Verify: `openspec validate jira-tempo-sync --strict`.
