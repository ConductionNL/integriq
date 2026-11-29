# Tasks: publication-regime-mappings-from-decidiq

## 1. Bindings

- [x] 1.1 Add the category-binding schema (object type by schema slug or payload discriminator, informatiecategorie, label, isActive) as a register fragment with admin-only writes, and answer it through `MappingExecutionRequestedEvent` for apps in `callableBy`. PHPUnit: a bound type answers its category; an unbound type answers `not-found`.
  - Built: `lib/Settings/register.d/publication-regime-bindings.json` declares `publication_category_binding` (`objectSchema`, `discriminatorField`, `discriminatorValue`, `category`, `label`, `callableBy`, `isActive`; admin-only on every verb, ships no rows). `PublicationBindingTable` reads the active rows as an engine read. `PublicationBindingRequestListener`, registered ahead of `MappingExecutionRequestedListener`, answers the slug `publication-category` with input `{schema, object}` as `{category, label, binding}`: a row naming a discriminator matches on the payload value and wins over a row naming the schema alone. No active row is `not-found`, a row without the asking app in `callableBy` is `not-allowed`. `MappingExecutionRequestedListener` leaves an event already answered or refused. The slug and the input shape are this change's choice: decidiq's `hand-woo-diwoo-to-integriq` names no request contract.
  - PHPUnit: `PublicationBindingTableTest`, `PublicationBindingRequestListenerTest`.
- [x] 1.2 Add the body-identifier binding (governance body reference, TOOI identifier, label), with one active row per body. PHPUnit: a second active row for one body is refused.
  - Built: `organisation_identifier_binding` in the same fragment (`body`, `identifier`, `label`, `callableBy`, `isActive`), answered for the slug `organisation-identifier` with input `{body}` as `{identifier, label, binding}`. `IdentifierBindingGuardListener` refuses a second active row for one body on OpenRegister's create and update path with 409 `organisation_identifier_body_taken`, naming the existing binding.
  - PHPUnit: `IdentifierBindingGuardListenerTest`, `PublicationBindingRequestListenerTest::testAPublicationNamesItsBody`.

## 2. Delivery package

- [x] 2.1 Add the delivery-package schema (sealed governing-document version references, lifecycle draft/built/delivered/refused, validation errors, remote reference) and its build step. PHPUnit: a package without a sealed version is refused at build.
  - Built: `publication_delivery_package` in `lib/Settings/register.d/publication-regime-bindings.json` (`versions`, `document`, where versions live as `versionRegister`/`versionSchema`/`versionStatusField`/`sealedStates` with decidiq's governing-document-versie and its sealed states in-effect/replaced/lapsed as defaults, lifecycle draft/built/delivered/refused, `validationErrors`, `sourceSlug`, `remoteReference`, `builtAt`, `deliveredAt`, `migratedFrom`; admin-only). `DeliveryPackageBuild` reads every referenced version as an engine read and names each one that is missing or not sealed. `DeliveryPackageBuildListener` runs it when a package is saved as built: a package that does not build is saved `refused` with its validation errors (the save is not rejected, so the lifecycle keeps why); one that builds gets its errors cleared and `builtAt` stamped.
  - PHPUnit: `DeliveryPackageBuildTest`, `DeliveryPackageBuildListenerTest`.
- [x] 2.2 Deliver through a configurable source and stub it in tests.
  - Built: `DeliveryPackageDelivery` POSTs `{package, title, document, versions}` to the source the package's `sourceSlug` names (`ConnectionStoreInterface::findSourceBySlug`, read raw), on its `deliveryEndpoint`, and reads the register's reference from the answer field `remoteReferenceField` (default `reference`). No source, a failed call, a non-2xx answer or an answer without a reference is an error. `DeliveryPackageDeliverListener` runs it only on the built-to-delivered move: accepted saves `remoteReference` and `deliveredAt`, anything else saves the package `refused` with a `delivery-failed` validation error.
  - PHPUnit: `DeliveryPackageDeliveryTest` (stubbed source), `DeliveryPackageDeliverListenerTest`.
- [ ] 2.3 The live delivery against the national endpoint. Waits for an environment with that endpoint and its credentials (external, split out of 2.2).

## 3. Read-across

- [x] 3.1 A repair step that reads decidiq's retired `WooCategorieMapping`, `WooBestuursorgaan` and `RegelingExportPackage` rows and writes the bindings and packages once, keyed on the source uuid. PHPUnit: a second run writes nothing, and an edited integriq row is not overwritten.
  - Built: `PublicationRegimeReadAcross` reads `decidiq`'s `woo-categorie-mapping`, `woo-bestuursorgaan` and `regeling-export-package` rows (engine read) and writes each into `publication_category_binding`, `organisation_identifier_binding` or `publication_delivery_package` with the source uuid in `migratedFrom`. A source uuid already present is skipped whatever the integriq row now says, so a second run writes nothing and an edited row is never overwritten. Package states map building→draft, ready/delivering→built, delivered→delivered, failed→refused, and a stored error string is kept as a validation error. An unreadable source table counts as empty; a refused save (such as a second active identifier for one body) is counted and logged. `ReadAcrossPublicationRegimeRows` runs it post-migration on every upgrade, no marker, so a sibling installed later is still read across. Also: the package lifecycle annotation moved to OpenRegister's canonical shape (named transitions, `final`, `createStates` for the read-across's non-draft creates), and both bindings got `migratedFrom`.
  - PHPUnit: `PublicationRegimeReadAcrossTest`, `ReadAcrossPublicationRegimeRowsTest`.

## 4. Prove it

- [ ] 4.1 Newman: decidiq asks for a category and a body identifier through the mapping endpoint and gets the bound values.
