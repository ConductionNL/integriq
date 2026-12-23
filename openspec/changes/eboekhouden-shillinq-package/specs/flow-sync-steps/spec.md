# flow-sync-steps (delta)

## ADDED Requirements

### Requirement: A mapping can hash a record's content (REQ-FSS-010)

The mapping function `contentHash(value)` MUST return the lowercase hex SHA-256 of the value's
JSON, with the keys of every map sorted and lists kept in order, so the same content gives the
same hash whatever order a source returns its keys in. A package uses it to recognise a record
read again unchanged.

#### Scenario: Key order does not change the hash
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testContentHashIgnoresKeyOrderAndSeesChanges` (phpunit)
- GIVEN two records with the same keys and values in a different key order
- WHEN a mapping renders `{{ contentHash(record) }}` for each
- THEN both hashes are equal
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testContentHashIgnoresKeyOrderAndSeesChanges` (phpunit); equal hashes for a different key order

#### Scenario: Changed content changes the hash
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testContentHashIgnoresKeyOrderAndSeesChanges` (phpunit)
- GIVEN a record and the same record with one list reordered
- WHEN both are hashed
- THEN the hashes differ
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testContentHashIgnoresKeyOrderAndSeesChanges` (phpunit); a reordered list changes the hash
