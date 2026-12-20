## ADDED Requirements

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
