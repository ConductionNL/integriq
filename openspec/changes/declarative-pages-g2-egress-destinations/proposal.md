# The outbound destinations page as a declared index

## Why

`EgressDestinations` on `/egress-destinations` was a routed `type: "custom"` page with its own component (integriq#6270, split from integriq#5873). The library can now show a summary block above an endpoint index and save a flag with a switch (nextcloud-vue#3927, delivered in #3980, first in 2.313.0-dev.90), which is everything the page did beyond its table.

## What the page offers today, and where it is now

| Function | In the declared page |
| --- | --- |
| List of destinations (`GET /api/egress/destinations`) | An endpoint index, `rowsPath: destinations`, the same six columns |
| Verdict and count per zone | `summary` entries over `verdict` and `counts.*` |
| EU-only switch, refused with 409 naming the blocking destinations | `flagSwitch` over `euOnly`, `PUT /api/egress/eu-only` |
| Set residency, only for a row with a source | A row action with `visibleWhen` on `sourceId`, handler `setDestinationResidencyHandler` |
| Calls other apps make are not covered | The page `footerNote` |
| Admin only | Unchanged: the endpoints refuse anyone else |

## Deliberate differences

- The verdict and the zone, country and basis cells show the endpoint's values as sent; the old page turned them into sentences and labels.
- The verdict is a line in the summary, not a coloured note card.
- A refused EU-only switch (409) shows the library's message: the endpoint's own `message`, else a fixed sentence, followed by the names of the blocking destinations when the answer lists them. The old page built its own sentence.
- The list reloads after a residency save through a route query change, as the App connections list does.

## Impact

`src/manifest.json`, `src/registry.js`, `src/handlers/actionHandlers.js`, `src/modals/v2/ModalHost.vue`; `EgressDestinationsPage.vue` and the helpers only it used are removed.
