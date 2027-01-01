## ADDED Requirements

### Requirement: The outbound destinations page is declared, not hand-written
The system MUST declare the `EgressDestinations` page (route `/egress-destinations`) in the manifest as a `type: "index"` page over `GET /api/egress/destinations`, with the verdict and the count per zone as a summary, the EU-only switch as a flag switch over `PUT /api/egress/eu-only`, and Set residency as a row action for rows that have a source. It names no component.

#### Scenario: The page is declared
- **GIVEN** the app's manifest
- **WHEN** the `EgressDestinations` entry is read
- **THEN** its type is `index`, it reads the endpoint as an `entitySource`, and it names no component

#### Scenario: The switch saves through the same endpoint
- **GIVEN** the declared page
- **WHEN** its flag switch is read
- **THEN** it is bound to `euOnly` and saves with `PUT /api/egress/eu-only`

#### Scenario: Set residency only for a row with a source
- **GIVEN** a destination row without a source
- **WHEN** the row's actions are read
- **THEN** Set residency is not offered, and for a row with a source it opens the residency dialog with that source
