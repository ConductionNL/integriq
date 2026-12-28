# Delta: jira-tempo-sync

## ADDED Requirements

### Requirement: Time and leave belong to a real humaniq Employee (REQ-JTS-050)

A time entry or leave request written from Tempo MUST name, in `employeeId`, the humaniq Employee whose `nextcloudUserId` is the Nextcloud account the Jira author resolves to. It MUST be owned by that account. A worklog or leave period of a person without such an Employee MUST NOT be written, and the step that drops it MUST count it in the run. No id derived from the Jira account MAY stand in for a missing Employee.

#### Scenario: A worklog of a person with an Employee
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a Tempo worklog whose author maps to `ruth` in the user map, and a humaniq Employee with `nextcloudUserId` `ruth`
- **WHEN** `tempo-worklog-upsert` writes it
- **THEN** the entry's `employeeId` is that Employee's id and its owner is `ruth`

#### Scenario: A worklog of a person without an Employee
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a Tempo worklog whose author is not in the user map, or has no Employee for the mapped account
- **WHEN** `tempo-worklog-upsert` runs
- **THEN** no entry is written, and `author-known` or `employee-known` counts the dropped worklog

#### Scenario: A leave period names the real Employee
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a leave period of a person whose account resolves to `ruth`, with an Employee for `ruth`
- **WHEN** `tempo-leave` writes it
- **THEN** the leave request's `employeeId` is that Employee's id, its `userId` and owner are `ruth`, and a person without an Employee gets no request

### Requirement: A time entry carries its WBSO flag, its clock times and its own description (REQ-JTS-051)

A time entry written from a Tempo worklog MUST set `wbso` from the Tempo work attribute named in `settings.tempo.wbsoAttribute`, and MUST leave `wbso` out when the worklog does not carry that attribute. Only when `settings.tempo.wbsoCaseTags` lists tags MAY a tag on the linked case decide. A single-part worklog with a start time MUST be written with `startedAt` and `endedAt` in UTC, from its start in `settings.timeZone` and its seconds, unless its start falls on another UTC day than its start date. The description MUST be the worklog's own. It MUST be empty when the worklog has none or holds only Tempo's default text for an issue, and it MUST NOT hold the Jira key.

#### Scenario: WBSO follows the Tempo attribute
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** `wbsoAttribute` `_WBSO_` and a worklog whose `_WBSO_` value is `true`
- **WHEN** it is mapped
- **THEN** the entry's `wbso` is true, it is false for `false`, and it is left out when the worklog has no `_WBSO_`

#### Scenario: A worklog with a start time is clocked
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a two-hour worklog on 2026-12-21 at 09:00 in Europe/Amsterdam
- **WHEN** it is mapped
- **THEN** `startedAt` is 2026-12-21T08:00:00+00:00 and `endedAt` 2026-12-21T10:00:00+00:00

#### Scenario: A worklog without a description
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a worklog without a description, or with `Werken aan issue OC-350`
- **WHEN** it is mapped
- **THEN** the entry has no description

### Requirement: A resync links an entry to a case that arrived later (REQ-JTS-052)

Every write of a time entry from a Tempo worklog MUST set `domainObjectRef` to the case of the worklog's Jira issue when that case exists, so a resync links an entry written before its case.

#### Scenario: The case arrived after the entry
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** an entry written while its case did not exist
- **WHEN** the worklog is synced again after the case was written
- **THEN** the entry's `domainObjectRef` is the case and `domainObjectType` the configured case type

### Requirement: The write-back finds the author through the Employee (REQ-JTS-053)

`tempo-worklog-outbound` MUST name as the worklog's author the user-map account of the entry's Employee's `nextcloudUserId`, then of the entry's `userId`. For an entry imported with a derived employee id it MUST fall back to that id's account, then to the owner's account. A clocked entry MUST send its local `startTime`.

#### Scenario: An entry of a real Employee
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** an entry whose Employee has `nextcloudUserId` `ruth`, mapped to `acc-ruth`, owned by `ann`
- **WHEN** it is written back
- **THEN** the worklog's author is `acc-ruth`

#### Scenario: An entry imported before this change
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** an entry whose `employeeId` is the id derived from `acc-ruth`
- **WHEN** it is written back
- **THEN** the worklog's author is `acc-ruth`
