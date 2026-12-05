# Tasks: data-infra-connector-manifest-entries

Kind: code. Size M. Cross-repo: nextcloud-vue first.

### Task 1: The manifest schema allows connectors
- **spec_ref**: `openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002`
- **files**: nextcloud-vue `src/schemas/app-manifest.schema.json`, its validator test
- [ ] Implement (an optional `connectors` array; each entry requires the REQ-DIC-002 fields)
- [ ] Test (an entry missing `authModes` is refused, naming the entry's `id` and the field)

### Task 2: Integriq declares its data-infrastructure adapters
- **spec_ref**: `openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002`
- **files**: `src/manifest.json`, `package-lock.json`, the S3 and database adapters
- [ ] Implement (entries for `data-infra-s3` and the database adapter; capabilities and auth modes read from the entry)
- [ ] Test (`npm run check:manifest`; PHPUnit on the adapters reading the entry)
