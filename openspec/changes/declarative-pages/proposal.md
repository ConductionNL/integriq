# Declarative pages: the opt-out list is a manifest index page

## Why
Every page in every Conduction app becomes manifest config over shared widgets (decision of 29 Dec 2026, story ConductionNL/integriq#5872). The opt-out list was a hand-written Vue page that fetched GET /api/outbound/opt-outs and drew its own table, paging and empty state.

## What changes
- `RecipientOptOuts` is a `type: "index"` page with `entitySource: "endpoint"`, read only, with the columns since, address, scope, case and added by.
- `RecipientOptOutsPage.vue` and its registry entries are deleted.

## Out of scope
The endpoint, its administrator-only right and the opt-out table stay as they are (REQ-OSI-014).
