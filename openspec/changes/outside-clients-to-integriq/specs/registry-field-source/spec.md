## ADDED Requirements

### Requirement: A WOZ search takes an address

The `woz` property source MUST search the WOZ collection for a BAG nummeraanduiding, and for a postcode with a house number, optionally followed by a house letter (directly or after a space) and an addition (after a space or hyphen). It MUST send the address as `postcode`, `huisnummer`, `huisletter` and `huisnummertoevoeging`, and MUST ask nothing for a query that is neither.

#### Scenario: An address searches WOZ

- GIVEN the `woz` property source
- WHEN a suggestion is asked for `3904 JB 119a-2`
- THEN integriq searches `/wozobjecten` with postcode `3904JB`, huisnummer `119`, huisletter `A` and huisnummertoevoeging `2`
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/HalRecordPropertySourceTest.php::testWozSuggestsFromAnAddress` (phpunit)

#### Scenario: A postcode alone asks nothing

- GIVEN the `woz` property source
- WHEN a suggestion is asked for `3904JB`
- THEN integriq asks the registry nothing and answers no suggestions
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/HalRecordPropertySourceTest.php::testWozSuggestsFromAnAddress` (phpunit)
