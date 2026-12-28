# Delta: issue-tracker-sync

## ADDED Requirements

### Requirement: An imported issue lands in the case status its tracker state maps onto

The issue-tracker sync SHALL set a case's status from `inboundStatusMap` when
it creates the case, and on a later sync only when the issue's state or its
mapped label changed. It SHALL leave the status alone when the map names none.

#### Scenario: An issue is imported onto the package's fields

- **GIVEN** a sync configuration for a repository with `labelCaseTypes` onto the `conduction-issues` case types and an `inboundStatusMap`
- **WHEN** the first poll backfills the repository
- **THEN** each issue becomes a case of the case type its labels map onto (Issue by default), in the status its label or state maps onto, with its reference in `externeSleutel`
- @e2e exclude backend sync with no screen of its own; covered by InboundIssueSync unit tests

#### Scenario: A second run updates instead of duplicating

- **GIVEN** an issue that was imported before
- **WHEN** the import runs again
- **THEN** the existing case is updated, matched on `externeSleutel`, and no second case is made
- **AND** a status a handler set in dossiq is kept while the issue's state and labels are unchanged
- @e2e exclude backend sync with no screen of its own; covered by InboundIssueSync unit tests
