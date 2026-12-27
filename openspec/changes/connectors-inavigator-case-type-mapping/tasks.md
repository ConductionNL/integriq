# Tasks: connectors-inavigator-case-type-mapping

Kind: code. Row `integriq:con-inavigator`. Depends on
`zgw-connectors-for-dossiq` for the Catalogi set's synchronization and
mapping. Blocked on outside input: an anonymised i-Navigator export or the
vendor's interface document.

### Task 1: Pin the i-Navigator interface
- **spec_ref**: openspec/changes/connectors-inavigator-case-type-mapping/specs/case-type-import/spec.md#requirement-the-i-navigator-interface-is-pinned-against-a-real-export-before-the-import-is-built-req-inav-001
- **files**: the design D1 of this change, `tests/fixtures/inavigator/` (a real, anonymised export)
- **acceptance_criteria**:
  - GIVEN a real i-Navigator export or the vendor's interface document WHEN the task closes THEN D1 names the interface and the fixture is committed
- [ ] Implement
- [ ] Test (review of the recorded outcome)

### Task 2: The i-Navigator template, synchronization and mapping
- **spec_ref**: openspec/changes/connectors-inavigator-case-type-mapping/specs/case-type-import/spec.md#requirement-an-administrator-imports-i-navigator-case-types-with-all-their-attributes-req-inav-002
- **files**: `lib/Settings/configurations/inavigator-case-types.json`, `lib/Settings/register.d/inavigator-source.json`, the mapping file named by the set
- **acceptance_criteria**:
  - GIVEN the fixture WHEN the synchronization runs and is approved THEN each case type is written with every attribute in `eigenschappen`
  - GIVEN a fixture with one extra attribute WHEN it runs again THEN the attribute arrives with no mapping edit
- [ ] Implement
- [ ] Test (PHPUnit on the mapping against the fixture; `tests/e2e/inavigator-case-types.spec.ts`, including the superseded accept that waits on a gated case type synchronization)

## Verification

- `openspec validate connectors-inavigator-case-type-mapping --type change --strict`
- Import the anonymised fixture into a local dossiq case type schema, change
  one case type in the fixture, and accept the second run from the approval
  screen.
