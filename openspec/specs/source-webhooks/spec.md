# source-webhooks Specification

## Purpose
How a source registers, signs and receives the webhooks a provider sends, configured on the source instead of in provider-named code.

## Requirements

### Requirement: A source registers its webhook at the provider from configuration (REQ-SWH-001)

A source MAY carry `configuration.webhook` with `flow` (the flow whose webhook trigger address is
registered), `variables`, `secret` (a credential reference sent as `{{ secret }}`),
`registration` (`create`, `read`, `refresh`, `delete` requests whose text values are templates,
`idPath`, `idPattern`, `perEvent`, `secretFrom` and `fingerprint`) and `state`. The node
`integriq.source-webhook-ensure` and the endpoint `POST /api/sources/{id}/webhook` MUST create the
registration when none exists, keep it when the fingerprint is unchanged, refresh a kept one when
`refresh.when` holds on its `read` answer, delete and recreate it when the fingerprint changed, and
delete it when the source or the flow is disabled, the run is a dry run (nothing is sent then) or
the caller switches it off. A flow catalogue that cannot be read (for example a catalogue service
that does not resolve) MUST NOT count as a missing flow: the pass MUST answer `flow-unreadable`
with a secret-free error, log the cause, send nothing and leave the stored registration and its
state unchanged. A removal the provider refuses MUST keep its id for the next pass; a
404 counts as removed. A secret returned by the provider MUST be written into the named broker
credential (one value, or a JSON object of secrets by event) and MUST NOT appear in the source, the
state, the call log or a flow run. `configuration.webhook` MUST NOT be merged into the source's
requests.

#### Scenario: A changed project list re-registers the webhook
@e2e exclude covered by PHPUnit with a fake call engine
- **GIVEN** a registered webhook whose create request filters on the project list
- **WHEN** a project is added and the ensure step runs
- **THEN** the old registration is deleted, a new one is created and the state holds the new id and fingerprint

#### Scenario: Per-event secrets go to the broker
@e2e exclude covered by PHPUnit
- **GIVEN** a provider that answers each subscription with a `sharedSecret`
- **WHEN** the ensure step registers three events
- **THEN** the credential holds a JSON object of three secrets and the source state holds only the three ids

#### Scenario: Switching the flow off removes the webhook
@e2e exclude covered by PHPUnit
- **GIVEN** a registered webhook
- **WHEN** its flow is disabled and the ensure step runs
- **THEN** the registration is deleted at the provider and the state holds no id

#### Scenario: An unreadable flow catalogue leaves the registration alone
@e2e exclude covered by PHPUnit
- **GIVEN** a registered webhook whose flow is looked up in OpenRegister's flow catalogue
- **WHEN** the catalogue cannot be resolved and the ensure step runs
- **THEN** the outcome is `flow-unreadable` with an error, the cause is logged, no request is sent and the state still holds the id and fingerprint
