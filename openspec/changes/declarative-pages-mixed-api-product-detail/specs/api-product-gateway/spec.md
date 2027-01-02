## MODIFIED Requirements

### Requirement: API Products management UI (REQ-APG-002)

Integriq MUST provide an **API Products** section in its SPA where an
administrator can browse, create, edit, and delete API Products, pick which
existing Endpoints belong to a product, and define/edit its named tiers.
The product detail page SHALL be a manifest `type: "detail"` page over the
`api_product` schema whose panels are registered widgets, and SHALL NOT be a
routed `type: "custom"` page.

#### Scenario: API Products list page mounts and shows content

- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the API Products section via the sidebar nav or direct URL `/apps/integriq/products`
- THEN the API Products index page renders inside the main content area with content visible

#### Scenario: product detail page exposes an endpoint picker and tier editor

- GIVEN at least one `api_product` and at least one `Endpoint` exist
- WHEN the administrator opens the product's detail page
- THEN they can add/remove Endpoints from the product's `endpoints` array and add/edit named tiers with a `rateLimit`/`quota`/`requiresApproval` configuration

#### Scenario: The product detail page is a declared detail page

- GIVEN the page `ApiProductDetail` on `/products/:id`
- WHEN the manifest is read
- THEN it is `type: "detail"` with register `integriq` and schema `api_product`
- AND its body sections are, in order, `ApiProductEndpointsWidget`, `ApiProductTiersWidget`, `ApiProductChannelsWidget`, `ApiProductAnalyticsWidget`, `ApiDesignFindingsPanel`, `ApiProductSubscriptionsWidget` and `ProductChangeNotices`
- AND no `ApiProductDetail` page component is registered
- @e2e exclude covered by `tests/vitest/apiProductDetailManifest.spec.js` (vitest) and `tests/e2e/regression/manifest-pages.spec.ts`; the manifest declaration and the registry are asserted

#### Scenario: Every function of the old page is still reachable

- GIVEN a product with endpoints, tiers, channels, analytics, design findings, subscriptions and change notices
- WHEN the detail page loads
- THEN each of those is shown by its body section, with the same edit, approve, reject, check and waive actions and the same rights checks on the routes they call
- @e2e exclude covered by `tests/vitest/apiProductDetail.spec.js`, `tests/vitest/apiProductDetailChannels.spec.js` and the widget specs `tests/vitest/apiProduct*Widget.spec.js` (vitest)

#### Scenario: A product that does not exist or may not be read

- GIVEN a record id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared detail page's not-found state renders
- @e2e exclude the not-found state is the shared `CnDetailPage` behaviour, tested in nextcloud-vue

#### Scenario: A failed save keeps what the administrator typed

- GIVEN the endpoint picker, the tier form or the channel form is filled in
- WHEN the save to OpenRegister fails
- THEN an error toast names the failure, the form keeps its values and no success toast is shown
- @e2e exclude covered by `tests/vitest/apiProductEndpointsWidget.spec.js`, `tests/vitest/apiProductTiersWidget.spec.js` and `tests/vitest/apiProductChannelsWidget.spec.js` (vitest)
