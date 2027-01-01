# woo-index-mapping Specification

## Purpose
A sibling app runs an integriq mapping by slug through a typed event and reads
the result, and integriq ships an editable mapping of a publication onto the
Woo-index fields that opencatalogi can run. Matrix row
`opencatalogi:woo-metadata-map`, integriq's half.

## Requirements

### Requirement: A sibling app runs a mapping by slug through a typed event (REQ-WOOM-001)

Integriq MUST provide a public `MappingExecutionRequestedEvent` carrying a
mapping slug, an input array, the requesting app id and a correlation id, and
MUST answer it synchronously by setting the mapped output on the event. When
the slug resolves to no mapping, integriq MUST refuse with code `not-found`
and MUST NOT set an output.

#### Scenario: opencatalogi maps a publication
- GIVEN the seeded mapping `woo-index-publication` with `callableBy` containing `opencatalogi`
- WHEN opencatalogi dispatches the event with that slug and a publication whose title is `Besluit parkeerbeleid`
- THEN the event carries an output with `officieleTitel` `Besluit parkeerbeleid` and `isHandled()` is true
- @e2e exclude an in-process event between two apps; covered by PHPUnit `MappingExecutionRequestedListenerTest::testOpencatalogiMapsAPublication` with the real MappingService

#### Scenario: an unknown slug is refused
- GIVEN no mapping with slug `does-not-exist`
- WHEN a sibling app dispatches the event with it
- THEN the event is refused with code `not-found` and carries no output
- @e2e exclude covered by `tests/Unit/EventListener/MappingExecutionRequestedListenerTest.php::testAnUnknownSlugIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: A mapping names the apps allowed to run it by event (REQ-WOOM-002)

A mapping MUST carry `callableBy`, a list of app ids, empty by default.
Integriq MUST refuse a `MappingExecutionRequestedEvent` from an app not on the
list with code `not-allowed`, and MUST NOT run the mapping. Changing
`callableBy` MUST need the same right as changing the mapping's rules.

#### Scenario: a mapping written for a synchronization is not callable
- GIVEN the seeded mapping `lowercase-keys` with no `callableBy`
- WHEN a sibling app dispatches the event with its slug
- THEN the event is refused with code `not-allowed` and the mapping does not run
- @e2e exclude covered by `tests/Unit/EventListener/MappingExecutionRequestedListenerTest.php::testAMappingWithoutCallableByIsNotCallable` (phpunit); refused with not-allowed and no output is produced

### Requirement: Integriq seeds an editable Woo-index mapping (REQ-WOOM-003)

Integriq MUST seed a mapping `woo-index-publication` mapping a publication onto
`publisher`, `officieleTitel`, `informatiecategorie` and `soortHandeling`. The
mapping MUST be editable on the mapping detail page without code, and a
re-import of the seed MUST NOT overwrite an administrator's edit.

#### Scenario: an administrator changes where the official title comes from
@e2e tests/e2e/woo-index-mapping.spec.ts
- GIVEN an administrator on the detail page of `woo-index-publication`
- WHEN they change the `officieleTitel` rule to read the publication's `summary` and save
- THEN the mapping test with a sample publication returns the summary as `officieleTitel`
- e2e: tests/e2e/woo-index-mapping.spec.ts

#### Scenario: an upgrade keeps the edit
- GIVEN an administrator edited the `officieleTitel` rule
- WHEN integriq is upgraded and the seed runs again
- THEN the edited rule is unchanged

### Requirement: An object type is bound to a publication category (REQ-WOOM-004)

Integriq MUST hold administrator-filled bindings of a publishable object type, named by schema slug or by a payload discriminator, to a Woo informatiecategorie and its label. It MUST answer a sibling app's request for the category of a type through `MappingExecutionRequestedEvent`, but only for apps in the binding's `callableBy`. A type with no active binding MUST be refused with code `not-found`, never answered with a default category.

#### Scenario: decidiq asks for the category of a decision
- GIVEN an active binding of decidiq's `decision` schema to informatiecategorie `besluiten` with `callableBy` containing `decidiq`
- WHEN decidiq asks for the category of an object of schema `decision`
- THEN the answer carries `besluiten` and its label
- @e2e exclude covered by `tests/Unit/EventListener/PublicationBindingRequestListenerTest.php::testDecidiqAsksForTheCategoryOfADecision` (phpunit); an active binding of schema decision to besluiten with decidiq in callableBy answers {category: besluiten, label: Besluiten, binding} and no refusal

#### Scenario: an unbound type gets no category
- GIVEN no active binding for schema `motion`
- WHEN decidiq asks for its category
- THEN the request is refused with code `not-found`
- @e2e exclude covered by `tests/Unit/EventListener/PublicationBindingRequestListenerTest.php::testAnUnboundTypeGetsNoCategory` (phpunit); with only an inactive binding for motion the request is refused with code not-found and carries no output

### Requirement: A governance body is bound to its national organisation identifier (REQ-WOOM-005)

Integriq MUST hold at most one active binding per governance body to its TOOI organisation identifier, and MUST answer it through the same event. A second active binding for one body MUST be refused.

#### Scenario: a publication names its body
- GIVEN the council body bound to identifier `gm0000`
- WHEN decidiq asks for the body's identifier
- THEN the answer carries `gm0000`
- @e2e exclude covered by `tests/Unit/EventListener/PublicationBindingRequestListenerTest.php::testAPublicationNamesItsBody` (phpunit); the council body bound to gm0000 answers {identifier: gm0000, label, binding}; an unbound body is not-found

#### Scenario: one body, one identifier
- GIVEN an active binding for the council body
- WHEN an administrator saves a second active binding for the same body
- THEN the save is refused and names the existing binding
- @e2e exclude covered by `tests/Unit/EventListener/IdentifierBindingGuardListenerTest.php::testOneBodyOneIdentifier` (phpunit); a second active binding for the council stops the save with organisation_identifier_body_taken (409) naming the existing binding in existing and in the message; Newman integriq-publication-regime-bindings walks the same refusal over HTTP

### Requirement: A delivery package carries sealed document versions to the national register (REQ-WOOM-006)

Integriq MUST build a delivery package only from sealed governing-document versions that the caller references, and MUST record the package's lifecycle (draft, built, delivered, refused), its validation errors and the remote reference the register returns. A package that references no sealed version MUST be refused at build.

#### Scenario: a package without a sealed version is refused
- GIVEN a draft package that references an unsealed version
- WHEN it is built
- THEN the build is refused with a validation error that names the version
- @e2e exclude covered by `tests/Unit/EventListener/DeliveryPackageBuildListenerTest.php::testAnUnsealedVersionRefusesTheBuild` (phpunit); a package moved to built with an unsealed version is saved refused with a validation error naming that version; DeliveryPackageBuildTest::testAnUnsealedVersionIsNamed pins the version-not-sealed error and its message

#### Scenario: a delivered package keeps the remote reference
- GIVEN a built package and a configured delivery source
- WHEN it is delivered and the register accepts it
- THEN the package is `delivered` and carries the register's reference
- @e2e exclude covered by `tests/Unit/EventListener/DeliveryPackageDeliverListenerTest.php::testAnAcceptedPackageIsDelivered` (phpunit); the built-to-delivered move with an accepting register saves remoteReference CVDR123, clears validation errors and stamps deliveredAt, with one send; DeliveryPackageDeliveryTest reads the reference from the stubbed source's answer

### Requirement: decidiq's retired rows are read across once (REQ-WOOM-007)

Integriq MUST copy decidiq's retired `WooCategorieMapping`, `WooBestuursorgaan` and `RegelingExportPackage` rows into its own bindings and packages, keyed on the source uuid. A second run MUST write nothing, and a row an administrator has edited in integriq MUST NOT be overwritten.

#### Scenario: the read-across is idempotent
- GIVEN the read-across has run once
- WHEN it runs again
- THEN no binding or package is written
- @e2e exclude covered by `tests/Unit/Service/Publication/PublicationRegimeReadAcrossTest.php::testTheReadAcrossIsIdempotent` (phpunit); a second run reads 3, writes 0, finds 3 present and writes nothing
