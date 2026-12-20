# hr-learner-profile-feed Specification

## Purpose

Integriq's HR feeds (humaniq's people feed and an AFAS Profit GetConnector) write a person's department, job title and manager onto their learniq LearnerProfile, so learniq can assign mandatory training from HR data (connectors-hr-learner-profiles).

## Requirements


### Requirement: The HR system writes a person's department, job title and manager onto their learniq profile (REQ-HLP-001)

Integriq MUST ship dormant synchronizations from humaniq's people feed and from an AFAS Profit GetConnector to learniq's `LearnerProfile`. Each MUST match the person on their Nextcloud user (`ncUserId`), update the profile that user already has instead of creating a second one, write `department`, `jobTitle` and `managerId` from the HR record, and set `hrSource` to the HR system and `hrSyncedAt` to the time of the write. A field the HR record leaves empty MUST NOT be cleared, and a record without a Nextcloud user MUST be skipped.

#### Scenario: a humaniq employee changes department
- GIVEN a learniq profile for `j.devries` without HR fields, and humaniq's feed listing `j.devries` in `Operations/Infra` as `Monteur` under `m.bakker`
- WHEN the humaniq synchronization runs
- THEN the same profile reads department `Operations/Infra`, job title `Monteur`, manager `m.bakker`, HR source `humaniq` and an HR sync time
- @e2e exclude covered by `tests/Unit/Settings/HrLearnerProfilesSetTest.php::testAHumaniqEmployeeUpdatesTheProfileHeAlreadyHas` (phpunit); the mapped profile keeps its id and reads department Operations/Infra, job title Monteur, manager m.bakker, hrSource humaniq and an hrSyncedAt

#### Scenario: a new hire from AFAS gets a profile
- GIVEN no learniq profile for `s.yilmaz`, and the AFAS GetConnector listing `s.yilmaz` in `Kantoor` as `Planner`
- WHEN the AFAS synchronization runs
- THEN a profile for `s.yilmaz` is written in learniq's default tenant with role `learner`, department `Kantoor`, job title `Planner` and HR source `afas`
- @e2e exclude covered by `tests/Unit/Settings/HrLearnerProfilesSetTest.php::testANewHireFromAfasGetsAProfile` (phpunit); backend behaviour with no browser surface

#### Scenario: the feed holds someone without a Nextcloud user
- GIVEN a humaniq employee without `nextcloudUserId`
- WHEN the humaniq synchronization runs
- THEN nothing is written for that employee
- @e2e exclude covered by `tests/Unit/Settings/HrLearnerProfilesSetTest.php::testARecordWithoutANextcloudUserIsSkipped` (phpunit); the synchronization condition refuses the record without a Nextcloud user in both feeds, so nothing is written

### Requirement: The HR feed keeps learniq's own roles (REQ-HLP-002)

The HR feed MUST NOT replace the learniq roles of an existing profile, since no HR system holds learniq's role list; a profile the feed creates MUST get the role `learner`.

#### Scenario: a teacher's roles survive the feed
- GIVEN a learniq profile for `j.devries` with roles `learner` and `instructor`
- WHEN the humaniq synchronization writes his department
- THEN the profile still has roles `learner` and `instructor`
- @e2e exclude covered by `tests/Unit/Settings/HrLearnerProfilesSetTest.php::testAHumaniqEmployeeUpdatesTheProfileHeAlreadyHas` (phpunit); the mapped profile still carries roles learner and instructor

### Requirement: The HR templates ship dormant and need the lookup allowlist (REQ-HLP-003)

The AFAS source MUST ship disabled, so neither synchronization runs before an administrator enables its source (humaniq's people feed source already ships disabled); the AFAS token MUST be named by credential broker reference with no secret value in the configuration, and a mapping run without `learniq/learner-profile` on the mapping lookup allowlist MUST refuse instead of writing a profile.

#### Scenario: a fresh install
- GIVEN a fresh integriq install
- WHEN the seed configuration is imported
- THEN `hr-humaniq-to-learniq-profiles` and `hr-afas-to-learniq-profiles` exist over the disabled sources `humaniq-learning-people` and `afas-profit-hr`, and the AFAS source holds only a broker reference
- @e2e exclude covered by `tests/Unit/Settings/HrLearnerProfilesSetTest.php::testTheAfasSourceIsDormantAndBrokered` (phpunit); both synchronizations name the two sources, both sources ship disabled and the AFAS token is only a broker credentialRef

#### Scenario: the allowlist is not set
- GIVEN `learniq/learner-profile` is not on the mapping lookup allowlist
- WHEN a humaniq person is mapped
- THEN the mapping refuses, naming the allowlist
- @e2e exclude covered by `tests/Unit/Settings/HrLearnerProfilesSetTest.php::testWithoutTheAllowlistTheMappingRefuses` (phpunit); without the allowlist the mapping throws naming the lookup allowlist

