# Tasks: data-infra-connector-manifest-entries

Kind: code. Size M. Cross-repo: nextcloud-vue first.

### Task 1: The manifest schema allows connectors
- **spec_ref**: `openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002`
- **files**: nextcloud-vue `src/schemas/app-manifest.schema.json`, its validator test
- [x] Implement (an optional `connectors` array; each entry requires the REQ-DIC-002 fields)
  - 5 Dec 2026 (keepiq overflow): nextcloud-vue#2875, v2 schema 2.229.0, top-level `connectors[]`; `validateManifestV2` names `connectors[<id>]` and refuses a duplicate id.
- [x] Test (an entry missing `authModes` is refused, naming the entry's `id` and the field)
  - `tests/utils/validateManifest.connectors.spec.js` 20/20, 15 red on development before the change.

### Task 2: Integriq declares its data-infrastructure adapters
- **spec_ref**: `openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002`
- **files**: `src/manifest.json`, `package-lock.json`, the S3 and database adapters
- [x] Implement (entries for `data-infra-s3` and the database adapter; capabilities and auth modes read from the entry)
  - `src/manifest.json` declares `data-infra-s3` and `data-infra-database`; both adapters read `getCapabilities()` / `getAuthModes()` through `Service/Adapter/ConnectorManifest`, no PHP constant. `tests/validate-manifest.js` names `connectors[<id>]: missing required field "<field>"`.
- [ ] Test (`npm run check:manifest`; PHPUnit on the adapters reading the entry)
