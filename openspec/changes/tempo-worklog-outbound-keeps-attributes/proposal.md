# Proposal: tempo-worklog-outbound-keeps-attributes

## Why

`tempo-worklog-outbound` writes a cloud edit of a time entry back to Tempo with `PUT /worklogs/{id}`. Tempo's PUT replaces the worklog as a whole, and the request carried no `attributes`. So every edit on cloud of an entry that came from Tempo stripped the worklog's work attributes: the WBSO attribute (`settings.tempo.wbsoAttribute`), the account attribute (`settings.tempo.accountAttribute`), and any other attribute the organisation uses. WBSO hours decide the subsidy, and the account attribute decides where the hours are booked.

## What changes

- **Read, merge, write.** Before an update the flow reads the worklog from Tempo (`worklog-current`, `GET /worklogs/{id}`). That is one extra call per edit and none per create. `tempo-worklog-request` (1.1.0) starts the request's `attributes` from every attribute the worklog carries, unknown ones included, and changes only two of them:
  - the WBSO attribute, when the entry's `wbso` differs from what Tempo's value means (a value in `wbsoValues` is yes). It is written as `settings.tempo.wbsoWrite.yes` or `.no`, which default to `true` and `false`;
  - the account attribute, when the entry has an `allocationKey`.
  The request adds an attribute the worklog lacks only for a yes WBSO or a known account.
- A worklog Tempo cannot read is not written. The refusal is noted on the case and marked on the entry in `writeRefusal`, as with a refused update, so `tempo-worklog-outbound-retry` sends it again.
- **Create.** A new worklog carries the WBSO attribute (yes only) and the account attribute from its entry.
- `time-entry-to-tempo-worklog` (1.3.0) adds `wbso` (true, false, or null when the entry has no flag) and `account` (the entry's `allocationKey`, or null).
- `jira-tempo-settings` (1.2.0) gains `tempo.wbsoWrite`.

Integriq could also build the attributes from the entry alone, without the read. That approach drops every attribute integriq has no setting for, so it was not chosen.

## Risk

Entries imported before `tempo-worklog-complete-in-humaniq` all carry `wbso` false. An edit of such an entry before the Tempo resync (README upgrade step 12) would therefore write WBSO off. Run that resync before enabling the write-back, as step 12 already says.

## Out of scope

Jira cases, CRM and GitHub mappings.
