# Tasks: connectors-course-marketplace

Kind: code. Size M. Row `learniq:cont-outside-provider-catalogue`. Depends on
`connectors-lti-platform-launch` for the launch route.

### Task 1: The shared mappings onto learniq
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-a-providers-catalogue-arrives-in-learniq-as-draft-courses-that-launch-through-lti-req-cmkt-001
- **files**: `lib/Settings/register.d/course-marketplace-connectors.json` (design D5: `configurations/` is read for the ZGW sets only), `lib/Twig/MappingRuntime.php` + `lib/Twig/MappingExtension.php` (`uuidFor()`, design D6), `tests/fixtures/course-marketplace/learniq-schemas.json`
- **acceptance_criteria**:
  - GIVEN one provider course fixture WHEN the three mappings run THEN a draft `Course`, an `lti` `Lesson` and a placement with the deployment id are produced and pass learniq's required fields
- [x] Implement
  - Three mappings per provider rather than one shared set: the three catalogue shapes differ, and a mapping reads one shape. They follow one template (design D6, D7). The deployment id is the install's own and ships empty; learniq refuses a placement without it.
- [x] Test (PHPUnit validating the mapped objects against learniq's schemas)
  - `tests/Unit/Settings/CourseMarketplaceSetsTest.php` runs the real MappingService over each provider's canned page and validates every object with Opis against learniq's Course, Lesson and LtiToolPlacement (copied from learniq development ac27f3f); `tests/Unit/Twig/MappingRuntimeUuidForTest.php` pins `uuidFor()`.

### Task 2: The Go1 set
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-a-providers-catalogue-arrives-in-learniq-as-draft-courses-that-launch-through-lti-req-cmkt-001
- **files**: `lib/Settings/register.d/course-marketplace-connectors.json` (the Go1 source, mappings and synchronizations), `tests/fixtures/course-marketplace/go1/`
- **acceptance_criteria**:
  - GIVEN Go1's published API documentation WHEN the set is written THEN its description cites the endpoints and auth it uses
  - GIVEN the mock catalogue WHEN the synchronization runs with one collection selected THEN only that collection's courses are written
- [x] Implement
  - The source cites `GET https://gateway.go1.com/learning-objects` (`type[]=course`, `limit` at most 50, `offset`, answer `total` + `hits`) and OAuth 2.0 client credentials at `https://auth.go1.com/oauth/token`. The selection is the synchronizations' `conditions`. A Go1 collection filter is not pinned: the published parameter for it was not confirmed, so a collection selection is a condition on the course until it is.
- [x] Test (`tests/e2e/course-marketplace.spec.ts` against the mock source)
  - 2026-11-25 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 43ba16d9): `tests/e2e/course-marketplace.spec.ts` 3/3 (each provider ships a source, three mappings and three synchronizations; the demo data carries one deployment per provider on its own tool; a run without its deployment stops before fetching and says what to set). Needs integriq#3983: before it, the example data went into duplicate schemas and the demo-dependent test skipped.
  - PHPUnit half: `CourseMarketplaceSetsTest`. The e2e run needs the mock source of Task 6 and a live instance.
  - `tests/e2e/course-marketplace.spec.ts` is written for what an instance shows without a provider catalogue: the three sets imported, one demo deployment per provider, and Task 4's refused run. The one-collection run still needs a mock catalogue the instance can reach.

### Task 3: The LinkedIn Learning set
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-an-administrator-imports-a-selection-not-the-whole-catalogue-req-cmkt-002
- **files**: `lib/Settings/register.d/course-marketplace-connectors.json` (the LinkedIn Learning source, mappings and synchronizations), `tests/fixtures/course-marketplace/linkedin-learning/`
- **acceptance_criteria**:
  - GIVEN a selection of language `nl` WHEN the synchronization runs against the fixture THEN only Dutch courses are written
- [x] Implement
  - The source cites `GET https://api.linkedin.com/v2/learningAssets?q=criteria&assetFilteringCriteria.assetTypes[0]=COURSE`, paged by `start`/`count`, and OAuth 2.0 client credentials at `https://www.linkedin.com/oauth/v2/accessToken`.
- [x] Test (PHPUnit on the set against the fixture)
  - `CourseMarketplaceSetsTest::testASelectionOfDutchAvgCoursesLetsOnlyThoseThrough` (all three providers) and `testASecondRunDerivesTheSameIdsAndDifferentCoursesDoNot`.

### Task 4: The Udemy Business set
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-a-providers-catalogue-arrives-in-learniq-as-draft-courses-that-launch-through-lti-req-cmkt-001
- **files**: `lib/Settings/register.d/course-marketplace-connectors.json` (the Udemy Business source, mappings and synchronizations), `tests/fixtures/course-marketplace/udemy-business/`
- **acceptance_criteria**:
  - GIVEN no `lti_deployment` WHEN the synchronization runs THEN nothing is written and the log names the missing deployment
- [x] Implement
  - The set is built: `GET https://<portal>.udemy.com/api-2.0/organizations/<portal-id>/courses/list/`, paged by `page`/`page_size`, HTTP Basic with the client id and secret.
  - The guard: every marketplace synchronization (all three providers, course, lesson and placement) declares `sourceConfig.requiredMappingValues`, naming the provider's placement mapping and its `openconnectorDeploymentId`. `RunPrerequisiteGuard` (`lib/Service/Synchronization/`) reads it in `synchronizeExternToIntern()` right after the source check: with the value empty the run stops before any fetch, the run log's message names the provider's `lti_deployment` and the mapping to set it in, and nothing is written. A synchronization that declares nothing runs as before. Tests: `RunPrerequisiteGuardTest` over the real fragment (nine synchronizations, with and without the deployment, a missing mapping, a malformed declaration) and `SynchronizationServiceRunPrerequisiteTest` (the real engine with the real guard over the seeded Udemy Business course synchronization: no provider call, no write, the saved log names the deployment; with it set, the run fetches).
- [x] Test (`tests/e2e/course-marketplace.spec.ts`)
  - 2026-11-25 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 43ba16d9): `tests/e2e/course-marketplace.spec.ts` 3/3 (each provider ships a source, three mappings and three synchronizations; the demo data carries one deployment per provider on its own tool; a run without its deployment stops before fetching and says what to set). Needs integriq#3983: before it, the example data went into duplicate schemas and the demo-dependent test skipped.
  - Written: the spec's third test runs the Udemy Business course synchronization through the run route without its deployment and asserts the log names `openconnectorDeploymentId`, the placement mapping and that nothing was fetched or written. Left: running it on an instance.

### Task 5: Retire withdrawn courses
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-a-withdrawn-course-is-retired-never-deleted-req-cmkt-003
- **files**: the three sets' deletion configuration, `lib/Service/SynchronizationService.php` only if REQ-010 cannot write a lifecycle value instead of deleting
- **acceptance_criteria**:
  - GIVEN a course missing from a complete fetch WHEN the run finishes THEN the course is `archived` and the placement `retired`, and neither is deleted
  - GIVEN an incomplete fetch WHEN the run finishes THEN nothing is retired
- [x] Implement
  - REQ-010 could not write a lifecycle value, so the engine gained one: `sourceConfig.disappearanceValues`, read by `DisappearanceApplier::valuesFrom()` (a malformed declaration is refused like an unknown policy) and written by `applyToObject()` under `markEnded` and `keepAndFlag`. Each set declares `archived` for the Course and `retired` for the Lesson and the placement.
- [x] Test (integration test on the synchronization with two fixtures)
  - `tests/Unit/Service/SynchronizationServiceRetireValuesTest.php` runs `deleteInvalidObjects()` with two contracts and one course gone: complete fetch archives it and deletes nothing, incomplete fetch writes nothing. `CourseMarketplaceSetsTest::testAWithdrawnCourseIsRetiredToAValueLearniqAccepts` validates each retired object against learniq's schema; `DisappearancePolicyTest` covers the values and their refusal.

### Task 6: Selection fields on the synchronization form and demo data
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-an-administrator-imports-a-selection-not-the-whole-catalogue-req-cmkt-002
- **files**: `src/views/Synchronization/SyncSelectionFields.vue`, `src/views/Synchronization/selectionConditions.js`, `src/modals/v2/SynchronizationEditorModal.vue`, `lib/Settings/register.d/course-marketplace-connectors.json` (`sourceConfig.selectionFields`), `lib/Settings/integriq_mock_register.json` (`lti_tool` and `lti_deployment` per provider), `l10n/en.json`, `l10n/nl.json`
- **acceptance_criteria**:
  - GIVEN a course marketplace synchronization WHEN the synchronization form opens THEN it shows collection, language and text filter fields, and what is filled there is saved as the synchronization's `conditions` (Ruben, 10 Dec 2026, decision 6)
  - GIVEN demo data WHEN an administrator opens the LTI deployments THEN one per provider is listed
- [x] Implement
  - Demo data half built: `integriq_mock_register.json` carries one `lti_tool` (pending, placeholder URLs) and one `lti_deployment` naming it per provider; each deployment's description names the placement mapping to put its uuid in. `tests/Unit/Settings/CourseMarketplaceDemoDeploymentsTest.php` checks one deployment per provider on its own tool and validates all six against integriq's real schemas.
  - Form half built (12 Dec 2026, lane integriq-c1, after Ruben's 10 Dec decision 6: the fields go on the synchronization form, `conditions` stay with the receiver). Each of the nine synchronizations declares `sourceConfig.selectionFields` (where collection, language and text sit on that provider's course; version 1.1.0). The synchronization editor's Conditions tab shows `SyncSelectionFields` for a synchronization that declares them; `selectionConditions.js` writes the filled fields as JsonLogic `conditions` entries beside the builder's own and reads them back out on the next edit, so nothing but `conditions` holds the selection. The collection paths (Go1 `tags`, LinkedIn Learning classifications, Udemy Business `categories`) come from the providers' documentation, not from a live account.
  - Tests: `tests/vitest/selectionConditions.spec.js` (declaration, compile, read back, builder conditions kept), `tests/vitest/syncSelectionEditor.spec.js` (the real editor shows the three fields and saves exactly the fixture conditions), `CourseMarketplaceSetsTest::testASelectionOfDutchAvgCoursesLetsOnlyThoseThrough` (the same fixture `tests/fixtures/course-marketplace/selections.json` through the engine's JsonLogic over the three catalogue pages).
- [x] Test (`tests/e2e/course-marketplace.spec.ts`)
  - 12 Dec 2026, lane integriq-c1, live on Nextcloud 34.0.7 + PostgreSQL 16.15 (OpenRegister main af1b5236, integriq this branch): `the selection is filled on the synchronization form and saved as conditions` opens the Go1 course synchronization from a flow's synchronization step, finds Collections, Languages and Text filter on the Conditions tab, fills `nl` and `AVG`, saves, and reads back exactly the conditions of `tests/fixtures/course-marketplace/selections.json` (the ones `CourseMarketplaceSetsTest` runs through the engine's JsonLogic over the three catalogue pages); the conditions are put back and the flow deleted. Whole file twice: 3 passed, 1 skipped (the demo-data test skips when integriq_mock_register.json is not loaded). A run that imports courses still needs a catalogue the instance can reach, so the filtering itself stays with PHPUnit.

### Task 7: Tell the provider's tool which course to open
- **spec_ref**: openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-a-providers-catalogue-arrives-in-learniq-as-draft-courses-that-launch-through-lti-req-cmkt-001
- **files**: `lib/Service/Lti/LtiPlatformLoginService.php` (launch claims), `lib/Service/SynchronizationContractService.php` (read)
- **acceptance_criteria**:
  - GIVEN a placement written by a course marketplace synchronization WHEN it is launched THEN the id_token carries the provider course id (the contract's origin id) in the LTI custom claim (design D8)
- [x] Implement
  - `LtiCustomParameterReader` (`lib/Service/Lti/`) finds the contract whose target is the launched placement, reads its synchronization's `targetConfig.ltiCustomOriginIdParameter`, and answers `[<name> => <origin id>]`. `LtiPlatformLoginService::launchClaims()` puts that in `https://purl.imsglobal.org/spec/lti/claim/custom`. The three placement synchronizations declare `course_id`; no provider's published LTI documentation confirmed the name it reads, so it is a declaration on the synchronization that an administrator can change. A placement without such a contract, or a store that cannot be read, launches without the claim.
- [x] Test (PHPUnit on the claims builder with a real contract row)
  - `LtiPlatformLaunchTest`: the launch through the real controller, the real reader and the real `SynchronizationContractService`, with the shipped Go1 placement synchronization, carries the course id; a course synchronization's contract and no contract carry none; an unreadable store does not stop the launch; every placement synchronization declares the name.

## Verification

- `openspec validate connectors-course-marketplace --type change --strict`
- With a Go1 sandbox account: import one collection, publish one course in
  learniq, and open it as a learner through the launch route.
- `composer check:strict` and `npm run lint` once before push.
