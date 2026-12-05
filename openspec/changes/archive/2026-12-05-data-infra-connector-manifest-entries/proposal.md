# data-infra-connector-manifest-entries

## Why

`data-infra-connectors` REQ-DIC-002 asks integriq to publish a `connectors[]` block in
`src/manifest.json`, one entry per data-infrastructure adapter (S3, the database source),
validated by `npm run check:manifest`. No adapter has one: the app manifest is validated
against `@conduction/nextcloud-vue`'s `app-manifest.schema.json`, whose root has
`additionalProperties: false` and no `connectors` key, so the block cannot be written
without failing the manifest check. `sources-database-adapter` and the S3 adapter were
both built without it; this change carries the requirement on its own.

## What changes

- nextcloud-vue (`development`): an optional `connectors` array in the app manifest
  schema, with the REQ-DIC-002 minimum field set, so every app validates it the same way.
- integriq: once that ships as a `-dev` release and integriq's lock takes it, a
  `connectors[]` entry for `data-infra-s3` and for the database adapter, and
  `npm run check:manifest` rejecting an entry that misses a required field.
- The adapters read capabilities and auth modes from the entry, not from PHP constants
  (ADR-031).

## Impact

- Specs: `data-infra-connectors` REQ-DIC-002 is built by this change, no delta.
- Moved here from `sources-database-adapter` task 4 (5 Dec 2026, lane integriq-1).
