# The developer portal is manifest config

The `DeveloperPortal` page on `/developer-portal` was a routed `type: "custom"` page (`DeveloperPortalPage`, 429 lines). It is now an index page over the group-checked `GET /api/portal/products` endpoint: the published products are its list, shown as cards. The rest of the old page, the developer's applications with their subscriptions, the request-access form and the API keys, is the registered widget `DeveloperPortalApplicationsWidget`, mounted after the list through the page's `afterList`.

- The list reads `GET /apps/integriq/api/portal/products` (`entitySource: "endpoint"`, rows in `results`). A developer still holds no rights on the register, and the portal routes still check the developer group.
- The tiers column is the new `portalTiers` formatter, which marks a tier that needs approval. The deprecation is shown by the status and sunset columns instead of a sentence.
- Requesting access stays per application inside the widget, because a request names an application, a product and a tier. The widget keeps the same routes and the same refusals.
- `DeveloperPortalPage.vue` and its `kind: 'page'` registration are removed.

Story: ConductionNL/integriq#6268, split from integriq#5873.
