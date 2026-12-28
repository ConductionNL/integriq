# synchronization-engine (delta)

## ADDED Requirements

### Requirement: A synchronization follows a next-page cursor from a response header

A synchronization whose source configuration names `cursorHeader` and `cursorParameter` SHALL send
the cursor header's value of each page as that query parameter on the next request, SHALL stop
when the `hasMoreHeader` header is false or absent, and SHALL resume a stopped run from the last
cursor it read.

#### Scenario: A synchronization reads the next page from a response header

- **GIVEN** a synchronization whose `sourceConfig` names a cursor header (for example `cursorHeader: X-Next-Cursor`) and a query parameter to send it in (`cursorParameter: cursor`)
- **WHEN** a page answers with that header and a has-more signal (`X-Has-More: true`)
- **THEN** the next request sends the header's value as that query parameter, and reading stops when the has-more header is false or absent

#### Scenario: The cursor is resumed after a run that stopped early

- **GIVEN** a run that stopped at `maxPages` or a JSONL batch limit
- **WHEN** the synchronization runs again
- **THEN** it starts from the last cursor it read, not from the first page

#### Scenario: The OpenBesluitvorming meeting and motion synchronizations page through the export

- **GIVEN** the decidesk RIS import bundle's OpenBesluitvorming export synchronizations
- **WHEN** they carry the cursor header settings
- **THEN** a run reads every page of a council's meetings or motions
