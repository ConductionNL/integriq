# Proposal: tempo-worklog-write-back

## Why

During January Conduction books its hours in cloud, while billing still runs from Tempo. A humaniq time entry booked on a Jira-linked case has to reach Tempo as a worklog, or the hours are not billed.

## What changes

- Flow `tempo-worklog-outbound` in the `atlassian-jira-tempo` package writes a time entry to Tempo: a new entry creates a worklog and stores its Tempo id on the entry (`sourceRef`); an entry with a stored id updates that worklog.
- Flows `tempo-entry-created` and `tempo-entry-edited` start it on `object.created` and `object.updated`. Writes by the inbound Tempo flows and by the write-back itself do not start them. Nothing starts on a delete.
- Mapping `time-entry-to-tempo-worklog`: the Jira issue of the entry's case, the author's Jira account (the user-map account whose employee uuid is the entry's `employeeId`, else the account mapped to the entry's cloud owner), seconds, date, billable seconds, and a description ending with a line naming the cloud author.
- Mapping `tempo-worklog-sent-to-entry`: the new worklog id stamped on the entry.
- No provider code: flows and mappings only, on the existing `tempo-cloud` and `jira-cloud` sources.

This implements REQ-JTS-024 and the Tempo half of REQ-JTS-025 from `jira-tempo-write-back` (PR #5260). It is kept in its own change so the two PRs do not conflict.

Story: ConductionNL/integriq#5271.
