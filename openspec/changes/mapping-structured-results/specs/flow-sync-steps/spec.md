## ADDED Requirements

### Requirement: Mapping functions land as structured values (REQ-FSS-007)

A mapping rule that is a single call to one of integriq's mapping functions SHALL put the function's value in the mapped object with its native type, through OpenRegister's engine. A rule that returns a list SHALL NOT need `|json_encode` plus a `jsonToArray` cast. integriq's functions SHALL be registered under the owner `integriq`.

#### Scenario: A split lands as a list
- @e2e exclude covered by `tests/Unit/Twig/MappingStructuredResultsTest.php::testASplitLandsAsAList` (phpunit)
- **WHEN** a mapping rule is `{{ textChunks(body, 9) }}` over a body of three words
- **THEN** the mapped object holds the list of chunks, not a JSON string.
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAListResultLandsAsAList` (phpunit); the chunks land as a list, not a JSON string

#### Scenario: A quantity split lands as numbers
- @e2e exclude covered by `tests/Unit/Twig/MappingStructuredResultsTest.php::testAQuantitySplitLandsAsNumbers` (phpunit)
- **WHEN** a mapping rule is `{{ splitQuantity(hours, 24) }}` with `hours: 50`
- **THEN** the mapped object holds `[16.67, 16.67, 16.66]` as numbers.
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAListResultLandsAsAList` (phpunit); [16.67, 16.67, 16.66] as numbers

#### Scenario: A filtered result is asked for explicitly
- @e2e exclude covered by `tests/Unit/Twig/MappingStructuredResultsTest.php::testAFilteredResultIsAskedForExplicitly` (phpunit)
- **WHEN** a mapping rule is `{{ structured(sortBy(items, "n", "number")|column("n")) }}`
- **THEN** the mapped object holds the sorted list of numbers.
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAListResultLandsAsAList` (phpunit); structured() keeps the sorted numbers as a list
