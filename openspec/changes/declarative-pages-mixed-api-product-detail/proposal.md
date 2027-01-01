# The API product detail page is manifest config

## Why

`ApiProductDetail` was a hand-written view of 1,098 lines on a routed `type: "custom"` page. It drew its own header, back button and not-found state, and kept six panels in one component, so it did not share the fleet's detail page chrome and none of its panels could be reused.

## What changes

- `ApiProductDetail` on `/products/:id` becomes a `type: "detail"` page over the `api_product` schema, with an audit trail tab in the sidebar.
- Each panel becomes a registered widget that reads the product id from the detail page's section context, or from a prop: `ApiProductEndpointsWidget`, `ApiProductTiersWidget`, `ApiProductChannelsWidget`, `ApiProductAnalyticsWidget` and `ApiProductSubscriptionsWidget`. The existing `ApiDesignFindingsPanel` and `ProductChangeNotices` are mounted as body sections with `productId: "@objectId"`.
- `src/views/ApiProducts/ApiProductDetail.vue` and its `kind: 'page'` registration are removed.
- One deliberate difference: a failed add of an endpoint, a tier or a channel keeps the form filled and shows no success toast. The old page cleared the form and showed success even when the save failed.

## Out of scope

The story text asks for tabs. Detail page tabs live in the sidebar; the body sections are the shared way to show panels in the body, as `SourceDetail` does. The sections keep every panel visible on one page, as before.

## Impact

- `src/manifest.json`, `src/registry.js`, `src/views/ApiProducts/*`
- Tests: `tests/vitest/apiProduct*.spec.js`, `tests/vitest/registryEntries.spec.js`, `tests/e2e/regression/manifest-pages.spec.ts`
