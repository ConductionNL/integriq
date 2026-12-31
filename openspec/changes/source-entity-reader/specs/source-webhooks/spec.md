## ADDED Requirements

### Requirement: A flow reads a source's state through the entity reader (REQ-SWH-002)

Integriq MUST register a reader for the entity type `integriq.source` on OpenRegister's
`RegisterFlowEntityReadersEvent`. Given a source's uuid or slug, the reader MUST answer `uuid`,
`slug`, `name`, `type`, `isEnabled`, `status`, `lastCall`, `lastSync`, `circuitBreaker`
(`state`, `openedAt`) and `webhook` (`configured`, `registered`, `ids`, `flow`), and null for a
reference that names no source. `webhook.registered` MUST be true exactly when the stored state
holds at least one provider id. The answer MUST NOT contain a password, API key, secret, JWT,
token, credential reference, header, request configuration or the webhook fingerprint.

#### Scenario: A registered webhook reads as registered
@e2e exclude covered by PHPUnit
- **GIVEN** a source whose `configuration.webhook.state.ids` holds one id
- **WHEN** a flow reads `integriq.source` with the source's slug
- **THEN** `webhook.registered` is true and `webhook.ids` holds that id

#### Scenario: No secret leaves the reader
@e2e exclude covered by PHPUnit
- **GIVEN** a source with an API key, a webhook secret reference and a fingerprint
- **WHEN** the reader answers for it
- **THEN** none of them appears anywhere in the answer
