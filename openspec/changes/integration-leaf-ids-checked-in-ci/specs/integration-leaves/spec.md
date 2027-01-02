## MODIFIED Requirements

### Requirement: The leaf surface is declared in the register and the manifest, and is exactly four leaves on two schemas (REQ-OCL-001)

Scenario "an invalid leaf id cannot ship" is replaced by the two scenarios below. The rest of the requirement is unchanged.

#### Scenario: an invalid leaf id cannot ship

- GIVEN a `configuration.linkedTypes` value in `lib/Settings/integriq_register.json` or a `register.d/` fragment naming a provider id that OpenRegister does not know
- WHEN the unit suite runs
- THEN a test fails naming the schema and the unknown id
- AND OpenRegister, were the id imported, would keep the known ids and drop only the unknown one with an import warning rather than fail the import
- @e2e exclude register content checked by PHPUnit: `tests/Unit/Settings/LeafDeclarationTest.php::testEveryDeclaredLeafIdIsOneOpenRegisterKnows` and `::testAnUnknownLeafIdIsReportedWithItsSchema`; no screen

#### Scenario: the shipped leaves pass

- GIVEN the register as shipped (`source` → files, deck, talk; `synchronization` → calendar)
- WHEN the same test runs
- THEN it passes
- @e2e exclude register content checked by PHPUnit: `tests/Unit/Settings/LeafDeclarationTest.php::testEveryDeclaredLeafIdIsOneOpenRegisterKnows`; no screen
