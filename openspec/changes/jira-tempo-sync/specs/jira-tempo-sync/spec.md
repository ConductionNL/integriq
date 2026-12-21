## ADDED Requirements

### Requirement: integriq ships Jira Cloud and Tempo Cloud source templates (REQ-JTS-001)

integriq MUST seed a `jira-cloud` and a `tempo-cloud` source template, both disabled. Neither MAY hold a token, site URL, e-mail address or other value of any organisation. `jira-cloud` MUST authenticate with HTTP Basic from `configuration.authentication.username` and a broker credential of provider `generic-basic`; `tempo-cloud` MUST send `Authorization: Bearer` from a broker credential of provider `generic-bearer`.

#### Scenario: The templates hold no secret
@e2e exclude seed data with no screen of its own; covered by the fragment PHPUnit
- **GIVEN** a fresh install
- **WHEN** the register.d fragments are imported
- **THEN** the sources `jira-cloud` and `tempo-cloud` exist with `isEnabled` false
- **AND** each names its credential by a `credentialRef` placeholder and carries no token value

#### Scenario: An administrator connects Jira
@e2e exclude a server-side call against a third-party API; covered by the fragment PHPUnit and the brokered-call PHPUnit (REQ-SBC-001)
- **GIVEN** a credential `jira-cloud-api-token` of provider `generic-basic` with `allowedApps` integriq
- **WHEN** an administrator sets the site URL and e-mail address on `jira-cloud` and enables it
- **THEN** a call sends `Authorization: Basic` built from the e-mail address and the resolved token
- **AND** the token appears in no source, call log or log line

### Requirement: The Jira probe passes only on a real account (REQ-JTS-002)

The `jira-cloud` probe MUST call `/rest/api/3/myself` and MUST read the credential as accepted only when the answer is 200 with an `accountId` in the body. An expired Jira token answers 404 and empty searches, not 401.

#### Scenario: An expired token fails the probe
@e2e exclude a server-side probe; covered by PHPUnit with recorded answers
- **GIVEN** a `jira-cloud` source whose token has expired
- **WHEN** the probe runs
- **THEN** the probe reads "credential not accepted" and no synchronisation run starts

### Requirement: Ids are identical to the Python importer's (REQ-JTS-003)

Every object the sync writes MUST carry `@self.id` = UUIDv5 in the URL namespace over `jira:<kind>:<id>`, with the kinds and identifiers of jira-migration `importer/transform.py`.

#### Scenario: A live run converges with the historical load
@e2e exclude a data rule; covered by PHPUnit against ids computed by the Python importer
- **GIVEN** issue id 10001 loaded by the importer
- **WHEN** the sync maps the same issue
- **THEN** the case id is `26f13e2f-94e1-53b4-888d-be396dea63c6`, the importer's id, and the case is updated, not duplicated

### Requirement: The sync is incremental, read-only and idempotent (REQ-JTS-004)

The Jira synchronisations MUST select by `updated >= <cursor>` through `/rest/api/3/search/jql` with `nextPageToken`, and the Tempo synchronisations by `updatedFrom`. They MUST run every 15 minutes, MUST honour `Retry-After`, MUST NOT write to Jira or Tempo, and MUST log counts only. A second run over unchanged data MUST change nothing.

#### Scenario: A second run changes nothing
@e2e exclude a background job; covered by Newman against recorded fixtures
- **GIVEN** a completed run against the fixtures
- **WHEN** the same run repeats
- **THEN** every object is skipped as unchanged and the cursor stays where it was

#### Scenario: A closed issue is created in its own state
@e2e exclude a background job; covered by PHPUnit and the live run of 3.1
- **GIVEN** an issue that is already Done in Jira and has no case yet
- **WHEN** the sync creates its case
- **THEN** the create runs in OpenRegister's historic-import scope (`LifecycleStatesKeeperInterface::keepingStates`), so the case starts in the package status for Done instead of being refused for not starting in the lifecycle's initial state; an update runs outside that scope and meets the lifecycle's transitions

#### Scenario: A status moved back in Jira is mirrored
@e2e exclude a background job; covered by PHPUnit (OpenRegisterAdaptersTest)
- **GIVEN** a case In Progress whose issue Jira moved back to To Do
- **WHEN** the sync updates the case and the lifecycle refuses that move as a transition
- **THEN** the status is moved through OpenRegister's off-edge move (`LifecycleOffEdgeMoveInterface`) on behalf of integriq, with the reason recorded, and the other fields are saved after it
- **AND** a refusal of an update that keeps its status still counts as failed

#### Scenario: A failed write is read again
@e2e exclude a background job; covered by PHPUnit (JiraTempoSyncRunTest, SyncCursorTest)
- **GIVEN** a complete pass in which one case write failed
- **WHEN** the pass ends
- **THEN** the cursor advances as usual, the failed issue's id is stored (at most 200), and the next pass reads it again by id beside its incremental clause, so one permanent failure never re-reads the backfill

#### Scenario: A ticket's agreement is pipelinq's
@e2e exclude a background job; covered by PHPUnit (KeptFieldsTest)
- **GIVEN** a ticket created with the importer's `agreement`, which pipelinq's SLA engine empties without an SLA policy
- **WHEN** a later pass maps the same ticket
- **THEN** the stored `agreement` (or its absence) stands and the ticket counts unchanged

#### Scenario: The store's own shape is no change
@e2e exclude a background job; covered by PHPUnit and the live run of 3.1
- **GIVEN** a case the sync wrote with an empty description and its tags in its own order
- **WHEN** the stored case comes back without the empty field and with the tags reordered
- **THEN** the next run counts it unchanged: an empty value equals an absent one and a list of plain values compares as a set

#### Scenario: An issue deleted in Jira is kept
@e2e exclude a background job; covered by PHPUnit
- **GIVEN** a case synced from an issue that Jira no longer lists
- **WHEN** the reconcile runs
- **THEN** the case keeps its data and gets the status `removed-in-jira`

### Requirement: Tempo worklogs become humaniq time entries (REQ-JTS-005)

A Tempo worklog MUST become a humaniq TimeEntry with the id and fields the jira-migration importer gives it (`worklog_to_humaniq_entry`). A worklog over 24 hours MUST become equal parts on the same day whose hours add up to the worklog's, rounded to the cent. The Tempo account and customer, WBSO attribute and Jira issue MUST be kept as provenance beside it.

#### Scenario: A worklog on a synced issue
@e2e exclude a data mapping; covered by PHPUnit against the importer's own output
- **GIVEN** a worklog of 1.5 hours on issue `ABC-12`, whose case exists
- **WHEN** it is mapped
- **THEN** the entry has the importer's id, 1.5 hours, the project id of `ABC` and the case as its domain object

#### Scenario: A worklog of 50 hours on one day
@e2e exclude a data mapping; covered by PHPUnit against the importer's own output
- **GIVEN** a worklog of 50 hours booked on one date
- **WHEN** it is mapped
- **THEN** it becomes three entries of 16.67, 16.67 and 16.66 hours on that date, the first with the worklog's id and the others with the importer's part ids

#### Scenario: A leave booking
@e2e exclude a data mapping; covered by PHPUnit against the importer's own output
- **GIVEN** a worklog on the Tempo account VERLOF or CONDUCTION
- **WHEN** it is mapped
- **THEN** it becomes no time entry, only part of a leave request (REQ-JTS-006), as the importer's worklogs pipeline leaves leave out, so its hours are not counted twice

### Requirement: Tempo leave becomes humaniq leave requests (REQ-JTS-006)

Worklogs on the Tempo accounts VERLOF (holiday) and CONDUCTION (sick) MUST become humaniq leave requests per person and leave type, merged into ranges that bridge gaps of up to three days, with the importer's ids (`build_leave_objects`). Because a range's id hangs on its first day, the sync MUST coalesce over all leave of the person's year, not only the changed bookings.

#### Scenario: Leave on a Friday and the Monday after
@e2e exclude a data mapping; covered by PHPUnit against the importer's own output
- **GIVEN** VERLOF bookings of 8 hours on Friday 9 and Monday 12 January
- **WHEN** they are mapped
- **THEN** they become one approved holiday request from 9 to 12 January of 16 hours, with the importer's id

### Requirement: Jira issues become dossiq Issue cases (REQ-JTS-007)

A Jira issue MUST become a `conduction-issues` Issue case as the importer's cases pipeline (jira-migration `cases.py`) maps it, with id `jira:case:<issue id>`. The Jira key MUST be the case's `identifier` in the create call itself (dossiq freezes a case number and cannot delete a case) and its `externeSleutel`; type, priority, first component, reporter, assignee, URL, tracker status and last sprint MUST be case fields.

#### Scenario: A bug in progress
@e2e exclude a data mapping; covered by PHPUnit against the importer's id and flattening
- **GIVEN** Jira bug `WOO-589` with priority Highest, in status category "indeterminate"
- **WHEN** it is mapped
- **THEN** the case has `externeSleutel` `WOO-589`, type `bug`, priority `kritiek` and tracker status `in behandeling`

### Requirement: Cases carry Jira's data natively (REQ-JTS-009)

Labels, components (`component:`), status (`jira-status:`), resolution (`jira-resolution:`) and non-default Security, Quality, Bron and WBSO values MUST be native case tags, not JSON text. The description MUST be Markdown. Created, resolved (closed only) and due dates MUST be `startDate`, `endDate`, `plannedEndDate`. A new case MUST start with publication state `nog-niet`; an update MUST keep the stored publication state, which publishing owns.

#### Scenario: A re-read keeps a published case published
@e2e exclude a data mapping; covered by PHPUnit (KeptFieldsTest)
- **GIVEN** case `WOO-589` was published, so it carries `publicatie:gepubliceerd`
- **WHEN** the issue changes in Jira and the sync reads it again
- **THEN** its Jira tags and fields are updated, its `identifier` is still `WOO-589` and its publication state is unchanged

### Requirement: The sync is driven by Jira webhooks (REQ-JTS-008)

The Jira sync MUST be event-driven: integriq MUST register a Jira admin webhook with the brokered token for issue, comment, worklog, issue-link and project events, filtered on the enabled projects, with a broker-held secret, and unregister it when the source is off. A delivery without a valid HMAC-SHA256 signature over its raw body (`X-Hub-Signature`) MUST be refused unread, and each `X-Atlassian-Webhook-Identifier` MUST be handled at most once.

#### Scenario: A signed delivery updates its case
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (JiraWebhookTest) and Newman with recorded deliveries
- **GIVEN** the `jira-cloud` source is enabled and its webhook is registered
- **WHEN** Jira delivers `jira:issue_updated` for issue 10001 with a valid signature
- **THEN** integriq reads issue 10001 through the API and updates its case

#### Scenario: An unsigned or forged delivery is refused
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (JiraWebhookTest)
- **WHEN** a delivery arrives without a signature, or with one made under another secret
- **THEN** it is refused and nothing is read or written

#### Scenario: A retried delivery is handled once
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (JiraWebhookTest)
- **GIVEN** a delivery with identifier `d-1` was handled
- **WHEN** Jira delivers `d-1` again
- **THEN** it is acknowledged and nothing is read or written

### Requirement: Deliveries only name what changed (REQ-JTS-010)

A delivery MUST only name what changed: the sync MUST read the issue again through the API and map it as REQ-JTS-004 and REQ-JTS-007 describe, so a forged or stale body never becomes data. An issue deleted in Jira MUST get the status `removed-in-jira`, never a hard delete.

#### Scenario: A deleted issue is marked, not deleted
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (JiraWebhookReceiverTest)
- **GIVEN** issue 10001 has a synced case
- **WHEN** Jira delivers `jira:issue_deleted` for it with a valid signature
- **THEN** the case's tracker status becomes `removed-in-jira` and the case still exists

### Requirement: Polling is only a safety net (REQ-JTS-011)

Polling MUST remain only as a safety net: the first backfill and one reconcile pass, nightly or on demand. Tempo MUST use webhook subscriptions when Tempo's v4 API offers them; otherwise Tempo MUST be the one polled source, by `updatedFrom` every 15 minutes, documented as the exception.

#### Scenario: A registered webhook makes the Jira poll daily
@e2e exclude a background job with no screen; covered by PHPUnit (JiraTempoSyncRunTest::testARegisteredWebhookMakesTheJiraPollDaily)
- **GIVEN** the Jira webhook is registered
- **WHEN** the 15-minute job runs again within a day of the last complete read
- **THEN** it skips the Jira read and still reads Tempo

### Requirement: A case follows the Jira status and keeps its history (REQ-JTS-012)

The case `status` MUST be the Issue package status for the Jira status: by name where the package is finer, else by status category, else Nieuw. With the changelog read, `statusHistory` MUST hold the creation status and every change to another package status, oldest first, with the original time and author, as the importer writes it; `currentStatusEnteredAt` MUST be its last time.

#### Scenario: The history matches the historic load
@e2e exclude a data mapping; covered by PHPUnit (JiraCaseStatusTest)
- **GIVEN** an issue moved To Do, Selected for Development, In Progress, Done, with its changelog out of order
- **WHEN** the sync maps it
- **THEN** `status` is Gesloten and `statusHistory` is the same text the importer's `status_history` writes for that issue

### Requirement: A case names its parent and linked cases (REQ-JTS-013)

The parent issue MUST be the case's `parentCase`. A `Blocks` link MUST put the blocking case in the blocked case's `blockingCases`; every other link type MUST put the other case in `associatedCases`. A relation MUST only name a case that exists or is written in the same pass, and a pass MUST write parents before their children.

#### Scenario: Links match the historic load
@e2e exclude a data mapping; covered by PHPUnit (JiraCaseRelationsTest)
- **GIVEN** five issues with a parent, Blocks, Relates and Duplicate links, and a link to an issue outside the sync
- **WHEN** one pass maps them
- **THEN** each case gets the relations the importer's `link_relations` gives it, and the outside link is left out

### Requirement: A closed issue gives its case a result (REQ-JTS-014)

A closed issue (status category done) MUST get a result object with the importer's id, written before its case, and the case MUST name it as `result`. The result type MUST be "Geen actie nodig" when the "Won't fix" field holds a reason or the status is Afgewezen or Rejected, else "Opgelost"; the reason, or else `Jira: <resolution>`, MUST be its description. A failed result write MUST leave the case without `result`.

#### Scenario: A rejected issue closes without action
@e2e exclude a data mapping; covered by PHPUnit (JiraCaseResultTest)
- **GIVEN** an issue closed with status Afgewezen and resolution Declined
- **WHEN** the sync maps it
- **THEN** its result is "Geen actie nodig" with description `Jira: Declined`, as the importer's `case_result` gives it

### Requirement: Jira watchers follow the case (REQ-JTS-015)

With `watchers` on (the default), every watcher of a synced issue whose account is in `userMap` MUST follow its case through OpenRegister's follows, in Jira's order and each once, as the importer's `case_watchers` gives them. The sync MUST only add follows and MUST leave an existing follow as it is. A dry run MUST store no follow.

#### Scenario: Watchers follow once
@e2e exclude a data mapping; covered by PHPUnit (CaseWatchersTest, JiraTempoSyncRunTest::testJiraWatchersFollowTheCase)
- **GIVEN** an issue watched by two mapped accounts, one twice, and by an account outside the user map
- **WHEN** the sync writes its case, and runs again
- **THEN** the two users follow the case in Jira's order, the outside account follows nothing, and the second run stores no follow

### Requirement: Tempo worklogs arrive by webhook (REQ-JTS-016)

Tempo Cloud v4 offers webhook subscriptions, so Tempo MUST NOT stay a polled source once its subscriptions are registered. A delivery MUST be refused unread unless `Tempo-Signature` is the HMAC-SHA256 of its raw body followed by `Tempo-Timestamp`, under the subscription's broker-held shared secret. Only `worklog.created`, `worklog.updated` and `worklog.deleted` MUST be read, by event id at most once, and only the worklog id MUST be taken from the body.

#### Scenario: A signed worklog delivery names its worklog
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (TempoWebhookTest)
- **GIVEN** a `worklog.updated` delivery for worklog 38, signed over body and timestamp
- **WHEN** integriq checks it
- **THEN** it verifies and names worklog 38, and the same delivery with another timestamp, another secret or a plan event is not read

#### Scenario: Registered subscriptions make the Tempo poll a daily safety net
@e2e exclude a background job with no screen; covered by PHPUnit (JiraTempoSyncRunTest, TempoWebhookRegistrationTest)
- **GIVEN** the sync is enabled, not a dry run, and its three Tempo subscriptions are registered
- **WHEN** the 15-minute job runs an hour after the last complete Tempo read
- **THEN** it skips the Tempo read, and a day after that read it reads Tempo again

### Requirement: Restricted Jira issues are held back (REQ-JTS-017)

An issue with a non-empty `fields.issuerestriction.issuerestrictions` MUST NOT become a case, CRM object, note or follow, in the polled read, the CRM read or a webhook delivery, until it can map to a confidential case for the restriction's groups. Each run MUST count such issues as `restricted`, and a delivery for one MUST answer 202 `restricted`. The empty restriction Jira returns on every issue MUST NOT hold an issue back.

#### Scenario: A restricted issue is counted, not written
@e2e exclude a background job with no screen; covered by PHPUnit (JiraRestrictionTest, JiraTempoSyncRunTest::testARestrictedIssueIsCountedNotWritten)
- **GIVEN** a read of two changed issues, one with a project-role restriction
- **WHEN** the sync runs for real
- **THEN** only the unrestricted issue becomes a case, the run reports `restricted` 1, and the cursor moves past both

#### Scenario: A delivery for a restricted issue writes nothing
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (JiraWebhookReceiverTest::testARestrictedIssueWritesNoCase)
- **GIVEN** a signed delivery whose issue, re-read from Jira, carries a group restriction
- **WHEN** integriq handles it
- **THEN** it answers 202 `restricted` and writes no case

### Requirement: Hours are booked through humaniq's command (REQ-JTS-018)

A time entry the sync writes for real MUST be booked by dispatching humaniq's `TimeEntryRequestedEvent` under the sync's id (humaniq REQ-TEC-013..015), never into humaniq's register, once the installed humaniq keeps entries in step by id. A refusal MUST count as a failed write. Until then, and in a dry run, the sync MUST write as before.

#### Scenario: A worklog becomes a booking request
@e2e exclude a server-side command between apps; covered by PHPUnit (HumaniqTimeEntryUpserterTest)
- **GIVEN** a humaniq that keeps entries in step by id
- **WHEN** the sync writes a mapped worklog for real
- **THEN** integriq dispatches the command with the entry's id, Employee, date, hours and details, and humaniq's answer becomes created, updated or unchanged
- **AND** the reconcile's `sourceStatus` mark goes as an id-only request (humaniq REQ-TEC-016), while a dry run or an older humaniq writes through OpenRegister instead

### Requirement: An issue lands on the case type of its Jira issue type (REQ-JTS-019)

With the setting `caseTypes` = `split` (dossiq conduction-issues 1.2.0 installed), the sync MUST route each issue as the importer's `JIRA_MIG_CASE_TYPES=split` does: Epic, Beheermelding, Partnerbesluit and ISO-registratie get their own case type, status and result types, everything else stays an Issue. It MUST write only properties the routed case type declares. Without the setting every issue MUST stay an Issue case.

#### Scenario: A Besluit becomes a Partnerbesluit
@e2e exclude a server-side mapping with no UI of its own; covered by PHPUnit (JiraCaseSplitTest, pinned on the importer's output)
- **GIVEN** `caseTypes` is `split`
- **WHEN** the sync maps a closed Jira Besluit with status Afgewezen
- **THEN** its case has the Partnerbesluit case type and status, and only the properties that type declares
- **AND** its result is Afgewezen of the Partnerbesluit result types

### Requirement: Credentials are used without a session only inside OpenRegister's system operation (REQ-JTS-020)

A webhook receiver, which has no user session, MUST NOT read its webhook secret: OpenRegister MUST check the signature inside its system-operation scope against the credential named in integriq's settings, and anything but a yes MUST refuse the delivery with 401. A background job without a session MUST resolve its inject-only secrets inside OpenRegister's system operation when OpenRegister offers it.

#### Scenario: A signed delivery is checked by OpenRegister
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (SessionlessWebhookCredentialsTest, JiraWebhookReceiverTest, TempoWebhookReceiverTest)
- **GIVEN** the setting `webhookSecret` names a credential that allows integriq
- **WHEN** Jira delivers an event signed with that credential's secret
- **THEN** OpenRegister checks the signature inside its system operation and the delivery is handled
- **AND** the secret never reaches integriq

#### Scenario: An OpenRegister without the sessionless check refuses deliveries
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (SessionlessWebhookCredentialsTest, JiraWebhookReceiverTest, TempoWebhookReceiverTest, GitHubAppSessionlessTest)
- **WHEN** a delivery arrives and OpenRegister cannot check signatures without a session (no `SystemOperationCredentials` class, or the class without `verifyWebhookSignature` and `resolveForSystemOperation`, as on OpenRegister 2.2.0-beta.6 and later)
- **THEN** it is answered 401, logged, and nothing is read or written
- **AND** integriq never calls a method OpenRegister does not have, so neither the old nor the new OpenRegister causes a fatal error

#### Scenario: A background resolve on an OpenRegister without the sessionless API answers null
@e2e exclude a background job with no screen; covered by PHPUnit (SessionlessWebhookCredentialsTest)
- **WHEN** a background job asks for a sessionless resolve and OpenRegister does not offer it
- **THEN** the resolve answers null and logs why, without asking OpenRegister
- **AND** the caller keeps its own older path (the owner-pinned resolve), whose refusal the run reports

#### Scenario: A background read resolves its token inside the system operation
@e2e exclude a background job with no screen; covered by PHPUnit (BrokeredCallServiceTest)
- **GIVEN** no user session and an OpenRegister with the system-operation resolve
- **WHEN** the sync job calls Jira or Tempo
- **THEN** the source token is resolved inside OpenRegister's system operation for integriq
- **AND** when OpenRegister refuses it, the owner-pinned resolve runs as before

### Requirement: Strippenkaarten become shillinq prepaid pools (REQ-JTS-021)

A Tempo account in the category `Strippenkaart` MUST become one shillinq `RetainerPool` with `poolKind` `prepaid`, and every Tempo worklog that draws on it MUST become one `RetainerDrawdown`, with the ids and fields jira-migration's `importer/pipelines/strippenkaart.py` gives them (`10c-strippenkaart-mapping.md`). A worklog MUST draw on the card its `_Acount_` attribute names; without the attribute it MUST draw on the card of its issue's `Account`. The bought hours MUST be the sum of the card's Budget issues (a negative one is a correction), the opening balance bought minus drawn, and a drawdown's `timeEntryId` MUST be the id the worklog sync gives the humaniq time entry. Because a balance depends on every worklog of a card, this MUST be a full pass with the weekly reconcile, off until `strippenkaart.enabled` is set, and it MUST write nothing unless every read was complete.

#### Scenario: A card and its worklogs land on the importer's objects
@e2e exclude a background pass with no screen of its own; covered by PHPUnit (StrippenkaartMapperTest, pinned on the importer's output for the same synthetic fixture)
- **GIVEN** a Strippenkaart account with two bundles and a correction, and worklogs booked on it by attribute and by issue
- **WHEN** the pass maps them
- **THEN** the pool, its bundles, balance and drawdowns equal what the Python importer builds, id for id
- **AND** a worklog on a card issue but booked to another account draws nothing

#### Scenario: A second pass changes nothing
@e2e exclude a background pass with no screen of its own; covered by PHPUnit (StrippenkaartSyncTest)
- **GIVEN** the pass ran for real
- **WHEN** it runs again on the same Jira and Tempo data
- **THEN** every pool and drawdown is unchanged
- **AND** an unreadable Tempo or an incomplete Jira read writes nothing
