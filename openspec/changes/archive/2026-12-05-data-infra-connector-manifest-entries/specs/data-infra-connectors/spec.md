## MODIFIED Requirements

### Requirement: Each registered adapter SHALL declare its connector manifest entry per ADR-024 with a fixed minimum field set (REQ-DIC-002)

Integriq MUST publish a `connectors[]` block in `src/manifest.json` per ADR-024, with one entry per data-infrastructure adapter carrying the minimum field set of the main spec, and the app manifest schema of `@conduction/nextcloud-vue` MUST allow that block, so the manifest check validates it instead of refusing it.

#### Scenario: the manifest check rejects an entry missing a required field
- **GIVEN** a `connectors[]` entry omitting `authModes`
- **WHEN** `npm run check:manifest` runs
- **THEN** it exits non-zero, naming the entry's `id` and the missing field
- @e2e exclude a static manifest-shape assertion, not a DOM behaviour
