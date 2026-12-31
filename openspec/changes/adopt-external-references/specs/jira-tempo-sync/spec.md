# Delta: jira-tempo-sync

## ADDED Requirements

### Requirement: Existing core objects hand their external references to their contracts

`occ integriq:contracts:adopt-external-refs` MUST run, in one command, the migrations that move the external references core objects carried before the packages stopped writing them onto those objects' contracts: the Jira ids and the GitHub ids on dossiq cases, and the Tempo worklog id (`sourceRef`) on humaniq time entries. For a time entry it MUST put the worklog id on the `tempo-worklogs` contract that targets the entry (as `originKey` where the contract holds none), create that contract when there is none (origin the worklog id, target the entry), and save the entry silently without `sourceRef`, changing nothing else. It MUST print per schema how many objects it changes and how many had no contract, and exit non-zero when an object failed. With `--dry-run` it MUST only count.

#### Scenario: Existing data is cleaned
@e2e exclude an occ command with no screen; asserted by phpunit:OCA\Integriq\Tests\Unit\Command\ContractIds\TimeEntryTempoRefsMigrationTest::testAnApplyMovesTheWorklogIdAndASecondRunChangesNothing and OCA\Integriq\Tests\Unit\Command\AdoptExternalRefsTest::testARealRunAppliesAndFailsOnAFailedObject
- **GIVEN** cases and time entries written before #5298, #5299 and #5300
- **WHEN** `occ integriq:contracts:adopt-external-refs` runs
- **THEN** their external-reference fields are empty, every one has a contract with `originKey` (and for a case `originUrl`) filled from the old fields, and nothing else changed

#### Scenario: A dry run counts first
@e2e exclude an occ command with no screen; asserted by phpunit:OCA\Integriq\Tests\Unit\Command\AdoptExternalRefsTest::testADryRunCountsPerSchemaAndWritesNothing and OCA\Integriq\Tests\Unit\Command\ContractIds\TimeEntryTempoRefsMigrationTest::testADryRunOnlyCounts
- **GIVEN** the command with `--dry-run`
- **WHEN** it runs
- **THEN** it prints per schema how many objects it would change and how many lack a contract, and writes nothing

#### Scenario: A second run changes nothing
@e2e exclude an occ command with no screen; asserted by phpunit:OCA\Integriq\Tests\Unit\Command\ContractIds\TimeEntryTempoRefsMigrationTest::testAnApplyMovesTheWorklogIdAndASecondRunChangesNothing
- **GIVEN** the command has run once
- **WHEN** it runs again
- **THEN** it reports zero changes
