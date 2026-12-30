## ADDED Requirements

### Requirement: A refused page token resumes the read by date (REQ-SPP-010)

A body-token read whose token the source refuses with 400 SHALL continue from the highest `cursorField` value it has read, without failing the run.

#### Scenario: An expired token resumes by date
- **GIVEN** a body-token read whose next page the source refuses with 400
- **AND** the pages before it carried `cursorField` values
- **WHEN** the next page is read
- **THEN** the read asks for a first page whose window starts at the highest value read (minus `cursorOverlap`), without the token, and continues from its answer

#### Scenario: Nothing to resume from still fails
- **GIVEN** a source that declares no `cursorField`, or a 400 answer to any other page
- **WHEN** the page fails
- **THEN** the read fails with the status, as before
