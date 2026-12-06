## ADDED Requirements

### Requirement: A public endpoint on a schema without a read rule is named to the administrator (REQ-011)

Integriq SHALL name, in the administration overview, every endpoint published with `isPublic: true` and `targetType: register/schema` whose target schema has no authorization of its own and whose register names no `read` rule either (or whose schema's authorization names no `read`). Callers without a credential read such a schema under OpenRegister's default, and read nothing once OpenRegister requires a signed-in caller for a schema without its own rule (openregister change `rbac-default-authenticated`). The check SHALL warn, never refuse a call, and SHALL NOT mark any schema itself: marking a schema public is the operator's decision.

#### Scenario: Every public endpoint serves a schema with a read rule
- GIVEN the public endpoint "Raadsinformatie" serves a schema with `read: ["public"]`, and "ORI" serves a schema without a rule in a register with `read: ["authenticated", "public"]`
- WHEN the administrator opens the administration overview
- THEN the check "Integriq: public endpoints" passes
- @e2e exclude a setup check has no integriq page; asserted on PublicEndpointSchemaCheck in PHPUnit

#### Scenario: A public endpoint on a schema without a read rule is named
- GIVEN the public endpoint "Open" serves a schema without authorization in a register without authorization
- WHEN the administrator opens the administration overview
- THEN the check warns, naming "Open", and says to give the schema or its register a read rule for the group public
- @e2e exclude a setup check has no integriq page; asserted on PublicEndpointSchemaCheck in PHPUnit

#### Scenario: OpenRegister cannot be asked
- GIVEN the endpoints cannot be read
- WHEN the check runs
- THEN it warns that the endpoints could not be read, never passes
- @e2e exclude a setup check has no integriq page; asserted on PublicEndpointSchemaCheck in PHPUnit
