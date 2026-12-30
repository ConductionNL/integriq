# Delta: jira-tempo-sync

## ADDED Requirements

### Requirement: The write-back keeps the worklog's work attributes (REQ-JTS-070)

Before `tempo-worklog-outbound` updates a Tempo worklog, it MUST read that worklog from Tempo. The PUT MUST send every work attribute the worklog carries, including attributes integriq has no setting for. It MUST change only the `settings.tempo.wbsoAttribute` attribute, when the entry's `wbso` differs from what Tempo's value means, and the `settings.tempo.accountAttribute` attribute, when the entry has an `allocationKey`. When Tempo cannot read the worklog, the flow MUST NOT send the PUT, and it MUST note and mark the refusal as for a refused update. A create MUST send the WBSO attribute for an entry marked WBSO, and the account attribute for an entry with an `allocationKey`.

#### Scenario: An edit keeps the WBSO and account attributes
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a Tempo worklog with the WBSO attribute and the account attribute, and its time entry in humaniq
- **WHEN** the entry's hours or description are edited on cloud and `tempo-worklog-outbound` runs
- **THEN** the PUT sends both attributes with the values Tempo holds

#### Scenario: A WBSO change on cloud is written
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a worklog marked WBSO in Tempo
- **WHEN** its entry's `wbso` is set to false on cloud
- **THEN** the PUT sends the WBSO attribute as `tempo.wbsoWrite.no`, the reverse sends `tempo.wbsoWrite.yes`, and the account attribute is unchanged

#### Scenario: An unknown attribute survives
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a worklog with an attribute that no integriq setting names
- **WHEN** its entry is edited on cloud
- **THEN** the PUT sends that attribute with its value unchanged

#### Scenario: A worklog Tempo cannot read is not written
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** an entry whose worklog Tempo answers with an error
- **WHEN** `tempo-worklog-outbound` runs
- **THEN** no PUT is sent, an internal note lands on the case, and the entry is marked in `writeRefusal`

#### Scenario: A create sends the entry's attributes
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a new time entry with `wbso` true and an `allocationKey`
- **WHEN** it is written to Tempo
- **THEN** the POST sends the WBSO attribute and the account attribute
