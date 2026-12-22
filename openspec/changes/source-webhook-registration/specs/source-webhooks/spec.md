## ADDED Requirements

### Requirement: A source registers its webhook at the provider from configuration (REQ-SWH-001)

A source MAY carry `configuration.webhook` with `flow` (the flow whose webhook trigger address is
registered), `variables`, `secret` (a credential reference sent as `{{ secret }}`),
`registration` (`create`, `read`, `refresh`, `delete` requests whose text values are templates,
`idPath`, `idPattern`, `perEvent`, `secretFrom` and `fingerprint`) and `state`. The node
`integriq.source-webhook-ensure` and the endpoint `POST /api/sources/{id}/webhook` MUST create the
registration when none exists, keep it when the fingerprint is unchanged, refresh a kept one when
`refresh.when` holds on its `read` answer, delete and recreate it when the fingerprint changed, and
delete it when the source or the flow is disabled, the run is a dry run (nothing is sent then) or
the caller switches it off. A removal the provider refuses MUST keep its id for the next pass; a
404 counts as removed. A secret returned by the provider MUST be written into the named broker
credential (one value, or a JSON object of secrets by event) and MUST NOT appear in the source, the
state, the call log or a flow run. `configuration.webhook` MUST NOT be merged into the source's
requests. Only a flow OpenRegister's catalogue reports as not existing counts as absent: when the
catalogue cannot be resolved or fails, the pass MUST answer `flow-unreadable` with the error, log
it, and MUST NOT remove or register anything, so a broken lookup never removes a live registration.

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

#### Scenario: An unreadable flow catalogue changes nothing
@e2e exclude covered by PHPUnit (WebhookRegistrationTest, SourceWebhookEnsureNodeTest)
- **GIVEN** a registered webhook and an OpenRegister whose flow catalogue cannot be resolved
- **WHEN** the ensure step runs
- **THEN** it answers `flow-unreadable` with the error, the error is logged, no request is sent to the provider and the stored state is unchanged
