# connection-calls Specification

## Purpose
An app calls a connection it declared through a typed command, and Integriq answers the road distance between two postcodes and looks up a vehicle at the RDW.

## Requirements


### Requirement: An app calls a connection it declared through a typed command (REQ-CC-001)

Integriq MUST offer `OCA\Integriq\Event\ConnectionCallRequestedEvent` with the calling app, a declared connection key, a method (GET or POST), a path, a query and an optional body. The listener MUST call the linked source with its credential and write the status, body and source slug into the result slot. It MUST refuse `not-declared` for an unknown key, `not-linked` without a source and `invalid` for a path outside the source, MUST NOT throw, and MUST never hand the app the credential.

#### Scenario: an HR officer fills in a company car from its plate
- GIVEN humaniq declares `rdw-voertuigen` and an administrator linked it to the `rdw-open-data` template
- WHEN humaniq dispatches the command for plate GB-123-X
- THEN the result holds status 200 and the RDW record with make, first registration date and catalogue price, which humaniq maps onto the car
- @e2e exclude covered by `tests/Unit/Service/ConnectionCallServiceTest.php::testALinkedConnectionAnswersTheVehicleRecord` (phpunit); the linked rdw-open-data source is called for kenteken GB123X and the result holds status 200 with merk, datum_eerste_toelating and catalogusprijs (the mapping onto the car is humaniq's)

#### Scenario: the connection is not linked yet
- GIVEN humaniq declares `rdw-voertuigen` and no source is linked
- WHEN humaniq dispatches the command
- THEN the refusal is `not-linked` with the connection's title, and no outside call is made
- @e2e exclude covered by `tests/Unit/Service/ConnectionCallServiceTest.php::testAConnectionWithoutASourceIsNotLinked` (phpunit); a declared rdw-voertuigen without a source is refused not-linked naming RDW vehicle register, and neither the store nor the call service is touched

### Requirement: Integriq answers the road distance between two postcodes (REQ-CC-002)

Integriq MUST offer `OCA\Integriq\Event\RouteDistanceRequestedEvent` (two Dutch postcodes, a transport mode). It MUST place both through PDOK, ask the app's linked route planner for a road route, and answer the one-way distance in km to one decimal with the provider's name, refusing `unknown-postcode` naming the postcode and `unsupported-mode` for a mode the planner lacks. It MUST ship dormant OpenRouteService and TomTom planner templates and a credential-free RDW open data template.

#### Scenario: a commuting allowance needs a distance
- GIVEN humaniq's route planner connection linked to OpenRouteService
- WHEN humaniq asks the distance from 2611 AB to 3011 AD by car
- THEN the answer is 15.8 km one way with provider `openrouteservice`
- @e2e exclude covered by `tests/Unit/Service/RouteDistanceServiceTest.php::testACommuteByCarIsAnsweredByOpenRouteService` (phpunit); 2611 AB to 3011 AD by car on the linked OpenRouteService planner answers 15.8 km one way with routeProvider openrouteservice

#### Scenario: a postcode that does not exist
- GIVEN the postcode 0000 XX
- WHEN a distance is asked from it
- THEN the refusal is `unknown-postcode` naming 0000 XX
- @e2e exclude covered by `tests/Unit/Service/RouteDistanceServiceTest.php::testAPostcodeThatDoesNotExistIsUnknown` (phpunit); 0000 XX is refused unknown-postcode by name, without asking PDOK or the planner
