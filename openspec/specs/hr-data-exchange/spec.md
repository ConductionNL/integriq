---
status: implemented
---

# hr-data-exchange Specification

## Purpose
integriq carries a ready payroll handoff from humaniq to the payroll bureau (Loket.nl, Nmbrs or an
SFTP drop) and reads its payslips back, and keeps a learning platform (Studytube) in step with who
works where, reading finished trainings back as training records.
Archived from change `connectors-hr-data-exchange` (2026-11-28).

## Requirements
### Requirement: A ready payroll handoff reaches the bureau and its payslips come back (REQ-HRX-001)

A humaniq `PayrollHandoff` that reaches `klaargezet` MUST be delivered once to the bureau linked to its administration, in that bureau's format, and on success MUST be moved to `verzonden` with the delivery reference and time. The bureau's payslips MUST be written into humaniq's register as `Payslip` objects carrying the handoff id, keyed on the bureau's payslip id, after which the handoff MUST be moved to `ontvangen`.

#### Scenario: September's mutations go to Loket.nl
- GIVEN HR set the September 2026 handoff of Adviesbureau Kade B.V. to `klaargezet` with three mutations
- WHEN the push runs against the linked Loket.nl source
- THEN the three mutations are delivered once and the handoff reads `verzonden` with Loket.nl's reference
- @e2e exclude a scheduled push to a bureau source with no screen of its own; covered by `tests/Unit/Settings/PayrollHandoffExchangeSetTest.php::testEachPushSendsAReadyHandoffAndWritesVerzondenBack` (phpunit: only a `klaargezet` handoff is sent, so it is not delivered again, and success writes `verzonden`, the delivery reference and the time back), `tests/Unit/Service/Synchronization/RelatedObjectEmbedderTest.php` and `tests/Unit/Service/SynchronizationPayrollExchangeTest.php::testThePushEmbedsTheDeclaredRelations` (phpunit: the push carries the handoff's mutations). The call to Loket.nl itself is not run; the push is checked against its seeded configuration

#### Scenario: the bureau's payslips come back by SFTP
- GIVEN a `verzonden` handoff and the bureau's return file with two payslips in the SFTP drop
- WHEN the pickup runs
- THEN two `Payslip` objects with the handoff id exist in humaniq and the handoff reads `ontvangen`
- @e2e exclude a scheduled pickup from an SFTP drop with no screen of its own; covered by `tests/Unit/Settings/PayrollHandoffExchangeSetTest.php::testTheReturnFileBecomesTwoPayslipsOfTheHandoff` (phpunit: the return file with two payslips becomes two `Payslip` objects carrying the handoff id) and `::testThePickupMovesTheHandoffToOntvangen` (phpunit: after both payslips are written the `verzonden` handoff reads `ontvangen`)

#### Scenario: the bureau templates ship dormant
- GIVEN a fresh install
- WHEN the seed configuration is imported
- THEN templates for the Loket.nl API, the Nmbrs API and an SFTP file drop exist, disabled, each naming its credential by broker reference and holding no secret value
- @e2e exclude covered by `tests/Unit/Settings/PayrollBureauSetsTest.php::testTheSourceIsDormantAndHoldsNoSecret` (phpunit); the three bureau sources are seeded disabled, and where a client secret is present it is a broker reference by credential name, never a value (the SFTP drop carries no credential; the administrator brokers one when setting it up)

### Requirement: A learning platform learns who works where, and finished trainings come back (REQ-HRX-002)

Integriq MUST ship a dormant Studytube template. It MUST push the changes in humaniq's people feed to the platform, read through an integration account whose credential the broker holds, and MUST write each completed course back as one `TrainingRecord` with status `gevolgd`, source `lms` and the platform's completion id, never twice for the same completion.

#### Scenario: a BHV refresher is finished in Studytube
- GIVEN an employee who completed "BHV herhaling" in Studytube
- WHEN the completions pull runs twice
- THEN one `TrainingRecord` for that employee exists with status `gevolgd` and source `lms`
- @e2e exclude covered by `tests/Unit/Settings/StudytubeLmsSetTest.php::testARepeatPullOfTheSameCompletionKeepsOneRecord` (phpunit); two pulls of the same BHV herhaling completion carry the same origin id (idPosition id) and map to the identical record, so one TrainingRecord exists; testTheBhvRefresherIsAFollowedTrainingFromTheLms pins its status gevolgd and source lms
