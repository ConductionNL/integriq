## ADDED Requirements

### Requirement: The outbound destinations page is declared, not hand-written
The system MUST declare the `EgressDestinations` page (route `/egress-destinations`) in the manifest as a `type: "index"` page over `GET /api/egress/destinations`, with the verdict and the count per zone as a summary, the EU-only switch as a flag switch over `PUT /api/egress/eu-only`, and Set residency as a row action for rows that have a source. It names no component.

#### Scenario: The page is declared
- **GIVEN** the app's manifest
- **WHEN** the `EgressDestinations` entry is read
- **THEN** its type is `index`, it reads the endpoint as an `entitySource`, and it names no component
- @e2e exclude a manifest assertion: `tests/vitest/dataResidency.spec.js` (the declared page) reads the entry; the page renderer is the library's and is covered in nextcloud-vue

#### Scenario: The switch saves through the same endpoint
- **GIVEN** the declared page
- **WHEN** its flag switch is read
- **THEN** it is bound to `euOnly` and saves with `PUT /api/egress/eu-only`
- @e2e exclude the switch, its 409 refusal and its reload are the library's `flagSwitch` (nextcloud-vue#3980, with its own tests); the binding is asserted in `tests/vitest/dataResidency.spec.js`

#### Scenario: Set residency only for a row with a source
- **GIVEN** a destination row without a source
- **WHEN** the row's actions are read
- **THEN** Set residency is not offered, and for a row with a source it opens the residency dialog with that source
- @e2e exclude the row rule and the handler payload are asserted in `tests/vitest/dataResidency.spec.js`; the reload after a save is asserted in `tests/vitest/modalHostEvents.spec.js`
