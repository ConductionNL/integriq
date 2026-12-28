# Proposal: import existing tracker issues as conduction-issues cases

## Why

Conduction's existing GitHub issues should live in dossiq as cases of the
`conduction-issues` package (dossiq#10458), next to new work, without copying
them by hand. The issue-tracker sync already backfills a repository on its
first poll (open issues, and closed ones with `backfillClosed`), picks a case
type from the issue's labels (`labelCaseTypes`) and matches an imported issue
on `externeSleutel`, so a second run updates instead of duplicating
(REQ-ITS-004). What it does not do is set the case's own status: the inbound
mapper only records the tracker's state as the `trackerStatus` field, so every
imported case starts in the case type's first status, and a closed issue
imports as Nieuw.

## What changes

- `IssueSyncConfig` gains `inboundStatusMap`: per case type uuid, a map from
  an issue label (first match wins) or the issue state (`open`, `closed`) to a
  status of that case type, by name. It is configuration, read like
  `labelCaseTypes`; dossiq gets no tracker-specific code.
- `IssueCaseMapper::caseFor()` writes `status` when the map yields one for a
  new case, and for an existing case only when the issue's state or mapped
  label changed since the last sync, so a handler's status move in dossiq is
  not overwritten by an unchanged issue.
- A documented example configuration for the `conduction-issues` package in
  `docs/features/issue-tracker-sync.md`: labels `epic`, `beheermelding`,
  `partnerbesluit` and `iso-registratie` onto their case types, the rest onto
  `conduction-issue`, closed onto Gesloten and open onto Nieuw. Case type uuids
  are per instance, so the example names them as placeholders.

## Out of scope

- A Jira adapter: the tracker is GitHub, the only adapter the sync has.
- Renaming `externeSleutel`: it is dossiq's field name, used by the live sync.
  Renaming it to English is its own change in dossiq with a migration.
