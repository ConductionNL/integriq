# Tasks: connectors-hr-learner-profiles

Kind: config. Size S. Half of learniq `compliance-assign-from-hr-roles` (row learniq `comp-assign-from-hr-roles`, integriq#3889).

### Task 1: The humaniq and AFAS sets onto learniq's LearnerProfile
- **spec_ref**: `openspec/changes/connectors-hr-learner-profiles/specs/hr-learner-profile-feed/spec.md#requirement-the-hr-system-writes-a-persons-department-job-title-and-manager-onto-their-learniq-profile-req-hlp-001`
- **files**: `lib/Settings/register.d/hr-learner-profiles.json`
- **acceptance_criteria**:
  - GIVEN a person with a profile WHEN mapped THEN the mapped id is that profile's and the HR fields come from the feed
  - GIVEN a new hire WHEN mapped THEN no id, the default tenant and role `learner`
  - GIVEN a record without a Nextcloud user WHEN the synchronization runs THEN its condition skips it
- [x] Implement
  - `lib/Settings/register.d/hr-learner-profiles.json`: the dormant source `afas-profit-hr`, the mappings `humaniq-person-to-learniq-profile` and `afas-employee-to-learniq-profile` (the profile found by `ncUserId` through `lookup()`; its id, tenant and roles kept; `learner` and learniq's default tenant for a new profile; empty HR values left out), and the incremental synchronizations `hr-humaniq-to-learniq-profiles` (over the existing `humaniq-learning-people` source) and `hr-afas-to-learniq-profiles`, each skipping a record without a Nextcloud user.
- [x] Test (PHPUnit through the real MappingService and lookup over recorded feeds)
  - `tests/Unit/Settings/HrLearnerProfilesSetTest.php` over `tests/fixtures/hr-learner-profile/`: j.devries's existing profile updated with its id, tenant and roles kept; a person without a profile and an AFAS new hire as new learner profiles; every mapped profile validated against learniq's LearnerProfile fields (`learner-profile.schema.json`, copied from learniq development); the conditions skipping a record without a Nextcloud user. The recorded feeds follow humaniq's people feed and an AFAS GetConnector answer; they are not captured from a live tenant.

### Task 2: Dormant, brokered, allowlisted
- **spec_ref**: `openspec/changes/connectors-hr-learner-profiles/specs/hr-learner-profile-feed/spec.md#requirement-the-hr-templates-ship-dormant-and-need-the-lookup-allowlist-req-hlp-003`
- [x] Implement
  - `afas-profit-hr` ships disabled with an empty location and its token as `credentialRef` `afas-profit-hr-token`; the humaniq synchronization reads the already disabled `humaniq-learning-people`.
- [x] Test (PHPUnit on the fragment and on a lookup without the allowlist)
  - `HrLearnerProfilesSetTest::testTheAfasSourceIsDormantAndBrokered`, `::testWithoutTheAllowlistTheMappingRefuses`.

### Task 3: Live with learniq
- [ ] One run on a dev instance with learniq: the humaniq synchronization writes a profile into a department in scope and learniq's enrolment appears (learniq task 6.2).
