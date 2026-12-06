## ADDED Requirements

### Requirement: Run on a register/schema synchronization pushes the ready objects (REQ-RSR-001)

Running a `register/schema` synchronization without an object SHALL send every object of
that register and schema through the intern-to-extern path a save uses, under one run log.
An object whose conditions do not hold SHALL be skipped, never withdrawn.

#### Scenario: an object saved before the synchronization existed goes out on Run

- **GIVEN** a `register/schema` synchronization whose conditions require `deliveryStatus = ready_for_writeback`
- **AND** an object in that state saved before the synchronization was created
- **WHEN** the synchronization is run
- **THEN** the object SHALL be pushed to the target
- **AND** the run log SHALL count it as pushed

#### Scenario: a delivered object is left alone

- **GIVEN** the same synchronization with `targetConfig.deleteWhenConditionsFail: true`
- **AND** an object in `written_back` whose contract names a target id
- **WHEN** the synchronization is run
- **THEN** the object SHALL be skipped
- **AND** nothing SHALL be deleted at the target
