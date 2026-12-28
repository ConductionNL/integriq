# sync-service-account: delta for sync-service-account

## ADDED Requirements

### Requirement: Integriq provides its sync service account

On install and on every upgrade or repair, integriq MUST ensure that the group `integriq-sync` and
the enabled user `integriq-sync` exist, and that the user is a member of `integriq-sync` and of
OpenRegister's service-account group (`delegation_service_account_group`, default `service`). A
user it creates MUST get a random password that is never stored, printed or logged. A user that
already exists MUST NOT be changed apart from gaining a missing group membership. Integriq MUST NOT
write any flow's `runAs`.

#### Scenario: A fresh install creates the account

- @e2e exclude covered by `tests/Unit/Repair/EnsureSyncServiceAccountTest.php::testAMissingAccountIsCreatedAndEnrolled` (phpunit); a repair step has no screen

- GIVEN no user and no group `integriq-sync`
- WHEN integriq is installed or upgraded
- THEN the group `integriq-sync` exists
- AND the enabled user `integriq-sync` exists, with a random password
- AND the user is a member of `integriq-sync` and of OpenRegister's service-account group
- AND no repair output or log line holds the password

#### Scenario: An existing account is left as it is

- @e2e exclude covered by `tests/Unit/Repair/EnsureSyncServiceAccountTest.php::testAnExistingAccountInBothGroupsIsANoOp` and `::testAnExistingAccountOnlyGainsAMissingGroup` (phpunit)

- GIVEN the user `integriq-sync` already exists, enabled, in the groups `service` and `integriq-sync`
- WHEN the repair step runs again
- THEN nothing is created or changed
- AND an existing account that lacks one of the two groups gains only that membership

#### Scenario: The shipped settings name the account as the unassigned owner

- @e2e exclude covered by `tests/Unit/Configuration/JiraCaseOwnerTest.php` and `GitHubIssueCompleteCaseTest.php` (phpunit, the package defaults)

- GIVEN the `jira-tempo-settings` and `github-issues-settings` mappings of the packages
- WHEN an organisation imports a package without an overlay
- THEN `unassignedOwner` is `integriq-sync`
- AND an overlay that sets another account keeps that account

#### Scenario: The flows' runAs stays an administrator's choice

- @e2e exclude the step has no flow dependency to observe; checked in review

- GIVEN a flow trigger with an empty or a configured `runAs`
- WHEN integriq installs or upgrades
- THEN integriq leaves `runAs` as it is
