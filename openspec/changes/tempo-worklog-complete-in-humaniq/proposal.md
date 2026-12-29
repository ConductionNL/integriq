# Proposal: tempo-worklog-complete-in-humaniq

## Why

A sample of 5,500 of the 40,645 humaniq time entries on cloud.conduction.nl, measured on 28 Dec 2026, shows the Tempo import lands incomplete:

- `wbso` is false on every entry, although 3,658 cases carry a wbso tag. WBSO hours decide the subsidy.
- `startedAt` and `endedAt` are empty.
- `employeeId` points at a uuid derived from the Jira account when no Employee was found, and a leave request always does. Both resolve to nothing.
- `@self.owner` is the importer account, not the employee.
- A worklog without a description gets the Jira key as its description: an external id in free text.
- 34% of the entries have no case link.

## What changes

- `tempo-worklog-upsert` books a worklog only for an author in the user map with a humaniq Employee for that account (`author-known`, `employee-known`), names that Employee in `employeeId`, and writes the entry owned by the employee's Nextcloud account. An author without one is not booked, and the filter step counts it in the run. Ruben decided that the 12 Jira-only people get no Employee.
- `tempo-leave` resolves the person's Nextcloud account (new mapping `tempo-leave-person`), looks the Employee up, writes the request for that Employee and owned by that account, and writes no request for a person without one.
- `tempo-worklog-to-time-entry` (1.5.0):
  - `wbso` follows the Tempo work attribute `settings.tempo.wbsoAttribute` (yes values in `settings.tempo.wbsoValues`). Without the attribute the field is left out, so a stored value stays. Opt-in: `settings.tempo.wbsoCaseTags` lets the linked case's tag decide when the attribute is missing. It is off by default because it is a guess about intent.
  - A single-part worklog with a start time is clocked. `startedAt` is the start in `settings.timeZone`, and `endedAt` is that start plus the seconds, both in UTC. A worklog whose local start falls on another UTC day stays booked to its day, because humaniq stamps the day and the timesheet month from the UTC start. A split worklog also stays booked to its day.
  - The description is the worklog's own. It is empty when the worklog has none, or when it holds only Tempo's default `Working on issue <KEY>` / `Werken aan issue <KEY>`.
  - `projectId` takes `settings.tempo.projectMap[<Jira project key>]` when the organisation maps the project, else the derived id as before.
- `time-entry-to-tempo-worklog` (1.2.0) finds the author through the entry's Employee: the user-map account of its `nextcloudUserId`, then the entry's `userId`, then the derived-id reverse lookup for entries imported earlier, then the owner. `tempo-worklog-outbound` reads the Employee first and continues when it cannot. A clocked entry sends its local `startTime`.
- The case link: the upsert already writes `domainObjectRef` on every run. A resync therefore links every entry whose case exists by then.

This supersedes the `employeeId` part of the derived-id decision in `tempo-ids-on-contracts` (REQ-JTS-030). `projectId` and the entry uuid stay derived.

## Not changed, and why

- `approvalState`: humaniq stamps it from the parent timesheet on every write and ignores a value the client sends. A Tempo worklog carries no approval status either. Tempo approvals sit on the timesheet-approval API per user and period. Carrying them over means moving humaniq timesheets through submit and approve, which is separate work.
- Partly billable hours: humaniq's TimeEntry has only the `billable` flag. Any billable seconds still mean billable.

## Out of scope

Jira cases, CRM and GitHub mappings, which other work changes in parallel.
