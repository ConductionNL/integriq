## ADDED Requirements

### Requirement: A consumer without a usable user is named to the administrator (REQ-009)

Integriq SHALL name, in the administration overview, every consumer (register `integriq`, schema `consumer`) that has no Nextcloud user, an unknown user or a disabled user. A credentialed call acts as its consumer's user (REQ-006); a consumer without one reads OpenRegister as nobody, and reads nothing once OpenRegister requires a signed-in caller for a schema without its own rule (openregister change `rbac-default-authenticated`). The check SHALL warn, never refuse a call.

#### Scenario: Every consumer has an enabled user
- GIVEN the consumer "Zaaksysteem" acts as the enabled user "zs-bot"
- WHEN the administrator opens the administration overview
- THEN the check "Integriq: API consumers" passes
- @e2e exclude a setup check has no integriq page; asserted on ConsumerUserCheck in PHPUnit

#### Scenario: A consumer without a usable user is named
- GIVEN a consumer "Zonder" with no user and a consumer "Uit" whose user is disabled
- WHEN the administrator opens the administration overview
- THEN the check warns, naming "Zonder" and "Uit", and says to link an enabled user to each
- @e2e exclude a setup check has no integriq page; asserted on ConsumerUserCheck in PHPUnit

#### Scenario: OpenRegister cannot be asked
- GIVEN the consumers cannot be read
- WHEN the check runs
- THEN it warns that the consumers could not be read, never passes
- @e2e exclude a setup check has no integriq page; asserted on ConsumerUserCheck in PHPUnit
