## ADDED Requirements

### Requirement: The dead letters page is a declared index page (REQ-DLR-014)

The dead letters page SHALL be a manifest `type: "index"` page with one tab per queue, each tab reading its own admin-only endpoint, and SHALL NOT be a routed `type: "custom"` page. Replay and Discard SHALL be confirmed row actions that post to the queue's own verb route.

#### Scenario: The dead letters page is a declared index page with two tabs

- GIVEN the page `DeadLetters` on `/dead-letters`
- WHEN the manifest is read
- THEN it is `type: "index"` with two tabs, the event deliveries over `/apps/integriq/api/events/dead-letter` and the synchronization items over `/apps/integriq/api/sync-dead-letter`, each with `entitySource: "endpoint"`
- AND `DeadLettersPage` is no longer registered
- @e2e exclude covered by `tests/vitest/deadLettersManifest.spec.js` and `tests/e2e/regression/manifest-pages.spec.ts`; the manifest declaration and the registry are asserted

#### Scenario: Replay and Discard stay reachable on each queue

- GIVEN an administrator on either tab
- WHEN they choose Replay or Discard on a row and confirm
- THEN the page posts to that queue's `/{id}/replay` or `/{id}/discard` route and reads the tab again
- AND a user who is not an administrator sees the tab's refusal text, because both endpoints still check the admin right
- @e2e exclude covered by `tests/vitest/deadLettersManifest.spec.js` (the actions and their routes); the rights check is `tests/Unit/AppInfo/AdminOnlyRoutesTest.php`
