## ADDED Requirements

### Requirement: A declaration may withhold bodies and pass named headers (REQ-CONN-009)

A connection in `connections.json` MAY set `withholdBodies` (boolean) and `passHeaders` (a list of header names). `connections.schema.json` and `ConnectionDeclarationValidator` MUST accept both and MUST agree. `passHeaders` MUST refuse `Authorization`, `Proxy-Authorization`, `Cookie` and `Host`. The sync of REQ-CONN-001 MUST store both on the connection row.

#### Scenario: Keepiq's Passwork declaration is accepted
@e2e exclude a static declaration with no screen of its own; covered by the validator PHPUnit
- **GIVEN** a declaration with key `passwork`, `withholdBodies: true` and `passHeaders: ["X-Master-Key-Hash"]`
- **WHEN** integriq syncs it
- **THEN** the connection row holds both values

#### Scenario: A credential header cannot be passed
@e2e exclude a static declaration with no screen of its own; covered by the validator PHPUnit
- **GIVEN** a declaration with `passHeaders: ["Authorization"]`
- **WHEN** integriq syncs it
- **THEN** the validator refuses the file, naming the connection and the header

### Requirement: A connection call honours its declaration (REQ-CONN-010)

`ConnectionCallRequestedEvent` MUST take optional `headers`. The listener MUST forward only the headers the connection lists in `passHeaders`, and MUST drop the rest without failing the call. A call on a connection declared with `withholdBodies` MUST run with `withholdBodies`, whatever the caller passed. The health probe MUST do the same on such a connection.

#### Scenario: Only the listed header reaches the source
@e2e exclude an event between apps with no browser surface; covered by the listener PHPUnit
- **GIVEN** connection `keepiq/passwork` with `passHeaders: ["X-Master-Key-Hash"]`
- **WHEN** Keepiq sends a call with `X-Master-Key-Hash` and `Authorization`
- **THEN** the source receives `X-Master-Key-Hash` and the source's own `Authorization`, not the one Keepiq sent

#### Scenario: A withheld connection keeps no body
@e2e exclude an event between apps with no browser surface; covered by the listener PHPUnit
- **GIVEN** connection `keepiq/passwork` declared with `withholdBodies`
- **WHEN** Keepiq sends a call without the option and the source answers 200
- **THEN** the call log record holds the method, the URL without query and the status, and no body or header
- **AND** Keepiq receives the full answer
