# registry-field-source Specification

## Purpose
Integriq resolves the value of a property whose schema declares a
registry source. One contract, three calls, and a binding per registry
over a source integriq already holds. A resolved value carries where it
came from, when it was read and how old it is, so "read live, never
copied" is a claim anyone can check. Round 4 discovery cluster 26 and
depth-study cluster CT-5, candidates C-integrations-9 (matrix hole),
C-intake-10, C-parties-and-contacts-15, C-parties-and-contacts-4,
C-integrations-11 and C-integrations-43, decision D2.

## Requirements

### Requirement: A property source is resolved through one provider contract (REQ-RFS-001)

Integriq MUST offer a `PropertySourceProvider` contract with
`suggest(query, config)`, `resolve(identifier, config)` and `describe()`,
discovered through a DI tag and keyed by provider id, with the same
collision policy as the integration registry. A schema property declaring
`x-openregister-property-source` MUST be resolved through the named
provider and MUST NOT be resolved by any provider-specific code path in a
leaf app.

#### Scenario: a declared provider answers a resolve
- GIVEN a property declaring provider `bag` and an identifier
- WHEN the value is resolved
- THEN the `bag` provider answers it
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceRegistryTest.php::testDeclaredProviderIsReturnedById` and `tests/Unit/PropertySource/PropertySourceResolverTest.php::testAResolvedValueCarriesItsProvenance` (phpunit); the declared provider is looked up by id and is the one asked to resolve

#### Scenario: an unknown provider fails loudly
@e2e tests/e2e/registry-backed-field-source.spec.ts
- GIVEN a property declaring a provider id no binding answers to
- WHEN the value is resolved
- THEN the resolution fails with an error naming the provider id
- AND no value is returned and none is invented

#### Scenario: describe says what the provider keys on
@e2e tests/e2e/registry-backed-field-source.spec.ts
- GIVEN the `brp` provider
- WHEN `describe()` is read
- THEN it names the identifier it keys on and its staleness budget

### Requirement: Suggest and resolve are separate calls with separate guarantees (REQ-RFS-002)

`suggest` MUST accept a partial query and MAY answer from cache. `resolve`
MUST take an identifier and MUST answer the source within the provider's
staleness budget. Integriq MUST NOT answer a `resolve` with a `suggest`
result, and MUST NOT treat a suggestion as an authoritative value.

#### Scenario: an applicant types an address
@e2e tests/e2e/registry-backed-field-source.spec.ts
- GIVEN a form field declaring provider `bag`
- WHEN three characters are typed
- THEN suggestions are returned
- e2e: `tests/e2e/registry-backed-field-source.spec.ts`

#### Scenario: a suggestion is not an answer
- GIVEN a suggestion returned for a partial query
- WHEN the field is saved
- THEN the value is resolved by its identifier before it is stored
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testASuggestionIsResolvedByItsIdentifierBeforeItIsStored` (phpunit); the suggestion's own payload is discarded

### Requirement: A resolved value carries its provenance (REQ-RFS-003)

Every resolved value MUST carry the provider id, the identifier at the
source, the timestamp of the read, and whether it came from the source or
from a cache with that cache entry's age. A value that was typed by a
person MUST carry `manual` and MUST NOT carry a provider id. Provenance
MUST be a field on the value and MUST NOT be written into a description,
a note or a log line only.

#### Scenario: a BAG address says it is the BAG's
- GIVEN an address resolved through the `bag` provider
- WHEN the value is read
- THEN it carries provider `bag`, the BAG object id and the read timestamp
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testAResolvedValueCarriesItsProvenance` (phpunit); provider id, source identifier and read time are asserted for a resolved value

#### Scenario: a hand-typed address says nobody looked it up
- GIVEN an address a handler typed
- WHEN the value is read
- THEN it carries `manual` and no provider id
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testAManualValueCarriesNoProviderId` (phpunit)

#### Scenario: a cached answer reports its age
- GIVEN a value served from cache
- WHEN the value is read
- THEN it says it came from cache and how old the entry is
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testACachedAnswerReportsItsAge` (phpunit); backend behaviour with no browser surface

### Requirement: Live means a stated staleness budget (REQ-RFS-004)

Each provider MUST declare a staleness budget. A `resolve` MUST reach the
source when the cached entry is older than that budget. A caller MUST be
able to demand a fresh read that bypasses the cache. Integriq MUST NOT
describe a value as live when it was served from an entry older than the
budget.

#### Scenario: a stale entry triggers a source read
- GIVEN a cached value older than the provider's budget
- WHEN it is resolved
- THEN the source is read and the cache is replaced
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testAStaleEntryTriggersASourceRead` (phpunit); backend behaviour with no browser surface

#### Scenario: a caller demands a fresh read
- GIVEN a cached value inside the budget
- WHEN a caller requests a fresh read
- THEN the source is read
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testACallerCanDemandAFreshRead` (phpunit); a cached value inside the budget is bypassed

### Requirement: An unreachable source degrades to a labelled last value (REQ-RFS-005)

When a source is unreachable, integriq MUST return the last known value
with its age and an explicit unreachable state. Integriq MUST NOT return
an empty value, and MUST NOT return a stale value without saying that the
source could not be reached.

#### Scenario: the BRP is down during a resolve
@e2e tests/e2e/registry-backed-field-source.spec.ts
- GIVEN a `brp` provider whose source is unreachable and a last known value
- WHEN the value is resolved
- THEN the last known value is returned with its age and an unreachable state
- e2e: `tests/e2e/registry-backed-field-source.spec.ts`

#### Scenario: an unreachable source with nothing cached returns no value and says so
- GIVEN a `brp` provider that is unreachable and no cached value
- WHEN the value is resolved
- THEN no value is returned and the unreachable state is reported
- @e2e exclude covered by `tests/Unit/PropertySource/PropertySourceResolverTest.php::testAnUnreachableSourceWithNothingCachedReturnsNoValueAndSaysSo` (phpunit); backend behaviour with no browser surface

### Requirement: BAG, BRP and KvK bind to sources that already exist (REQ-RFS-006)

Integriq MUST ship a `bag` binding over the PDOK Locatieserver connector,
a `brp` binding over the seeded Haal Centraal source, and a `kvk` binding
over the KvK API source. A binding MUST NOT open its own HTTP connection
and MUST go through the source and call service.

#### Scenario: the BAG binding reuses the PDOK connector
- GIVEN the `bag` provider
- WHEN an address is resolved
- THEN the PDOK connector answers it in the canonical address shape
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BagPropertySourceTest.php::testResolveGoesThroughThePdokConnector` (phpunit); the bag binding resolves an address id with one lookup on the PDOK geocoding connector and answers its canonical address (street, houseNumber); backend behaviour with no browser surface

#### Scenario: a binding without a source is a configuration error
- GIVEN a binding whose source is not configured
- WHEN a resolve is attempted
- THEN it fails naming the missing source and no HTTP call is made
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpPropertySourceTest.php::testAMissingSourceFailsBeforeAnyCall` (phpunit); the exception names the missing source slug

### Requirement: A list-shaped source resyncs on demand (REQ-RFS-007)

For a provider whose values are a list rather than a lookup, such as an
organisation tree or a classification plan, integriq MUST offer an
on-demand resync from the administration screen, MUST report when the
last resync ran, and MUST report what changed.

#### Scenario: an administrator resyncs the classification plan
@e2e tests/e2e/registry-backed-field-source.spec.ts
- GIVEN a list-shaped provider with a last resync timestamp
- WHEN an administrator resyncs it
- THEN the list is refreshed and the change count is reported
- e2e: `tests/e2e/registry-backed-field-source.spec.ts`

#### Scenario: a failed resync leaves the previous list in place
- GIVEN a list-shaped provider whose source fails mid-resync
- WHEN the resync runs
- THEN the previous list is still served and the failure is reported
- @e2e exclude covered by `tests/Unit/PropertySource/ListResyncServiceTest.php::testAFailedResyncLeavesThePreviousListInPlace` (phpunit); backend behaviour with no browser surface

### Requirement: A BAG object is read by its identificatie, and an unanswered read is not a missing object

The app SHALL offer one read of a BAG `pand`, `verblijfsobject` or `nummeraanduiding` by its
16-digit identificatie. It SHALL answer whether the question was answered, the reason when it was
not, whether the BAG holds the object, whether the answer came from a mock client, and the object
when found. A question PDOK did not answer, or answered about another object, SHALL be reported as
not answered and SHALL NOT be reported as an object the BAG does not hold. An identificatie that is
not 16 digits, or whose type code does not match the asked type, SHALL NOT be sent to PDOK.

#### Scenario: An object the BAG holds is found

- **GIVEN** PDOK answers a feature or address whose identificatie is the one asked
- **WHEN** the object is read
- **THEN** the answer SHALL say it was answered and the object was found
- **AND** it SHALL carry the object's attributes
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BagObjectReaderTest.php::testPdokVerblijfsobjectIsFoundThroughAnIdentificatieFilter` (phpunit); PDOK answering the asked verblijfsobject through an identificatie filter reads available true and found true, not simulated, and carries its attributes (pandidentificatie)

#### Scenario: An object the BAG does not hold is not found

- **GIVEN** PDOK answers with no feature or no address
- **WHEN** the object is read
- **THEN** the answer SHALL say it was answered and the object was not found
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BagObjectReaderTest.php::testAnEmptyPdokCollectionIsNotFound` (phpunit); available true, found false

#### Scenario: PDOK that does not answer is not an empty register

- **GIVEN** PDOK cannot be reached, or answers something that is not JSON
- **WHEN** the object is read
- **THEN** the answer SHALL say it was not answered, with the reason `unreachable`
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpRelationReaderTest.php::testARegistryThatDoesNotAnswerIsNotAvailable` (phpunit); backend behaviour with no browser surface

#### Scenario: A mock answer says it is one

- **GIVEN** integriq's PDOK clients in their mock flavour
- **WHEN** the object in their canned answer is read
- **THEN** the answer SHALL say it was found and that it is simulated
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BagObjectReaderTest.php::testShippedMockVerblijfsobjectIsFoundAndMarkedSimulated` (phpunit); found true and simulated true

### Requirement: BRP relations are read only where the source says the municipality may

The app SHALL offer one read of a person's partner, parents and children from the BRP, by
burgerservicenummer. The read SHALL run only when the BRP source carries
`configuration.relationFields` with the boolean value true; in every other case it SHALL NOT call
the registry. It SHALL ask for `partners.burgerservicenummer`, `ouders.burgerservicenummer` and
`kinderen.burgerservicenummer` and for no other field. It SHALL answer whether the question was
answered, the reason when it was not, and each relation as a relation name (`partner`, `parent`,
`child`) with a burgerservicenummer. A question that was not answered SHALL NOT be reported as a
person without relations. The call SHALL be written to the call log as one record without any
body, naming the source, the asking user, the moment and the outcome (decision 229); that record
SHALL hold no burgerservicenummer and no part of the question or the answer. The call SHALL NOT be
written to the property value cache, and no burgerservicenummer and no part of the answer SHALL be
written to the application log. The `brp` property source binding SHALL leave relation fields out of its own question.

#### Scenario: The relations of the seeded person are read

- **GIVEN** the seeded `brp-haalcentraal` source with `configuration.relationFields` true
- **WHEN** the relations of the person in its shipped answer are read
- **THEN** the question SHALL be a RaadpleegMetBurgerservicenummer post to `/personen` with the three relation fields only
- **AND** the answer SHALL hold that person's partner, parents and child, each with a burgerservicenummer
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpRelationReaderTest.php::testTheRelationsOfTheShippedPersonAreRead` (phpunit); the question and the answer are asserted

#### Scenario: A source without the setting is not asked

- **GIVEN** a BRP source without `configuration.relationFields`, or with any value other than true
- **WHEN** the relations of a person are read
- **THEN** the registry SHALL NOT be called
- **AND** the answer SHALL say the read is not available, with the reason `relations-not-enabled`
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpRelationReaderTest.php::testASourceWithoutTheSettingIsNotAsked` (phpunit); no call is made and the reason is `relations-not-enabled`

#### Scenario: A registry that does not answer is not an empty family

- **GIVEN** a BRP source with the setting on
- **WHEN** the registry refuses, fails or answers without the person
- **THEN** the answer SHALL say the read is not available
- **AND** it SHALL hold no relations
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpRelationReaderTest.php::testARegistryThatDoesNotAnswerIsNotAvailable` (phpunit); a refusal, a failure and an envelope without the person all read as not available

#### Scenario: The read leaves a record of who asked, without bodies

- **GIVEN** a BRP source with the setting on and an open investigation window
- **WHEN** a user reads the relations of a person, answered or refused
- **THEN** the call log SHALL hold one record naming that user, the source and the status
- **AND** the stored record, read as one string, SHALL hold no burgerservicenummer and no part of the question or the answer
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpRelationReadCallLogTest.php::testAnAnsweredReadLeavesARecordWithoutBodies` and `::testARefusedReadLeavesARecordWithoutBodies` (phpunit)

#### Scenario: Nothing personal is logged

- **WHEN** the relations of a person are read, with any outcome
- **THEN** the application log SHALL hold the source and the outcome
- **AND** it SHALL hold no burgerservicenummer and no part of the registry's answer
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpRelationReaderTest.php::testNeitherANumberNorTheAnswerIsLogged` (phpunit)

#### Scenario: A property cannot ask for relations

- **WHEN** a schema property on the `brp` binding declares `partners`, `ouders` or `kinderen` fields
- **THEN** the binding SHALL leave those fields out of its question
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/BrpPropertySourceTest.php::testTheReadAsksForThePropertysFields` (phpunit); the "relations dropped" and "only relations" cases


### Requirement: BRK and WOZ bind to their HAL registries (REQ-RFS-009)

integriq MUST offer the property sources `brk` and `woz`, each reading through a seeded source of the same slug, or the source a binding declares. A resolve MUST read `<collection>/<identifier>` (`/kadastraalonroerendezaken` keyed on `identificatie`, `/wozobjecten` keyed on `wozobjectnummer`) and MUST refuse an answer whose identifier differs as unreachable, so the registry degrades to the last value (REQ-RFS-005). A suggestion MUST search the collection only for a query the registry can search (a kadastrale aanduiding for BRK, a BAG nummeraanduiding for WOZ) and MUST ask nothing otherwise.

#### Scenario: A BRK parcel resolves through integriq

- GIVEN the seeded `brk` source
- WHEN a field bound to `brk` resolves the parcel `76870487970000`
- THEN integriq reads `/kadastraalonroerendezaken/76870487970000` on that source and answers the parcel
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/HalRecordPropertySourceTest.php::testABrkParcelResolvesThroughTheSeededSource` (phpunit)

#### Scenario: A WOZ object resolves through integriq

- GIVEN a field bound to `woz` that declares the source `woz-test`
- WHEN it resolves the WOZ object `036300012345`
- THEN integriq reads `/wozobjecten/036300012345` on `woz-test` and answers the object with its values
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/HalRecordPropertySourceTest.php::testAWozObjectResolvesWithItsValues` (phpunit)

#### Scenario: An unreachable BRK or WOZ source degrades

- GIVEN the registry answers without the asked record
- WHEN a field resolves
- THEN the binding reports the source unreachable, and the registry returns the last value labelled stale
- @e2e exclude covered by `tests/Unit/PropertySource/Provider/HalRecordPropertySourceTest.php::testAnAnswerWithoutTheRecordIsUnreachable` and `::testAnUnreachableWozSourceDegradesToTheLastValue` (phpunit)

### Requirement: A registry binding asks the way its registry answers

A property source binding SHALL put its question in the form the registry's published API takes,
and SHALL read the record out of the envelope that API returns. The `brp` binding SHALL post a
RaadpleegMetBurgerservicenummer question to `/personen`, with the burgerservicenummer in the body
and never in the URL, and SHALL return the first person of the `personen` list. The `kvk` binding
SHALL ask `/zoeken` by `kvkNummer` and SHALL return the head office row of that number, or the
first row of that number when there is no head office. A binding SHALL be able to read the mock
answer its seeded source ships.

#### Scenario: A person is read from the seeded source's answer

- **GIVEN** the seeded `brp-haalcentraal` source and the answer it ships
- **WHEN** the `brp` binding resolves the burgerservicenummer in that answer
- **THEN** it SHALL post to `/personen` with type RaadpleegMetBurgerservicenummer
- **AND** it SHALL return that person
- @e2e exclude a binding call with no screen of its own; covered by `tests/Unit/PropertySource/Provider/RegistryProviderContractTest.php::testAPersonIsReadFromTheShippedHaalCentraalAnswer` (phpunit)

#### Scenario: A company is read from the seeded source's answer

- **GIVEN** the seeded `kvk` source and the answer it ships
- **WHEN** the `kvk` binding resolves a kvkNummer in that answer
- **THEN** it SHALL ask `/zoeken` with that kvkNummer
- **AND** it SHALL return the head office row
- @e2e exclude a binding call with no screen of its own; covered by `tests/Unit/PropertySource/Provider/RegistryProviderContractTest.php::testACompanyIsReadFromTheShippedZoekenAnswer` (phpunit)

#### Scenario: BRP has no free search

- **WHEN** the `brp` binding is asked to suggest for a text that is not a whole burgerservicenummer
- **THEN** it SHALL suggest nothing
- **AND** it SHALL NOT call the registry
- @e2e exclude a binding call with no screen of its own; covered by `tests/Unit/PropertySource/Provider/RegistryProviderContractTest.php::testOnlyAWholeBsnSuggestsAPerson` (phpunit)
