# Tasks: connections-check-all-for-an-app

Kind: code. Size S. Needed by stackiq admin-settings-tabs 2.1 (board SkSettingsExchange, Integraties card, Alles controleren).

## Implementation tasks

### Task 1: Probe one app's connections now
- **spec_ref**: `openspec/changes/archive/2026-11-30-connections-check-all-for-an-app/specs/connection-registry/spec.md#requirement-an-administrator-probes-one-apps-connections-at-once-req-conn-008`
- **files**: `lib/Service/ConnectionProbeServiceInterface.php`, `lib/Service/ConnectionProbeService.php` (`probeApp()`, the linked-row filter shared with `probeDue()`)
- **acceptance_criteria**:
  - GIVEN rows of two apps, linked and unlinked, switched on and off WHEN probeApp('stackiq') runs THEN only stackiq's linked, switched-on rows are probed, at most 25
- [x] Implement
- [x] Test: PHPUnit `ConnectionProbeServiceTest::testProbeAppProbesOnlyThatAppsLinkedRows`, `::testProbeAppIsCapped`

### Task 2: The route
- **spec_ref**: `openspec/changes/archive/2026-11-30-connections-check-all-for-an-app/specs/connection-registry/spec.md#requirement-an-administrator-probes-one-apps-connections-at-once-req-conn-008`
- **files**: `lib/Controller/ConnectionsController.php` (`probe()`), `appinfo/routes.php`, `openapi.json` where the routes are documented
- **acceptance_criteria**:
  - GIVEN an administrator WHEN `app=stackiq` is posted THEN `{app, probed}` comes back
  - GIVEN no app WHEN posted THEN 400
- [x] Implement
- [x] Test: PHPUnit `ConnectionsControllerTest::testProbeAnswersTheCount`, `::testProbeWithoutAnAppIsRefused`, `::testProbeIsAdminOnly`
