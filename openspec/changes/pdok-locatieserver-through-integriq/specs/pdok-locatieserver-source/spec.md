## ADDED Requirements

### Requirement: Integriq carries the PDOK Locatieserver as a source

Integriq SHALL seed a source with the slug `pdok-locatieserver` that points at the PDOK Locatieserver v3_1, needs no credential and is enabled, so an app reads the Locatieserver through integriq's CallService.

#### Scenario: An address search goes through integriq

- **GIVEN** a handler searching an address for a case location
- **WHEN** the search runs
- **THEN** the PDOK Locatieserver is reached through the integriq source `pdok-locatieserver`
