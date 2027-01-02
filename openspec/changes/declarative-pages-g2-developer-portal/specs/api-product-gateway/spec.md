## ADDED Requirements

### Requirement: The developer portal is a declared index page (REQ-DEVP-006)

The developer portal page SHALL be a manifest `type: "index"` page over the group-checked `GET /api/portal/products` endpoint, and SHALL NOT be a routed `type: "custom"` page. The developer's applications, their subscriptions, the request-access form and the API keys SHALL be a registered widget the page mounts after its list, reading the same group-checked portal routes with the same refusals.

#### Scenario: The developer portal is a declared index page

- GIVEN the page `DeveloperPortal` on `/developer-portal`
- WHEN the manifest is read
- THEN it is `type: "index"` with `entitySource: "endpoint"` over `/apps/integriq/api/portal/products`
- AND its `afterList` mounts `DeveloperPortalApplicationsWidget`, which the registry resolves as a widget
- AND `DeveloperPortalPage` is no longer registered
- @e2e exclude covered by `tests/vitest/developerPortalManifest.spec.js` and `tests/e2e/regression/manifest-pages.spec.ts`; the manifest declaration and the registry are asserted

#### Scenario: Every function of the old portal is still reachable

- GIVEN a member of the developer group
- WHEN they open the developer portal
- THEN the list shows each published product with its version, status, sunset date, tiers (approval-gated ones marked), description and API description link
- AND the applications widget creates an application, lists its subscriptions, requests access to a product and tier, and shows the application's API keys
- AND a user outside the group sees the refusal the portal routes answer with
- @e2e exclude covered by `tests/vitest/developerPortalApplicationsWidget.spec.js` and `tests/vitest/developerPortalManifest.spec.js` (vitest); the rights check is `tests/Unit/Controller/PortalControllerTest.php`
