## ADDED Requirements

### Requirement: A source registers its webhook at the provider from configuration (REQ-SWH-001)

A source MAY carry `configuration.webhook` with `flow` (the flow whose hook URL is registered), `registration` (`create`, `read`, `refresh`, `delete` requests with Twig bodies, `idPath`, `perEvent`, `fingerprint` fields and `secretFrom`) and `state`. The node `integriq.source-webhook-ensure` MUST create the registration when none exists, keep it when the fingerprint is unchanged, delete and recreate it when the fingerprint changed, refresh it when the `refresh.when` condition holds, and delete it when the source or the flow is disabled. A secret returned by the provider MUST be written into the named broker credential and MUST NOT appear in the source, the state, a log or a flow run.

#### Scenario: A changed project list re-registers the webhook
@e2e exclude covered by PHPUnit with a fake call engine and the Newman webhook collection
- **GIVEN** a registered webhook whose fingerprint covers the project list
- **WHEN** a project is added and the ensure step runs
- **THEN** the old registration is deleted, a new one is created and the state holds the new id and fingerprint

#### Scenario: Per-event secrets go to the broker
@e2e exclude covered by PHPUnit
- **GIVEN** a provider that answers each subscription with a `sharedSecret`
- **WHEN** the ensure step registers three events
- **THEN** the credential holds a JSON object of three secrets and the source state holds only the three ids

### Requirement: Inbound webhooks are verified by a signature profile (REQ-SWH-002)

A webhook that feeds a sync MUST arrive on an OpenRegister flow webhook trigger whose verification profile names the credential, algorithm, header, prefix, encoding, signed content, optional timestamp header and tolerance, and the secret selector. integriq MUST NOT verify provider signatures in its own code. The package MUST ship the profile for each provider as configuration.

#### Scenario: A forged delivery is refused
@e2e exclude covered by the Newman webhook collection
- **GIVEN** the Jira webhook flow with its profile
- **WHEN** a delivery arrives with a wrong `X-Hub-Signature`
- **THEN** the answer is 401 and no flow run starts
