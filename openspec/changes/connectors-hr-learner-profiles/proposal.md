---
kind: config
depends_on: []
---

# Proposal: connectors-hr-learner-profiles

## Summary

learniq assigns mandatory training from a person's department, roles, manager and job title, and reacts whenever its `LearnerProfile` is written (learniq `compliance-assign-from-hr-roles`). Nothing writes those fields from the HR system yet. This change ships two dormant integriq sets that do: humaniq's people feed and an AFAS Profit GetConnector, each mapped onto learniq's `LearnerProfile`, matched on the person's Nextcloud user.

## Why

- learniq row `comp-assign-from-hr-roles`, "Assign mandatory training automatically from job and role data in the HR system". learniq built its half (the profile fields, the ownership guard, the re-assignment on a profile change, the live check of 25 Nov 2026) and waits on this one for its task 6.2.
- Asked in ConductionNL/integriq#3889: AFAS and humaniq source templates writing `department`, `roles`, `managerId`, `jobTitle`, `hrSource` and `hrSyncedAt` onto `learniq/learner-profile` through the objects API, matched on `ncUserId`.

## What integriq already has

- The dormant source `humaniq-learning-people` (`lib/Settings/register.d/studytube-lms-source.json`, connectors-hr-data-exchange D3): humaniq's `GET /api/learning/people?modifiedSince=` answering `id`, `nextcloudUserId`, `orgUnit`, `role`, `managerUserIds`, `modified` per active employee.
- Incremental pulls on a cursor (`synchronization-engine` REQ-016), writes into another app's register (REQ-004), and `lookup()` in a mapping over an administered allowlist (mapping-formats-and-lookups REQ-MFL-004).
- A mapped `id` names the target object of a first write (`SynchronizationService::saveTargetObject`), so a lookup of the existing profile updates it instead of creating a second one.
- No AFAS source.

## What this change builds

1. `lib/Settings/register.d/hr-learner-profiles.json`: the dormant source `afas-profit-hr` (AFAS Profit REST, `AfasToken` by broker reference), the mappings `humaniq-person-to-learniq-profile` and `afas-employee-to-learniq-profile`, and the synchronizations `hr-humaniq-to-learniq-profiles` and `hr-afas-to-learniq-profiles`, both incremental and off.
2. PHPUnit over recorded feeds, through the real MappingService and lookup.

## Out of scope

- Which HR job titles or departments a regulation covers: learniq's `Regulation.audienceJobTitles` and `audienceDepartments`.
- Mapping an HR job onto learniq's own roles. learniq's `roles` is a fixed list (learner, instructor, manager, ...) that no HR system holds, so the feed keeps the roles a profile already has and gives a new profile `learner`.
- Other HR systems (Visma Raet Youforce, Nmbrs, HR2day). Each is one more source and mapping.

## Impact

- New: one register fragment, its test and fixtures; one catalogue category entry in `CatalogRegistryService`.
- An administrator adds `learniq/learner-profile` to the mapping lookup allowlist before enabling a synchronization.

## Cross-project dependencies

- learniq `compliance-assign-from-hr-roles` (built on learniq development): the HR fields, `HrFieldOwnershipGuard` (a write without a user session passes) and `ProfileScopeChangeHandler`.
- humaniq `talent-training-and-lms` REQ-TRN-002: the people feed.

## Risks

- A person without a Nextcloud user in the feed has no profile to land on: the synchronizations skip them by condition.
- An AFAS GetConnector is defined per customer. The template names the fields it expects; the administrator builds the connector to match or edits the mapping.
